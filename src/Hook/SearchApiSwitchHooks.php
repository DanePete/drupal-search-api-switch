<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Hook;

use Drupal\block\BlockInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\search\SearchPageInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Verify\SwitchVerifier;

/**
 * Hook implementations for Search API Switch.
 */
class SearchApiSwitchHooks {

  use StringTranslationTrait;

  /**
   * Block plugins that submit to a core search page, and the page setting.
   *
   * Core's search form block, and the Google Programmable Search block.
   */
  protected const PAGE_SETTING = ['search_form_block' => 'page_id', 'google_cse' => 'search_id'];

  /**
   * Constructs the hooks.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.search_api_switch' && $route_name !== 'search_api_switch.overview') {
      return NULL;
    }
    if ($route_name === 'search_api_switch.overview') {
      return '<p>' . $this->t('Review the plan below before applying it. Applying creates everything disabled; visitors keep using core Search until you cut over, and everything stays reversible until Search is uninstalled.') . '</p>';
    }
    $url = Url::fromRoute('search_api_switch.overview')->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Search API Switch moves a site from the core Search module, which leaves core in Drupal 12, to Search API. It builds a Search API index and views that answer on the same paths with the same <em>keys</em> parameter, replaces the search form blocks in every theme, compares both engines, and records everything it does so it can be rolled back.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Plan') . '</dt><dd>' . $this->t('The <a href=":url">plan</a> lists every search page, block, setting and ranking, what will happen to each, and anything that will behave differently. Nothing is changed by looking at it.', [':url' => $url]) . '</dd>';
    $output .= '<dt>' . $this->t('Apply') . '</dt><dd>' . $this->t('Creates the server (or uses one you choose), the index, one view per content search page and the replacement blocks, all disabled, then indexes your content in batches.') . '</dd>';
    $output .= '<dt>' . $this->t('Verify') . '</dt><dd>' . $this->t("Runs sample queries through both engines as the same user and reports how many of core's top results Search API also returns.") . '</dd>';
    $output .= '<dt>' . $this->t('Cut over') . '</dt><dd>' . $this->t('Enables the views and blocks and disables the core pages and blocks they replace, including any core search block placed since applying. It refuses while the index is incomplete or anything would break.') . '</dd>';
    $output .= '<dt>' . $this->t('Uninstall Search') . '</dt><dd>' . $this->t('Once the site looks right, a confirmation page uninstalls the Search module, which finishes the switch and cannot be undone.') . '</dd>';
    $output .= '<dt>' . $this->t('Roll back') . '</dt><dd>' . $this->t('Removes exactly what the switch created and restores what it disabled, as long as Search is still installed. Anything edited since the switch made it is kept unless you ask otherwise.') . '</dd>';
    $output .= '</dl>';
    $output .= '<p>' . $this->t('Every step is also a Drush command: search-api-switch:plan, :apply, :index, :verify, :cutover, :rollback and :status.') . '</p>';
    return $output;
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirement.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $stage = $this->ledger->stage();
    $requirement = [
      'title' => $this->t('Search API Switch'),
      'severity' => RequirementSeverity::Info,
    ];
    switch ($stage) {
      case SwitchLedger::STAGE_IDLE:
        if (!$this->moduleHandler->moduleExists('search')) {
          $requirement['value'] = $this->t('Core Search is not installed; nothing to switch.');
          break;
        }
        $requirement['value'] = $this->t('Not started');
        $requirement['description'] = $this->t('Core Search leaves core in Drupal 12. <a href=":url">Plan the switch to Search API</a>.', [':url' => Url::fromRoute('search_api_switch.overview')->toString()]);
        break;

      case SwitchLedger::STAGE_APPLYING:
        $requirement['value'] = $this->t('Applying did not finish');
        $requirement['severity'] = RequirementSeverity::Warning;
        $requirement['description'] = $this->t('A plan was only partly applied. <a href=":url">Roll it back</a> and apply it again.', [':url' => Url::fromRoute('search_api_switch.rollback')->toString()]);
        break;

      case SwitchLedger::STAGE_APPLIED:
        $requirement['value'] = $this->t('Applied, not cut over');
        $remaining = $this->remainingItems();
        if ($remaining !== 0) {
          $requirement['severity'] = RequirementSeverity::Warning;
          $requirement['description'] = $remaining === NULL
            ? $this->t('The switch index is missing or disabled.')
            : $this->formatPlural($remaining, '1 item is still waiting to be indexed before cutover.', '@count items are still waiting to be indexed before cutover.');
        }
        else {
          $requirement['description'] = $this->t('Everything is indexed. <a href=":url">Verify and cut over</a> when ready.', [':url' => Url::fromRoute('search_api_switch.verify')->toString()]);
        }
        break;

      case SwitchLedger::STAGE_CUTOVER:
        $requirement['value'] = $this->t('Cut over to Search API');
        if ($this->moduleHandler->moduleExists('search')) {
          $requirement['description'] = $this->t('Core Search is still installed, with its switched pages disabled; rolling back re-enables them. <a href=":url">Uninstall core Search</a> to finish the switch, which ends rollback.', [':url' => Url::fromRoute('search_api_switch.uninstall_search')->toString()]);
        }
        $remaining = $this->remainingItems();
        if ($remaining === NULL) {
          $requirement['severity'] = RequirementSeverity::Warning;
          $requirement['description'] = $this->t('The switch index is missing or disabled, so site search returns nothing.');
        }
        $late = $this->lateCoreBlocks();
        if ($late !== []) {
          $requirement['severity'] = RequirementSeverity::Warning;
          $requirement['description'] = $this->t('These core search form blocks were placed after cutover and do not use the new search: @blocks. Blocks that submit to a switched page are hidden, since that page is disabled; the others submit to whichever core page is enabled. Place the "Exposed form" block of the switch\'s view instead.', ['@blocks' => implode(', ', $late)]);
        }
        break;

      default:
        $requirement['value'] = $this->t('Finished: core Search is uninstalled');
        $requirement['description'] = $this->t('The switch can no longer be rolled back. Search API Switch can be uninstalled; what it built stays.');
    }
    $missing = [];
    foreach (array_keys($this->ledger->created()) as $name) {
      if ($this->ledger->ownership($name) === SwitchLedger::MISSING) {
        $missing[] = $name;
      }
    }
    if ($missing !== [] && in_array($stage, [SwitchLedger::STAGE_APPLIED, SwitchLedger::STAGE_CUTOVER], TRUE)) {
      $requirement['severity'] = RequirementSeverity::Warning;
      $requirement['description'] = $this->t('Configuration the switch created was deleted outside it: @names.', ['@names' => implode(', ', $missing)]);
    }
    $requirements = [];
    $sync = $stage === SwitchLedger::STAGE_IDLE ? NULL : static::syncStorage();
    $sync_stage = $sync === NULL ? NULL : $this->ledger->syncStage($sync);
    if ($sync_stage !== NULL) {
      $requirements['search_api_switch_sync'] = [
        'title' => $this->t('Search API Switch configuration export'),
        'value' => $this->t('Not exported'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('The switch is at stage %active, but the configuration sync directory says %sync. Importing that directory would undo the switch: delete its views, index and server, and re-enable the core search pages and blocks. Export the configuration, or apply and cut over where the export is made.', [
          '%active' => $stage,
          '%sync' => $sync_stage === '' ? $this->t('not started') : $sync_stage,
        ]),
      ];
    }
    return ['search_api_switch' => $requirement] + $requirements;
  }

  /**
   * Implements hook_block_access().
   *
   * After cutover a core search form block that submits to a switched page
   * would throw on render (that page's route is gone with it), taking down
   * every page it is on. Cutover replaces every such block it finds; this
   * hides any placed later until someone replaces it.
   */
  #[Hook('block_access')]
  public function blockAccess(BlockInterface $block, string $operation, AccountInterface $account): AccessResultInterface {
    $key = self::PAGE_SETTING[$block->getPluginId()] ?? NULL;
    if ($operation !== 'view' || $key === NULL) {
      return AccessResult::neutral();
    }
    $result = AccessResult::neutral()->addCacheableDependency($this->configFactory->get(SwitchLedger::CONFIG));
    $settings = $block->get('settings');
    $page_id = is_array($settings) && is_string($settings[$key] ?? NULL) ? $settings[$key] : '';
    if ($page_id === '' || $this->ledger->stage() !== SwitchLedger::STAGE_CUTOVER || !in_array($page_id, array_column($this->ledger->pages(), 'page'), TRUE)) {
      return $result;
    }
    $page = $this->entityTypeManager->hasDefinition('search_page') ? $this->entityTypeManager->getStorage('search_page')->load($page_id) : NULL;
    if ($page instanceof SearchPageInterface) {
      $result->addCacheableDependency($page);
      if ($page->status()) {
        return $result;
      }
    }
    return AccessResult::forbidden('The search page this block submits to was switched to Search API and is disabled.')->inheritCacheability($result);
  }

  /**
   * Implements hook_modules_uninstalled().
   *
   * Once Search is gone the switch is final: the core pages and blocks it
   * disabled were deleted with it, so there is nothing left to restore.
   *
   * @param list<string> $modules
   *   The uninstalled modules.
   * @param bool $is_syncing
   *   Whether a configuration import uninstalled them.
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules, bool $is_syncing): void {
    // A configuration import carries its own ledger.
    if ($is_syncing || !in_array('search', $modules, TRUE)) {
      return;
    }
    if ($this->ledger->stage() === SwitchLedger::STAGE_CUTOVER) {
      $this->ledger->setStage(SwitchLedger::STAGE_FINALIZED);
      $this->ledger->clearModified();
    }
  }

  /**
   * Implements hook_module_preuninstall().
   *
   * Core removes this module's configuration (the ledger) by itself, but not
   * its key-value collection, which holds the last verification report.
   * Nothing else is stored: no state, tables or queues. What the switch
   * built stays, on purpose; roll back first to remove it.
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall(string $module, bool $is_syncing): void {
    if ($module === 'search_api_switch') {
      $this->keyValueFactory->get(SwitchVerifier::COLLECTION)->deleteAll();
    }
  }

  /**
   * Returns the enabled core search form blocks no replacement stands for.
   *
   * @return list<string>
   *   Block IDs.
   */
  protected function lateCoreBlocks(): array {
    if (!$this->entityTypeManager->hasDefinition('block') || !$this->moduleHandler->moduleExists('search')) {
      return [];
    }
    $replaced = [];
    foreach ($this->ledger->created() as $record) {
      if ($record['kind'] === 'block' && $record['source'] !== '') {
        $replaced[$record['source']] = TRUE;
      }
    }
    $late = [];
    $storage = $this->entityTypeManager->getStorage('block');
    $blocks = [];
    foreach (array_keys(self::PAGE_SETTING) as $plugin) {
      $blocks += $storage->loadByProperties(['plugin' => $plugin, 'status' => TRUE]);
    }
    foreach ($blocks as $id => $block) {
      if ($block instanceof BlockInterface && !isset($replaced[$block->getConfigDependencyName()])) {
        $late[] = (string) $id;
      }
    }
    sort($late);
    return $late;
  }

  /**
   * Returns the configuration sync storage, if the site has one.
   *
   * Looked up only here, and lazily: the service throws when no sync
   * directory is configured, so injecting it would break every hook of
   * this class on such a site.
   */
  protected static function syncStorage(): ?StorageInterface {
    try {
      $storage = \Drupal::service('config.storage.sync');
      return $storage instanceof StorageInterface ? $storage : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Returns how many items the switch index has left, or NULL without one.
   */
  protected function remainingItems(): ?int {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $this->ledger->get('index'));
    if (!$index instanceof IndexInterface || !$index->status()) {
      return NULL;
    }
    return $index->getTrackerInstanceIfAvailable()?->getRemainingItemsCount();
  }

}
