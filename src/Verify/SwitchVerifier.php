<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Verify;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search\SearchPageInterface;
use Drupal\search_api\Plugin\views\query\SearchApiQuery;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\views\ViewEntityInterface;

/**
 * Runs the same queries through core Search and the new view, and compares.
 *
 * Both engines run as the same account (anonymous unless told otherwise), so
 * node access applies equally to both. The comparison is stored so cutover
 * can check that it happened and what it found.
 */
class SwitchVerifier {

  use StringTranslationTrait;

  /**
   * How many results are compared per query: core's first page.
   */
  public const TOP = 10;

  /**
   * The most queries one run compares; each renders up to ten core results.
   */
  public const MAX_QUERIES = 20;

  /**
   * Key-value collection and key of the last report.
   */
  public const COLLECTION = 'search_api_switch';
  public const REPORT_KEY = 'verification';

  /**
   * Constructs the verifier.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected AccountSwitcherInterface $accountSwitcher,
    protected MessengerInterface $messenger,
    protected RendererInterface $renderer,
    protected PagerManagerInterface $pagerManager,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Suggests sample queries from the titles of recently changed content.
   *
   * @return list<string>
   *   Up to $count words.
   */
  public function sampleQueries(int $count = 10): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->sort('changed', 'DESC')
      ->range(0, 200)
      ->execute();
    $titles = [];
    // Load in small chunks so a site with very large nodes stays in memory.
    foreach (array_chunk($ids, 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        $titles[] = (string) $node->label();
      }
      $storage->resetCache($chunk);
    }
    $min = (int) ($this->configFactory->get('search.settings')->get('index.minimum_word_size') ?? 3);
    return QuerySampler::fromTitles($titles, $min, $count);
  }

  /**
   * Compares both engines for the given queries and stores the report.
   *
   * @param list<string> $queries
   *   The queries; at most MAX_QUERIES are used.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The account to search as; anonymous when NULL.
   *
   * @return array{ran: int, account: string, access: array{core: bool, search_api: bool}, page: string, view: string, rows: list<array<string, mixed>>, summary: array<string, mixed>}
   *   The report.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   *   When there is nothing to compare.
   */
  public function verify(array $queries, ?AccountInterface $account = NULL): array {
    if (!in_array($this->ledger->stage(), [SwitchLedger::STAGE_APPLIED, SwitchLedger::STAGE_CUTOVER], TRUE)) {
      throw SwitchException::because($this->t('Apply a plan before verifying it.'));
    }
    $switched = $this->ledger->comparablePage();
    if ($switched === NULL) {
      throw SwitchException::because($this->t("Only Google-backed search pages were switched. Their results come from Google, which is never called from here, so there is nothing to compare; check the new pages by hand."));
    }
    $page_entity = $this->entityTypeManager->hasDefinition('search_page') ? $this->entityTypeManager->getStorage('search_page')->load($switched['page']) : NULL;
    if (!$page_entity instanceof SearchPageInterface) {
      throw SwitchException::because($this->t('Core search page %page is gone, so there is nothing to compare against.', ['%page' => $switched['page']]));
    }
    $view_entity = $this->entityTypeManager->getStorage('view')->load($switched['view']);
    if (!$view_entity instanceof ViewEntityInterface) {
      throw SwitchException::because($this->t('View %view is gone. Roll back and apply the plan again.', ['%view' => $switched['view']]));
    }
    $queries = array_slice(array_values(array_filter($queries, static fn (string $query): bool => trim($query) !== '')), 0, self::MAX_QUERIES);
    if ($queries === []) {
      throw SwitchException::because($this->t('Enter at least one query to compare.'));
    }

    $account ??= new AnonymousUserSession();
    // Each engine answers only what its page would let this account see:
    // core checks "search content" and its plugin's own access, the view its
    // access plugin. Running the queries directly would skip both.
    $core_access = $account->hasPermission('search content') && $page_entity->access('view', $account);
    $view_access = $view_entity->getExecutable()->access('default', $account);
    // Searching adds warnings (short words, empty results) meant for
    // visitors; keep them out of the operator's messages.
    $messages = $this->messenger->all();
    $rows = [];
    $this->accountSwitcher->switchTo($account);
    try {
      foreach ($queries as $query) {
        $none = ['total' => 0, 'ids' => []];
        $core = $core_access ? $this->renderer->executeInRenderContext(new RenderContext(), fn (): array => $this->coreResults($page_entity, $query)) : $none;
        $search_api = $view_access ? $this->renderer->executeInRenderContext(new RenderContext(), fn (): array => $this->viewResults($view_entity, $query)) : $none;
        // Does Search API match core's results at all, wherever it ranks
        // them? Ask it, limited to those results.
        $matched = $view_access && $core['ids'] !== []
          ? $this->renderer->executeInRenderContext(new RenderContext(), fn (): array => $this->viewResults($view_entity, $query, $core['ids']))['ids']
          : [];
        $rows[] = [
          'query' => $query,
          'core_total' => $core['total'],
          'core' => $core['ids'],
          'search_api_total' => $search_api['total'],
          'search_api' => $search_api['ids'],
        ] + Overlap::compare($core['ids'], $search_api['ids'], $matched);
      }
    }
    finally {
      $this->accountSwitcher->switchBack();
      $this->messenger->deleteAll();
      foreach ($messages as $type => $list) {
        foreach ($list as $message) {
          $this->messenger->addMessage($message, $type);
        }
      }
    }

    $report = [
      'ran' => $this->time->getCurrentTime(),
      'account' => $account->isAnonymous() ? 'anonymous' : 'user',
      'access' => ['core' => $core_access, 'search_api' => $view_access],
      'page' => $switched['page'],
      'view' => $switched['view'],
      'rows' => $rows,
      'summary' => Overlap::summarize($rows),
    ];
    $this->store()->set(self::REPORT_KEY, $report);
    return $report;
  }

  /**
   * Returns the last stored report, if any.
   *
   * @return array<string, mixed>|null
   *   The report.
   */
  public function lastReport(): ?array {
    $report = $this->store()->get(self::REPORT_KEY);
    return is_array($report) ? $report : NULL;
  }

  /**
   * Forgets the stored report; a rollback makes it meaningless.
   */
  public function clear(): void {
    $this->store()->delete(self::REPORT_KEY);
  }

  /**
   * Runs a query through core's content search page.
   *
   * @return array{total: int, ids: list<string>}
   *   The total and the top result IDs.
   */
  protected function coreResults(SearchPageInterface $page, string $query): array {
    $plugin = $page->getPlugin();
    $plugin->setSearch($query, ['keys' => $query], []);
    if (!$plugin->isSearchExecutable()) {
      return ['total' => 0, 'ids' => []];
    }
    // Core pages its query through a fresh pager element each time; the
    // total lives on that pager, and there is none when core short-circuits.
    $element_before = $this->pagerManager->getMaxPagerElementId();
    $ids = [];
    foreach ($plugin->execute() as $result) {
      if (isset($result['node']) && is_object($result['node']) && method_exists($result['node'], 'id')) {
        $ids[] = $result['node']->id() . ':' . ($result['langcode'] ?? '');
      }
    }
    $element_after = $this->pagerManager->getMaxPagerElementId();
    $pager = $element_after > $element_before ? $this->pagerManager->getPager($element_after) : NULL;
    // The database hands the count back as a string.
    $total = $pager !== NULL ? (int) $pager->getTotalItems() : count($ids);
    return ['total' => $total, 'ids' => array_slice($ids, 0, self::TOP)];
  }

  /**
   * Runs a query through the switch's view, as visitors will after cutover.
   *
   * The default display is executed: the page displays inherit everything
   * from it and stay disabled until cutover.
   *
   * @param \Drupal\views\ViewEntityInterface $view_entity
   *   The view.
   * @param string $query
   *   The keywords.
   * @param list<string> $only
   *   When given, only these results ("nid:langcode") are searched for.
   *
   * @return array{total: int, ids: list<string>}
   *   The total and the top result IDs.
   */
  protected function viewResults(ViewEntityInterface $view_entity, string $query, array $only = []): array {
    $view = $view_entity->getExecutable();
    try {
      $view->setDisplay('default');
      $view->setExposedInput(['keys' => $query]);
      $view->setItemsPerPage($only === [] ? self::TOP : count($only));
      $view->setCurrentPage(0);
      $view->preExecute();
      $view->build();
      if ($only !== []) {
        // Ask Search API directly, limited to these items: the view's own
        // execution would be served from its results cache, whose key does
        // not see a condition added at this point.
        $search = $view->getQuery() instanceof SearchApiQuery ? $view->getQuery()->getSearchApiQuery() : NULL;
        if ($search === NULL) {
          return ['total' => 0, 'ids' => []];
        }
        $restricted = clone $search;
        $restricted->addCondition('search_api_id', array_map(static fn (string $id): string => 'entity:node/' . $id, $only), 'IN');
        $restricted->range(0, count($only));
        $ids = [];
        foreach (array_keys($restricted->execute()->getResultItems()) as $item_id) {
          if (preg_match('#^entity:node/(\d+):(.+)$#', (string) $item_id, $matches)) {
            $ids[] = $matches[1] . ':' . $matches[2];
          }
        }
        return ['total' => count($ids), 'ids' => $ids];
      }
      $view->execute();
      $ids = [];
      foreach ($view->result as $row) {
        $item_id = isset($row->_item) ? $row->_item->getId() : (string) ($row->search_api_id ?? '');
        // "entity:node/12:en" becomes "12:en", core's form.
        if (preg_match('#^entity:node/(\d+):(.+)$#', $item_id, $matches)) {
          $ids[] = $matches[1] . ':' . $matches[2];
        }
      }
      return ['total' => (int) $view->total_rows, 'ids' => $ids];
    }
    finally {
      $view->destroy();
    }
  }

  /**
   * Returns the key-value store for reports.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

}
