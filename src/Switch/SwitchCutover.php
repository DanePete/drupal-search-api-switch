<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search\SearchPageInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Task\IndexTaskManagerInterface;
use Drupal\search_api_switch\Analysis\SiteAnalysis;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Plan\Severity;
use Drupal\search_api_switch\SwitchUninstallValidator;
use Drupal\search_api_switch\Verify\SwitchVerifier;
use Drupal\views\ViewEntityInterface;
use Psr\Log\LoggerInterface;

/**
 * Moves visitors from core Search to the new views, and can then uninstall it.
 *
 * Cutover is the only step visitors notice, so it refuses unless the index
 * is complete, the server answers and nothing else would break: until then
 * core Search keeps answering on its own paths. It looks at the site afresh:
 * a core search block placed since the plan was applied, or brought along by
 * a theme installed since, gets a replacement too, because a core block
 * pointing at a disabled page would break every page it appears on.
 */
class SwitchCutover {

  use StringTranslationTrait;

  /**
   * A mean coverage below this is flagged before cutover.
   */
  public const LOW_COVERAGE = 0.5;

  /**
   * Constructs the cutover service.
   *
   * @param \Drupal\search_api_switch\Switch\SwitchLedger $ledger
   *   The ledger.
   * @param \Drupal\search_api_switch\Switch\SwitchPlanner $planner
   *   The planner, for a fresh look at paths and layouts.
   * @param \Drupal\search_api_switch\Verify\SwitchVerifier $verifier
   *   The verifier, for the last comparison.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigManagerInterface $configManager
   *   The config manager, to see what uninstalling Search would delete.
   * @param \Drupal\Core\Extension\ModuleInstallerInterface $moduleInstaller
   *   The module installer.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list, to find what depends on Search.
   * @param \Drupal\search_api\Task\IndexTaskManagerInterface $indexTaskManager
   *   Search API's tracking task manager.
   * @param \Drupal\Core\Routing\RouteBuilderInterface $routeBuilder
   *   The route builder.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   * @param iterable<\Drupal\Core\Extension\ModuleUninstallValidatorInterface> $uninstallValidators
   *   Every uninstall validator, so a cutover can say in advance whether
   *   Search could be uninstalled.
   * @param \Drupal\search_api_switch\Switch\SwitchApplier|null $applier
   *   The applier, which places replacement blocks.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected SwitchPlanner $planner,
    protected SwitchVerifier $verifier,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigManagerInterface $configManager,
    protected ModuleInstallerInterface $moduleInstaller,
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleList,
    protected IndexTaskManagerInterface $indexTaskManager,
    protected RouteBuilderInterface $routeBuilder,
    protected LockBackendInterface $lock,
    protected LoggerInterface $logger,
    protected iterable $uninstallValidators = [],
    protected ?SwitchApplier $applier = NULL,
  ) {}

  /**
   * Checks whether cutover (and optionally uninstalling Search) can go ahead.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings; any error stops the cutover.
   */
  public function checks(bool $uninstall): array {
    $stage = $this->ledger->stage();
    $checks = [];
    if ($stage === SwitchLedger::STAGE_CUTOVER) {
      if (!$uninstall) {
        $checks[] = new Notice(Severity::Error, 'already_cut_over', $this->t('The site has already been cut over. What is left is uninstalling the Search module.'));
      }
      elseif ($this->moduleHandler->moduleExists('search')) {
        $checks = array_merge($checks, $this->uninstallChecks());
      }
      return $checks;
    }
    if ($stage !== SwitchLedger::STAGE_APPLIED) {
      $checks[] = new Notice(Severity::Error, 'not_applied', $stage === SwitchLedger::STAGE_APPLYING
        ? $this->t('Applying the plan did not finish. Roll back and apply it again.')
        : $this->t('No plan has been applied.'));
      return $checks;
    }

    foreach ($this->ledger->created() as $name => $record) {
      $state = $this->ledger->ownership($name);
      if ($state === SwitchLedger::MISSING || $state === SwitchLedger::REPLACED) {
        $checks[] = new Notice(Severity::Error, 'created_' . $state, $state === SwitchLedger::MISSING
          ? $this->t('%name, which the switch created, has been deleted. Roll back and apply the plan again.', ['%name' => $name])
          : $this->t('%name has been replaced by different configuration with the same name. Roll back and apply the plan again.', ['%name' => $name]), $name);
      }
      elseif ($state === SwitchLedger::CHANGED) {
        $checks[] = new Notice(Severity::Info, 'created_changed', $this->t('%name has been edited since the switch created it; the edits are kept.', ['%name' => $name]), $name);
      }
    }

    $checks = array_merge($checks, $this->indexChecks(), $this->siteChecks(), $this->verificationChecks());
    if ($uninstall) {
      $checks = array_merge($checks, $this->uninstallChecks());
    }
    return $checks;
  }

  /**
   * Cuts over, and optionally uninstalls Search afterwards.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   *   When a check fails; nothing has been changed then.
   */
  public function execute(bool $uninstall): void {
    if (!$this->lock->acquire('search_api_switch')) {
      throw SwitchException::because($this->t('Another switch operation is running. Try again in a moment.'));
    }
    try {
      $errors = array_filter($this->checks($uninstall), static fn (Notice $notice): bool => $notice->severity === Severity::Error);
      if ($errors !== []) {
        throw SwitchException::because($this->t('Cutover refused: @errors', ['@errors' => implode(' ', array_map(static fn (Notice $notice): string => (string) $notice->message, $errors))]));
      }
      if ($this->ledger->stage() === SwitchLedger::STAGE_APPLIED) {
        $this->cutOver();
        $this->routeBuilder->rebuildIfNeeded();
      }
      // Last: uninstalling rebuilds the container, after which this
      // service's dependencies are stale. The module installer schedules its
      // own router rebuild.
      if ($uninstall && $this->moduleHandler->moduleExists('search')) {
        $this->uninstallSearch();
      }
    }
    finally {
      $this->lock->release('search_api_switch');
    }
  }

  /**
   * Returns the modules uninstalling Search takes with it.
   *
   * @return list<string>
   *   Installed modules that require Search, then Search itself.
   */
  public function modulesToUninstall(): array {
    $list = $this->moduleList->getList();
    $dependents = [];
    foreach (array_keys($list['search']->required_by ?? []) as $module) {
      if ($this->moduleHandler->moduleExists((string) $module)) {
        $dependents[] = (string) $module;
      }
    }
    sort($dependents);
    $dependents[] = 'search';
    return $dependents;
  }

  /**
   * Checks the index the new pages search.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings.
   */
  protected function indexChecks(): array {
    $checks = [];
    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $this->ledger->get('index'));
    if (!$index instanceof IndexInterface) {
      return [new Notice(Severity::Error, 'index_missing', $this->t('The search index %index is gone. Roll back and apply the plan again.', ['%index' => $this->ledger->get('index')]))];
    }
    if (!$index->status() || !$index->isServerEnabled()) {
      return [
        new Notice(Severity::Error, 'index_disabled', $this->t('The search index %index or its server is disabled.', [
          '%index' => (string) $index->label(),
        ])),
      ];
    }
    try {
      $available = $index->getServerInstance()?->isAvailable() ?? FALSE;
    }
    catch (\Throwable) {
      $available = FALSE;
    }
    if (!$available) {
      $checks[] = new Notice(Severity::Error, 'server_unavailable', $this->t('The search server of %index cannot be reached.', ['%index' => (string) $index->label()]));
    }
    if (!$this->indexTaskManager->isTrackingComplete($index)) {
      $checks[] = new Notice(Severity::Error, 'tracking_incomplete', $this->t('Search API is still listing the content of %index. Run cron or the indexing batch until it finishes.', [
        '%index' => (string) $index->label(),
      ]));
    }
    $tracker = $index->getTrackerInstanceIfAvailable();
    if ($tracker !== NULL) {
      $remaining = $tracker->getRemainingItemsCount();
      $total = $tracker->getTotalItemsCount();
      if ($remaining > 0) {
        $checks[] = new Notice(Severity::Error, 'index_incomplete', $this->t('%index has indexed @done of @total items. Index the remaining @remaining first, or visitors would miss results.', [
          '%index' => (string) $index->label(),
          '@done' => $total - $remaining,
          '@total' => $total,
          '@remaining' => $remaining,
        ]));
      }
      else {
        $checks[] = new Notice(Severity::Info, 'index_complete', $this->t('%index has indexed all @total items.', [
          '%index' => (string) $index->label(),
          '@total' => $total,
        ]));
      }
    }
    return $checks;
  }

  /**
   * Re-checks paths, blocks and Layout Builder blocks on the live site.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings.
   */
  protected function siteChecks(): array {
    $checks = [];
    $analysis = $this->analysis();
    foreach ($this->lateBlocks($analysis) as $id => $block) {
      $checks[] = new Notice($block['status'] ? Severity::Warning : Severity::Info, 'late_block', $block['status']
        ? $this->t('Core search block %block in the %theme theme was placed after the plan was applied, or came with a theme installed since. It would break once its search page is disabled, so cutover replaces it as well: block %new takes its place.', [
          '%block' => $id,
          '%theme' => $block['theme'],
          '%new' => $block['replacement'],
        ])
        : $this->t('Disabled core search block %block in the %theme theme was placed after the plan was applied. Cutover places a disabled replacement, %new, next to it, as it did for the others.', [
          '%block' => $id,
          '%theme' => $block['theme'],
          '%new' => $block['replacement'],
        ]), $id);
    }
    foreach ($this->ledger->pages() as $page) {
      if (!empty($analysis->routeReferences[$page['page']])) {
        $checks[] = new Notice(Severity::Warning, 'route_references', $this->t('These refer to the route of search page %page (search.view_@page), which no longer exists after cutover: @what. Point them at /@path, which the new view answers.', [
          '%page' => $page['page'],
          '@page' => $page['page'],
          '@what' => implode('; ', $analysis->routeReferences[$page['page']]),
          '@path' => $page['path'],
        ]), $page['page']);
      }
    }
    $migrated = [];
    foreach ($this->ledger->pages() as $page) {
      $migrated[$page['page']] = TRUE;
      $paths = ['/' . $page['path']];
      if ($page['search_root']) {
        $paths[] = '/search';
      }
      foreach ($paths as $path) {
        if (!empty($analysis->pathConflicts[$path])) {
          $checks[] = new Notice(Severity::Error, 'path_conflict', $this->t('The path @path is now also used by: @what.', [
            '@path' => $path,
            '@what' => implode('; ', $analysis->pathConflicts[$path]),
          ]), $page['page']);
        }
      }
    }
    $default = $analysis->defaultPageId();
    foreach ($analysis->layoutPlacements as $placement) {
      $target = $placement['page'] ?? $default;
      if ($target !== NULL && isset($migrated[$target])) {
        $checks[] = new Notice(Severity::Error, 'layout_builder_block', $this->t('The Layout Builder layout of %display still contains a core search form block for a switched page; it would break once that page is disabled. Replace it with the new exposed form block first.', ['%display' => $placement['display']]), $placement['display']);
      }
    }
    return $checks;
  }

  /**
   * Analyzes the live site with the options the plan was applied with.
   */
  protected function analysis(): SiteAnalysis {
    return $this->planner->analyze(PlanOptions::fromValues((array) $this->ledger->get('options')));
  }

  /**
   * Finds core search blocks for switched pages that have no replacement.
   *
   * @return array<string, array{id: string, replacement: string, theme: string, region: string, weight: int, view: string, status: bool}>
   *   Block plans keyed by core block ID, with the replacement IDs cutover
   *   will use.
   */
  protected function lateBlocks(SiteAnalysis $analysis): array {
    if (!$this->entityTypeManager->hasDefinition('block')) {
      return [];
    }
    $views = [];
    foreach ($this->ledger->pages() as $page) {
      $views[$page['page']] = $page['view'];
    }
    $replaced = [];
    foreach ($this->ledger->created() as $record) {
      if ($record['kind'] === 'block' && $record['source'] !== '') {
        $replaced[$record['source']] = TRUE;
      }
    }
    $default = $analysis->defaultPageId();
    $taken = $analysis->existingIds['block'];
    $late = [];
    foreach ($analysis->blocks as $id => $block) {
      $target = $block['page'] ?? $default;
      if ($target === NULL || !isset($views[$target]) || isset($replaced['block.block.' . $id])) {
        continue;
      }
      $replacement = PlanBuilder::allocateId($id . '_search_api', $taken, 64);
      $taken[] = $replacement;
      $late[$id] = [
        'id' => $id,
        'replacement' => $replacement,
        'theme' => $block['theme'],
        'region' => $block['region'],
        'weight' => $block['weight'],
        'view' => $views[$target],
        'status' => $block['status'],
      ];
    }
    return $late;
  }

  /**
   * Looks at the last comparison of both engines.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings: warnings only, because relevance legitimately differs.
   */
  protected function verificationChecks(): array {
    if ($this->ledger->comparablePage() === NULL) {
      return [new Notice(Severity::Info, 'not_comparable', $this->t("Only Google-backed pages are switched; their results came from Google and cannot be compared here. Try the new pages by hand before cutting over."))];
    }
    $report = $this->verifier->lastReport();
    if ($report === NULL || (int) $report['ran'] < (int) $this->ledger->get('applied')) {
      return [new Notice(Severity::Warning, 'not_verified', $this->t('The results of both engines have not been compared since the plan was applied.'))];
    }
    $summary = $report['summary'];
    $checks = [];
    if (($summary['regressions'] ?? 0) > 0) {
      $checks[] = new Notice(Severity::Warning, 'regressions', $this->t('@count of @total compared queries found results in core but none in Search API.', [
        '@count' => (int) $summary['regressions'],
        '@total' => (int) $summary['queries'],
      ]));
    }
    $recall = $summary['mean_recall'] ?? $summary['mean_coverage'];
    if ($recall !== NULL && $recall < self::LOW_COVERAGE) {
      $checks[] = new Notice(Severity::Warning, 'low_coverage', $this->t("On average Search API matched only @percent% of core's top results.", ['@percent' => (int) round($recall * 100)]));
    }
    if ($checks === []) {
      $checks[] = new Notice(Severity::Info, 'verified', $this->t("Last comparison: @count queries; Search API also matched @percent% of core's top results on average.", [
        '@count' => $summary['queries'],
        '@percent' => $recall === NULL ? '-' : (int) round($recall * 100),
      ]));
    }
    return $checks;
  }

  /**
   * Checks whether Search can be uninstalled safely.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings.
   */
  protected function uninstallChecks(): array {
    $checks = [];
    $modules = $this->modulesToUninstall();
    $unexpected = array_diff($modules, SwitchApplier::SEARCH_MODULES);
    if ($unexpected !== []) {
      $checks[] = new Notice(Severity::Error, 'search_dependents', $this->t('These modules require Search and would be uninstalled with it: @modules. Uninstall them yourself first if that is intended.', ['@modules' => implode(', ', $unexpected)]));
    }
    foreach ($this->uninstallValidators as $validator) {
      // Our own validator only guards against uninstalling Search before
      // cutover, which is exactly what this step comes after.
      if ($validator instanceof SwitchUninstallValidator || !$validator instanceof ModuleUninstallValidatorInterface) {
        continue;
      }
      foreach ($modules as $module) {
        foreach ($validator->validate($module) as $reason) {
          $checks[] = new Notice(Severity::Error, 'uninstall_validation', $this->t('Search cannot be uninstalled: @reason.', ['@reason' => $reason]), $module);
        }
      }
    }

    $affected = $this->configManager->getConfigEntitiesToChangeOnDependencyRemoval('module', $modules);
    $removed = [];
    foreach (['update', 'delete'] as $operation) {
      foreach ($affected[$operation] as $entity) {
        $name = $entity->getConfigDependencyName();
        // By UUID: configuration that only has the name of something the
        // switch created is someone else's, and is listed like the rest.
        if ($this->ledger->isOwn($entity)) {
          $checks[] = new Notice(Severity::Error, 'uninstall_deletes_switch', $this->t('Uninstalling Search would change or delete %name, which the switch created.', ['%name' => $name]), $name);
        }
        elseif ($operation === 'delete') {
          $removed[] = $name;
        }
      }
    }
    sort($removed);
    if ($removed !== []) {
      $checks[] = new Notice(Severity::Warning, 'uninstall_removes', $this->t("Uninstalling Search permanently deletes: @names, and core's search index tables. This cannot be rolled back.", [
        '@names' => implode(', ', $removed),
      ]));
    }
    $migrated = array_column($this->ledger->pages(), 'page');
    if ($this->entityTypeManager->hasDefinition('search_page')) {
      foreach ($this->entityTypeManager->getStorage('search_page')->loadMultiple() as $id => $page) {
        if ($page->status() && !in_array($id, $migrated, TRUE)) {
          $checks[] = new Notice(Severity::Warning, 'uninstall_removes_page', $this->t('The %label search page (%plugin) is still in use and has no replacement; uninstalling Search removes it.', [
            '%label' => (string) $page->label(),
            '%plugin' => (string) $page->get('plugin'),
          ]), (string) $id);
        }
      }
    }
    return $checks;
  }

  /**
   * Switches visitors over to the views.
   */
  protected function cutOver(): void {
    $views = $this->entityTypeManager->getStorage('view');
    // Sites without the Block module (decoupled ones, often) have no blocks
    // to replace.
    $blocks = $this->entityTypeManager->hasDefinition('block') ? $this->entityTypeManager->getStorage('block') : NULL;
    if ($blocks !== NULL && $this->applier !== NULL) {
      $analysis = $this->analysis();
      foreach ($this->lateBlocks($analysis) as $block) {
        $this->applier->replaceBlock($block, $analysis->defaultLangcode);
      }
    }
    $count = 0;
    foreach ($this->ledger->created() as $name => $record) {
      $was_owned = $this->ledger->ownership($name) === SwitchLedger::OWNED;
      if ($record['kind'] === 'view') {
        $view = $views->load(substr($name, strlen('views.view.')));
        if (!$view instanceof ViewEntityInterface) {
          continue;
        }
        $displays = $view->get('display');
        foreach ([DefinitionBuilder::PAGE_DISPLAY, DefinitionBuilder::ROOT_DISPLAY] as $display_id) {
          if (isset($displays[$display_id])) {
            $displays[$display_id]['display_options']['enabled'] = TRUE;
          }
        }
        $view->set('display', $displays)->save();
        $this->ledger->refresh($view, $was_owned);
        $count++;
      }
      elseif ($record['kind'] === 'block' && $blocks !== NULL) {
        /** @var \Drupal\block\BlockInterface|null $new */
        $new = $blocks->load(substr($name, strlen('block.block.')));
        /** @var \Drupal\block\BlockInterface|null $core */
        $core = $record['source'] !== '' ? $blocks->load(substr($record['source'], strlen('block.block.'))) : NULL;
        if ($new === NULL || $core === NULL) {
          continue;
        }
        // Only take over an enabled core block: a disabled one stays
        // disabled, and so does its replacement. A core block this switch
        // already disabled counts as enabled, so a cutover that stopped
        // half-way is finished by the next one.
        $taken = $this->ledger->modified()[$core->getConfigDependencyName()] ?? NULL;
        $ours = $taken !== NULL && $taken['uuid'] === (string) $core->uuid() && $taken['status_before'];
        if (!$core->status() && !$ours) {
          continue;
        }
        // The replacement first, and the record before the core block
        // changes: whichever save fails, a search form is still shown and
        // the rollback knows what to restore.
        if (!$new->status()) {
          $new->enable()->save();
          $this->ledger->refresh($new, $was_owned);
        }
        if ($core->status()) {
          $this->ledger->recordModified($core, TRUE, FALSE);
          $core->disable()->save();
        }
      }
    }
    if ($this->entityTypeManager->hasDefinition('search_page')) {
      $storage = $this->entityTypeManager->getStorage('search_page');
      foreach ($this->ledger->pages() as $page) {
        $entity = $storage->load($page['page']);
        if ($entity instanceof SearchPageInterface && $entity->status()) {
          // Recorded first, so a failed save leaves nothing unrecorded.
          $this->ledger->recordModified($entity, TRUE, FALSE);
          $entity->disable()->save();
        }
      }
    }
    $this->ledger->setStage(SwitchLedger::STAGE_CUTOVER);
    $this->logger->notice('Cut over from core Search to Search API: @count search pages switched.', ['@count' => $count]);
  }

  /**
   * Uninstalls Search and the submodules that require it.
   */
  protected function uninstallSearch(): void {
    $modules = $this->modulesToUninstall();
    if (!$this->moduleInstaller->uninstall($modules, FALSE)) {
      throw SwitchException::because($this->t('Uninstalling @modules failed.', ['@modules' => implode(', ', $modules)]));
    }
    // The ledger moves to "finalized" in hook_modules_uninstalled(), which
    // runs inside the rebuilt container; this instance's config cache is
    // stale after the rebuild, so it must not write the ledger itself.
    // @see \Drupal\search_api_switch\Hook\SearchApiSwitchHooks::modulesUninstalled()
    $this->logger->notice('Uninstalled @modules after the switch to Search API.', ['@modules' => implode(', ', $modules)]);
  }

}
