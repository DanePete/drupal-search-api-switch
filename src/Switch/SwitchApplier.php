<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\block\BlockInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Processor\ProcessorPluginManager;
use Drupal\search_api\Utility\IndexingBatchHelperInterface;
use Drupal\search_api_switch\Event\DefinitionAlterEvent;
use Drupal\search_api_switch\Event\SearchApiSwitchEvents;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Plan\PlanStep;
use Drupal\search_api_switch\Plan\Severity;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Applies a reviewed plan, one recorded operation at a time.
 *
 * Applying is split into small operations so the UI can run them as a batch
 * and Drush can run them in sequence. Each operation records what it created
 * in the ledger before the next one starts, so a failure part-way leaves a
 * record a rollback can clean up from. Every operation carries the ID of its
 * run and refuses once the ledger belongs to another run, so a rollback
 * between two operations of a batch cannot leave unrecorded configuration.
 * Operations look the applier up afresh from the container because
 * installing a module rebuilds it.
 */
class SwitchApplier {

  use StringTranslationTrait;

  /**
   * Modules whose configuration created by the switch must never depend on.
   *
   * Uninstalling Search (and, on Drupal 12, its submodules) at the end of a
   * switch would otherwise delete what the switch built.
   */
  public const SEARCH_MODULES = ['search', 'search_node', 'search_help', 'search_user'];

  /**
   * Constructs the applier.
   */
  public function __construct(
    protected SwitchPlanner $planner,
    protected SwitchLedger $ledger,
    protected DefinitionBuilder $definitions,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleInstallerInterface $moduleInstaller,
    protected ModuleHandlerInterface $moduleHandler,
    protected EventDispatcherInterface $eventDispatcher,
    protected LockBackendInterface $lock,
    protected RouteBuilderInterface $routeBuilder,
    protected LoggerInterface $logger,
    protected IndexingBatchHelperInterface $indexingBatchHelper,
    protected LanguageManagerInterface $languageManager,
    protected ProcessorPluginManager $processorPluginManager,
  ) {}

  /**
   * Returns the operations that apply a plan, in order.
   *
   * @param \Drupal\search_api_switch\Plan\Plan $plan
   *   The plan the operator reviewed.
   * @param bool $queue_indexing
   *   Whether to end by adding Search API's indexing batch (UI only; Drush
   *   indexes with its own command).
   *
   * @return list<array{0: string, 1: list<mixed>, 2: string}>
   *   Operation names, arguments and the run ID, all plain values.
   */
  public function operations(Plan $plan, bool $queue_indexing = FALSE): array {
    $operations = [['begin', [$plan->options->values(), $plan->fingerprint()]]];
    foreach ($plan->steps as $step) {
      if ($step->operation === PlanStep::INSTALL_MODULE) {
        $operations[] = ['install_module', [$step->target]];
      }
    }
    if ($plan->server['mode'] === 'create') {
      $operations[] = ['create_server', [$plan->server['values']]];
    }
    $operations[] = ['create_index', [$plan->index['values']]];
    foreach ($plan->migratedPages() as $page) {
      $operations[] = [
        'create_view',
        [$page, $plan->index['id'], $plan->access, $plan->options->language, $plan->defaultLangcode],
      ];
    }
    foreach ($plan->replacedBlocks() as $block) {
      $operations[] = ['place_block', [$block, $plan->defaultLangcode]];
    }
    // Queued before "finish" so it still runs while the plan is being
    // applied; Search API's batch starts after this one ends.
    if ($queue_indexing) {
      $operations[] = ['queue_indexing', [$plan->index['id']]];
    }
    $operations[] = ['finish', []];
    $run = Crypt::randomBytesBase64(12);
    return array_map(static fn (array $operation): array => [$operation[0], $operation[1], $run], $operations);
  }

  /**
   * Applies a plan in this process, for Drush and tests.
   *
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The options the reviewed plan was built with.
   * @param string $fingerprint
   *   The fingerprint of the reviewed plan.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   *   When the plan cannot be applied; anything created so far is recorded.
   */
  public function applyAll(PlanOptions $options, string $fingerprint): void {
    $plan = $this->planner->plan($options);
    $this->assertApplicable($plan, $fingerprint);
    foreach ($this->operations($plan) as [$operation, $arguments, $run]) {
      static::service()->execute($operation, $arguments, $run);
    }
  }

  /**
   * Batch callback: runs one operation.
   *
   * Errors are caught and kept in the batch results so the batch ends with a
   * clear message instead of an AJAX error, and later operations are skipped.
   *
   * @param string $operation
   *   The operation name.
   * @param list<mixed> $arguments
   *   Its arguments.
   * @param string $run
   *   The ID of the run the operation belongs to.
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public static function batchOperation(string $operation, array $arguments, string $run, array|\ArrayAccess &$context): void {
    if (!empty($context['results']['error'])) {
      return;
    }
    try {
      $context['message'] = static::service()->execute($operation, $arguments, $run);
      $context['results']['done'][] = $operation;
    }
    catch (\Throwable $e) {
      $context['results']['error'] = $e instanceof SwitchException
        ? (string) $e->reason()
        : (string) new TranslatableMarkup('@type: @message', ['@type' => get_class($e), '@message' => $e->getMessage()]);
      \Drupal::logger('search_api_switch')->error('Applying the switch stopped at %operation: @message', [
        '%operation' => $operation,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Batch callback: reports the outcome.
   *
   * @param bool $success
   *   Whether the batch ran to its end.
   * @param array<string, mixed> $results
   *   The batch results.
   */
  public static function batchFinished(bool $success, array $results): void {
    $messenger = \Drupal::messenger();
    if (!$success || !empty($results['error'])) {
      $messenger->addError(new TranslatableMarkup('Applying the plan stopped: @message Everything created so far is recorded; roll back to remove it, then try again.', ['@message' => $results['error'] ?? new TranslatableMarkup('the batch did not finish.')]));
      return;
    }
    $messenger->addStatus(new TranslatableMarkup('The plan was applied. Core Search still answers until you cut over: verify the results first.'));
  }

  /**
   * Runs one operation.
   *
   * @param string $operation
   *   The operation name, as returned by operations().
   * @param list<mixed> $arguments
   *   Its arguments.
   * @param string $run
   *   The ID of the run, as returned by operations().
   *
   * @return string
   *   A progress message.
   */
  public function execute(string $operation, array $arguments, string $run): string {
    if ($operation !== 'begin') {
      if ($this->ledger->stage() !== SwitchLedger::STAGE_APPLYING) {
        throw SwitchException::because($this->t('No plan is being applied, so the %operation step was not run.', ['%operation' => $operation]));
      }
      if (!$this->ledger->isRun($run)) {
        throw SwitchException::because($this->t('The switch record no longer belongs to this run: it was rolled back, or another apply started. The %operation step was not run.', ['%operation' => $operation]));
      }
    }
    return match ($operation) {
      'begin' => $this->begin($arguments[0], $arguments[1], $run),
      'install_module' => $this->installModule(...$arguments),
      'create_server' => $this->createEntity('search_api_server', DefinitionAlterEvent::SERVER, $arguments[0]),
      'create_index' => $this->createEntity('search_api_index', DefinitionAlterEvent::INDEX, $arguments[0]),
      'create_view' => $this->createView(...$arguments),
      'place_block' => $this->placeBlock(...$arguments),
      'finish' => $this->finish(),
      'queue_indexing' => $this->queueIndexing(...$arguments),
      default => throw SwitchException::because($this->t('Unknown operation %operation.', ['%operation' => $operation])),
    };
  }

  /**
   * Checks the live plan against the reviewed one.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   */
  public function assertApplicable(Plan $plan, string $fingerprint): void {
    if ($this->ledger->isActive()) {
      throw SwitchException::because($this->t('A switch has already been applied. Cut over or roll it back before applying another plan.'));
    }
    if ($plan->isBlocked()) {
      $errors = array_map(static fn (Notice $notice): string => (string) $notice->message, $plan->noticesOf(Severity::Error));
      throw SwitchException::because($this->t('The plan cannot be applied: @errors', ['@errors' => implode(' ', $errors)]));
    }
    if (!hash_equals($plan->fingerprint(), $fingerprint)) {
      throw SwitchException::because($this->t('The site or the options changed since the plan was reviewed (fingerprint @reviewed, now @current). Review the plan again.', [
        '@reviewed' => substr($fingerprint, 0, 12),
        '@current' => substr($plan->fingerprint(), 0, 12),
      ]));
    }
  }

  /**
   * Re-checks the plan and opens a ledger record.
   *
   * @param array<string, mixed> $options
   *   Plan option values.
   * @param string $fingerprint
   *   The reviewed fingerprint.
   * @param string $run
   *   The ID of this run.
   */
  protected function begin(array $options, string $fingerprint, string $run): string {
    if (!$this->lock->acquire('search_api_switch')) {
      throw SwitchException::because($this->t('Another switch operation is running. Try again in a moment.'));
    }
    try {
      $plan = $this->planner->plan(PlanOptions::fromValues($options));
      $this->assertApplicable($plan, $fingerprint);
      $this->ledger->begin($plan, $run);
    }
    finally {
      $this->lock->release('search_api_switch');
    }
    $this->logger->notice('Started applying search switch plan @fingerprint.', ['@fingerprint' => substr($fingerprint, 0, 12)]);
    return (string) $this->t('Checked the plan.');
  }

  /**
   * Installs a module the plan needs and records that the switch did it.
   */
  protected function installModule(string $module): string {
    if (!$this->moduleHandler->moduleExists($module)) {
      // Record first: installing rebuilds the container, and a write through
      // this instance's config factory afterwards could be overwritten by
      // the new container's cached copy of the ledger.
      $this->ledger->recordInstalledModule($module);
      $this->moduleInstaller->install([$module]);
    }
    return (string) $this->t('Installed @module.', ['@module' => $module]);
  }

  /**
   * Creates a server or an index and records it.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $kind
   *   The ledger and event kind.
   * @param array<string, mixed> $values
   *   The entity values.
   */
  protected function createEntity(string $entity_type_id, string $kind, array $values): string {
    $event = new DefinitionAlterEvent($kind, $values);
    $this->eventDispatcher->dispatch($event, SearchApiSwitchEvents::DEFINITION_ALTER);
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    if ($storage->load($values['id']) !== NULL) {
      throw SwitchException::because($this->t('%id already exists, so the switch will not overwrite it.', ['%id' => $values['id']]));
    }
    /** @var \Drupal\Core\Config\Entity\ConfigEntityInterface $entity */
    $entity = $storage->create($event->getValues());
    if ($entity instanceof IndexInterface) {
      $this->settleProcessorWeights($entity);
    }
    $entity->save();
    $this->ledger->recordCreated($entity, $kind);
    $this->assertSurvivesSearchUninstall($entity);
    return (string) $this->t('Created @label.', ['@label' => (string) $entity->label()]);
  }

  /**
   * Gives every processor of a new index the weights its Processors tab saves.
   *
   * The tab posts a weight for each stage it shows, for hidden processors
   * too. A processor Search API adds by itself has none until then (Search
   * API Solr's date ranges, on every index once that module is installed),
   * and it runs while indexing, so the first save of the tab would change
   * its settings and queue every item for reindexing.
   */
  protected function settleProcessorWeights(IndexInterface $index): void {
    $stages = array_keys($this->processorPluginManager->getProcessingStages());
    foreach ($index->getProcessors() as $processor) {
      foreach ($stages as $stage) {
        if ($processor->supportsStage($stage)) {
          $processor->setWeight($stage, $processor->getWeight($stage));
        }
      }
    }
  }

  /**
   * Creates the view for one search page and records it.
   *
   * @param array{id: string, label: string, view: string, paths: list<string>, min_length: int} $page
   *   The page plan.
   * @param string $index_id
   *   The index.
   * @param array{type: string, perm: string, roles: list<string>} $access
   *   The access plan.
   * @param string $language
   *   The language mode.
   * @param string $langcode
   *   The language of the view's texts.
   */
  protected function createView(array $page, string $index_id, array $access, string $language, string $langcode): string {
    $values = $this->definitions->view($page, $index_id, $access, $language, $page['min_length'], $langcode, $this->moduleHandler->moduleExists(PlanBuilder::THEME_MODULE));
    $event = new DefinitionAlterEvent(DefinitionAlterEvent::VIEW, $values, ['page' => $page]);
    $this->eventDispatcher->dispatch($event, SearchApiSwitchEvents::DEFINITION_ALTER);
    $storage = $this->entityTypeManager->getStorage('view');
    if ($storage->load($page['view']) !== NULL) {
      throw SwitchException::because($this->t('View %id already exists, so the switch will not overwrite it.', ['%id' => $page['view']]));
    }
    /** @var \Drupal\views\ViewEntityInterface $view */
    $view = $storage->create($event->getValues());
    $view->save();
    $this->ledger->recordCreated($view, DefinitionAlterEvent::VIEW);
    $this->assertSurvivesSearchUninstall($view);
    $translated = [];
    foreach ($this->otherLanguages($langcode) as $other) {
      $data = $this->definitions->viewTranslation($page, $index_id, $access, $language, $page['min_length'], $langcode, $other, $view->toArray());
      if ($data !== [] && $this->writeTranslation($other, $view->getConfigDependencyName(), $data)) {
        $translated[] = $other;
      }
    }
    if ($translated !== []) {
      // Translations are part of the view now; record them in its hash.
      $this->ledger->refresh($view);
    }
    return (string) $this->t('Created view @label.', ['@label' => (string) $view->label()]);
  }

  /**
   * Places the block that will replace one core search block, disabled.
   *
   * @param array{id: string, replacement: string, theme: string, region: string, weight: int, view: string} $block
   *   The block plan.
   * @param string $langcode
   *   The block's language.
   */
  protected function placeBlock(array $block, string $langcode): string {
    $this->replaceBlock($block, $langcode);
    return (string) $this->t('Placed block @id.', ['@id' => $block['replacement']]);
  }

  /**
   * Creates, disabled, and records the block that replaces a core block.
   *
   * Cutover uses this too, for core search blocks placed after the plan was
   * applied (or that a theme installed since brought along).
   *
   * @param array{id: string, replacement: string, theme: string, region: string, weight: int, view: string} $block
   *   The block plan.
   * @param string $langcode
   *   The block's language.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   */
  public function replaceBlock(array $block, string $langcode): BlockInterface {
    $storage = $this->entityTypeManager->getStorage('block');
    /** @var \Drupal\block\BlockInterface|null $original */
    $original = $storage->load($block['id']);
    if ($original === NULL) {
      throw SwitchException::because($this->t('Core search block %id no longer exists.', ['%id' => $block['id']]));
    }
    $settings = (array) $original->get('settings');
    $values = $this->definitions->block($block, [
      'label' => $settings['label'] ?? '',
      'label_display' => $settings['label_display'] ?? '0',
      'visibility' => $original->getVisibility(),
    ], $langcode);
    $event = new DefinitionAlterEvent(DefinitionAlterEvent::BLOCK, $values, ['block' => $block]);
    $this->eventDispatcher->dispatch($event, SearchApiSwitchEvents::DEFINITION_ALTER);
    if ($storage->load($block['replacement']) !== NULL) {
      throw SwitchException::because($this->t('Block %id already exists, so the switch will not overwrite it.', ['%id' => $block['replacement']]));
    }
    /** @var \Drupal\block\BlockInterface $new */
    $new = $storage->create($event->getValues());
    $new->save();
    $this->ledger->recordCreated($new, DefinitionAlterEvent::BLOCK, $original->getConfigDependencyName());
    $this->assertSurvivesSearchUninstall($new);
    // The core block's title may be translated; the replacement shows the
    // same title in every language.
    $translated = FALSE;
    foreach ($this->otherLanguages($langcode) as $other) {
      if ($this->languageManager instanceof ConfigurableLanguageManagerInterface) {
        $label = $this->languageManager->getLanguageConfigOverride($other, $original->getConfigDependencyName())->get('settings.label');
        if (is_string($label) && $label !== '') {
          $data = ['settings' => ['label' => $label, 'views_label' => $label]];
          $translated = $this->writeTranslation($other, $new->getConfigDependencyName(), $data) || $translated;
        }
      }
    }
    if ($translated) {
      $this->ledger->refresh($new);
    }
    return $new;
  }

  /**
   * Returns the configurable languages other than the given one.
   *
   * @return list<string>
   *   Langcodes; none on a site without the Language module.
   */
  protected function otherLanguages(string $langcode): array {
    if (!$this->languageManager instanceof ConfigurableLanguageManagerInterface) {
      return [];
    }
    $others = [];
    foreach (array_keys($this->languageManager->getLanguages(LanguageInterface::STATE_CONFIGURABLE)) as $other) {
      if ((string) $other !== $langcode) {
        $others[] = (string) $other;
      }
    }
    return $others;
  }

  /**
   * Writes a translation of configuration the switch just created.
   *
   * @param string $langcode
   *   The language.
   * @param string $name
   *   The configuration name.
   * @param array<mixed> $data
   *   The translated values.
   *
   * @return bool
   *   Whether a translation was written.
   */
  protected function writeTranslation(string $langcode, string $name, array $data): bool {
    if (!$this->languageManager instanceof ConfigurableLanguageManagerInterface || $data === []) {
      return FALSE;
    }
    $this->languageManager->getLanguageConfigOverride($langcode, $name)->setData($data)->save();
    return TRUE;
  }

  /**
   * Marks the plan as applied.
   */
  protected function finish(): string {
    $this->ledger->setStage(SwitchLedger::STAGE_APPLIED);
    $this->routeBuilder->rebuildIfNeeded();
    $this->logger->notice('Applied search switch plan @fingerprint: @count items created.', [
      '@fingerprint' => substr((string) $this->ledger->get('fingerprint'), 0, 12),
      '@count' => count($this->ledger->created()),
    ]);
    return (string) $this->t('Applied the plan.');
  }

  /**
   * Adds Search API's own indexing batch after this one (UI only).
   */
  protected function queueIndexing(string $index_id): string {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if ($index instanceof IndexInterface && $index->status()) {
      $this->indexingBatchHelper->createBatch($index, max(1, (int) $index->getOption('cron_limit', 50)));
    }
    return (string) $this->t('Queued indexing.');
  }

  /**
   * Refuses configuration that uninstalling Search would delete.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   */
  protected function assertSurvivesSearchUninstall(ConfigEntityInterface $entity): void {
    $dependencies = $entity->getDependencies();
    $modules = array_intersect($dependencies['module'] ?? [], self::SEARCH_MODULES);
    $config = array_filter($dependencies['config'] ?? [], static fn (string $name): bool => str_starts_with($name, 'search.page.'));
    if ($modules !== [] || $config !== []) {
      throw SwitchException::because($this->t('%id depends on the Search module (@what), so uninstalling Search would delete it. Applying stopped; roll back to remove what was created.', [
        '%id' => $entity->getConfigDependencyName(),
        '@what' => implode(', ', array_merge($modules, $config)),
      ]));
    }
  }

  /**
   * Returns the applier from the current container.
   */
  protected static function service(): self {
    return \Drupal::service('search_api_switch.applier');
  }

}
