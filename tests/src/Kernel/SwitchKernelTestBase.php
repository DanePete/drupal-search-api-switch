<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\block\Entity\Block;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search\Entity\SearchPage;
use Drupal\search\Plugin\SearchIndexingInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\views\ResultRow;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\Tests\search_api_switch\Traits\RequiresSearchTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\views\Entity\View;

/**
 * Sets up a small made-up site that uses core Search.
 *
 * Content is about two fictional companies, Acme and Northwind, so that
 * searches have predictable answers.
 */
abstract class SwitchKernelTestBase extends KernelTestBase {

  use RequiresSearchTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'field',
    'filter',
    'node',
    'path_alias',
    'search',
    'search_api',
    'search_api_switch',
    // On Drupal 12, lets Search API 1.43's database backend install.
    'search_api_switch_backend_test',
    'system',
    'text',
    'user',
    'views',
  ];

  /**
   * The nodes, keyed by title.
   *
   * @var array<string, \Drupal\node\NodeInterface>
   */
  protected array $nodes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->requireSearch();
    parent::setUp();
    // Content search lives in search_node on 11.4 and in contributed
    // Search, user search in contributed Search's search_user.
    if (static::searchPluginModules() !== []) {
      $this->enableModules(static::searchPluginModules());
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('search', ['search_index', 'search_dataset', 'search_total']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['system', 'filter', 'node', 'search', 'search_api', 'search_api_switch', 'user']);
    // The fixture's content belongs to the anonymous user, who must exist,
    // as on a real site: core's content search adds the author as a cache
    // dependency.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    // The test module changes what the database backend declares; build the
    // module list again with it in place.
    \Drupal::service('extension.list.module')->reset();
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();

    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $id) {
      $role = Role::load($id);
      $this->assertNotNull($role);
      $role->grantPermission('access content')
        ->grantPermission('search content')
        ->save();
    }

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();

    // Depending on the core version, installing configuration may already
    // have created the content page from optional config.
    $page = SearchPage::load('node_search') ?? SearchPage::create(['id' => 'node_search', 'plugin' => 'node_search']);
    $page->set('label', 'Content')
      ->set('path', 'node')
      ->set('weight', -10)
      ->set('configuration', ['rankings' => []])
      ->enable()
      ->save();
    $this->config('search.settings')->set('default_page', 'node_search')->save();
  }

  /**
   * Creates the standard set of made-up content.
   */
  protected function createContent(): void {
    $titles = [
      'Acme anvils for every workshop' => 'article',
      'Acme rocket skates review' => 'article',
      'Northwind tea imports' => 'article',
      'Northwind coffee roasting guide' => 'page',
      'Visiting the Acme factory' => 'page',
      'Unpublished Acme roadmap' => 'article',
    ];
    foreach ($titles as $title => $type) {
      $this->nodes[$title] = $this->createNode($title, $type, !str_starts_with($title, 'Unpublished'));
    }
  }

  /**
   * Creates and saves a node.
   */
  protected function createNode(string $title, string $type = 'article', bool $published = TRUE): NodeInterface {
    $node = Node::create(['type' => $type, 'title' => $title, 'status' => $published, 'uid' => 0]);
    $node->save();
    return $node;
  }

  /**
   * Places a core search form block.
   *
   * @param string $id
   *   The block ID.
   * @param string|null $page
   *   The search page it submits to, or NULL for the default page.
   * @param string $theme
   *   The theme.
   * @param string $region
   *   The region.
   * @param int $weight
   *   The weight.
   */
  protected function placeSearchBlock(string $id, ?string $page = NULL, string $theme = 'stark', string $region = 'header', int $weight = -5): Block {
    $block = Block::create([
      'id' => $id,
      'theme' => $theme,
      'region' => $region,
      'weight' => $weight,
      'plugin' => 'search_form_block',
      'settings' => [
        'id' => 'search_form_block',
        'label' => 'Search',
        'label_display' => '0',
        'provider' => 'search',
        'page_id' => $page,
      ],
      'visibility' => [
        'request_path' => [
          'id' => 'request_path',
          'negate' => TRUE,
          'pages' => '/user/*',
          'context_mapping' => [],
        ],
      ],
    ]);
    $block->save();
    return $block;
  }

  /**
   * Updates core's own search index.
   */
  protected function updateCoreIndex(): void {
    $plugin = \Drupal::service('plugin.manager.search')->createInstance('node_search');
    $this->assertInstanceOf(SearchIndexingInterface::class, $plugin);
    // Core indexes "cron_limit" items per call; keep going until done.
    do {
      $plugin->updateIndex();
    } while ($plugin->indexStatus()['remaining'] > 0);
    \Drupal::service('search.index')->updateWordWeights([]);
  }

  /**
   * Builds the plan for options.
   */
  protected function plan(?PlanOptions $options = NULL): Plan {
    return \Drupal::service('search_api_switch.planner')->plan($options ?? new PlanOptions());
  }

  /**
   * Applies the plan for options, and indexes everything.
   */
  protected function applyPlan(?PlanOptions $options = NULL): Plan {
    $options ??= new PlanOptions();
    $plan = $this->plan($options);
    $this->assertFalse($plan->isBlocked(), implode("\n", array_map(static fn ($notice): string => $notice->code . ': ' . $notice->message, $plan->notices())));
    \Drupal::service('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());
    $this->loadIndex($plan->index['id'])->indexItems();
    return $plan;
  }

  /**
   * Returns the ledger from the current container.
   *
   * Tests read services through \Drupal: applying a plan can install the
   * database backend, which rebuilds the container.
   */
  protected function ledger(): SwitchLedger {
    return \Drupal::service('search_api_switch.ledger');
  }

  /**
   * Loads a view that must exist.
   */
  protected function loadView(string $id): View {
    $view = View::load($id);
    $this->assertNotNull($view, "View $id exists.");
    return $view;
  }

  /**
   * Loads a block that must exist.
   */
  protected function loadBlock(string $id): Block {
    $block = Block::load($id);
    $this->assertNotNull($block, "Block $id exists.");
    return $block;
  }

  /**
   * Loads a search page that must exist.
   */
  protected function loadPage(string $id): SearchPage {
    $page = SearchPage::load($id);
    $this->assertNotNull($page, "Search page $id exists.");
    return $page;
  }

  /**
   * Loads a search index that must exist.
   */
  protected function loadIndex(string $id): IndexInterface {
    $index = Index::load($id);
    $this->assertNotNull($index, "Index $id exists.");
    return $index;
  }

  /**
   * Executes a view display with keys and returns "nid:langcode" IDs.
   *
   * @return list<string>
   *   Result IDs.
   */
  protected function viewResults(string $view_id, string $keys, string $display = 'default'): array {
    $view = $this->loadView($view_id)->getExecutable();
    $view->setDisplay($display);
    $view->setExposedInput(['keys' => $keys]);
    $view->execute();
    $ids = [];
    foreach ($view->result as $row) {
      $this->assertInstanceOf(ResultRow::class, $row);
      $ids[] = (string) preg_replace('#^entity:node/(\d+):(.+)$#', '$1:$2', $row->_item->getId());
    }
    $view->destroy();
    return $ids;
  }

}
