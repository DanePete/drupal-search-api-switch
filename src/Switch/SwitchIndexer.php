<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Task\IndexTaskManagerInterface;
use Drupal\search_api_switch\Exception\SwitchException;

/**
 * Indexes the switch's index in batches, for Drush and deploy scripts.
 *
 * The UI uses Search API's own batch. On the command line one process works
 * through the batches and clears the entity memory cache between them, so a
 * site with hundreds of thousands of nodes does not run out of memory.
 */
class SwitchIndexer {

  use StringTranslationTrait;

  /**
   * Constructs the indexer.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected IndexTaskManagerInterface $indexTaskManager,
    protected MemoryCacheInterface $memoryCache,
  ) {}

  /**
   * Returns the switch's index.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   *   When no plan is applied or the index is gone or disabled.
   */
  public function index(): IndexInterface {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $this->ledger->get('index'));
    if (!$index instanceof IndexInterface || !$this->ledger->isActive()) {
      throw SwitchException::because($this->t('No switch index exists. Apply a plan first.'));
    }
    if (!$index->status()) {
      throw SwitchException::because($this->t('The switch index %index is disabled.', ['%index' => (string) $index->label()]));
    }
    return $index;
  }

  /**
   * Indexes everything that is left.
   *
   * @param int $batch_size
   *   Items per batch.
   * @param callable(int, int): void|null $progress
   *   Called after each batch with the done and total counts.
   *
   * @return int
   *   How many items were indexed.
   */
  public function indexAll(int $batch_size = 50, ?callable $progress = NULL): int {
    $index = $this->index();
    // Search API lists items in batches too; finish that first.
    $this->indexTaskManager->addItemsAll($index);
    $tracker = $index->getTrackerInstance();
    $indexed = 0;
    while ($tracker->getRemainingItemsCount() > 0) {
      $count = $index->indexItems(max(1, $batch_size));
      $this->memoryCache->deleteAll();
      if ($count === 0) {
        // Every remaining item failed; Search API logged why. Stop rather
        // than loop forever.
        break;
      }
      $indexed += $count;
      if ($progress !== NULL) {
        $progress($tracker->getIndexedItemsCount(), $tracker->getTotalItemsCount());
      }
    }
    return $indexed;
  }

}
