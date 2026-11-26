<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\Core\Database\Database;
use Drupal\node\Entity\Node;
use Drupal\search_api_switch\Plan\PlanOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards how the cost of each step grows with content, deterministically.
 *
 * Nothing here measures time: a wall-clock limit measures the machine, not
 * the code. The guards count what the code does instead. Planning, applying
 * and verifying run the same queries on a larger site, and indexing works
 * through the content in batches of the requested size, freeing memory
 * between them. Timings at realistic sizes come from the benchmark in
 * tests/src/Benchmark, which no test suite runs; its figures are in the
 * best-in-class report.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchPerformanceTest extends SwitchKernelTestBase {

  /**
   * Content items on the small site.
   */
  protected const SMALL = 20;

  /**
   * Content items on the larger site: enough that per-item work would show.
   */
  protected const LARGE = 220;

  /**
   * Planning runs the same queries whatever the amount of content.
   */
  public function testPlanQueriesDoNotGrowWithContent(): void {
    $this->createNodes(self::SMALL);
    $this->placeSearchBlock('stark_search');
    // Warm caches first: discovery is a one-off cost, not the plan's.
    $this->plan();
    $small = $this->countQueries(fn () => $this->plan());
    $this->createNodes(self::LARGE - self::SMALL);
    $large = $this->countQueries(fn () => $this->plan());
    $this->assertCount(count($small), $large, "Planning ran a different number of queries on more content:\n" . $this->grown($small, $large));
  }

  /**
   * Applying costs no query per content item.
   *
   * Search API lists every item for tracking while the index is created.
   * Its queries on the content and tracking tables are left out; the rest
   * of its tracking works in chunks of 50 items, so on 200 more items
   * applying may run a few more queries, but nowhere near one per item.
   */
  public function testApplyQueriesDoNotGrowWithContent(): void {
    $this->placeSearchBlock('stark_search');
    $this->createNodes(self::SMALL);
    // A first run warms discovery and installs code paths once.
    $this->applyAndRollBack();
    $small = $this->applyAndRollBack();
    $this->createNodes(self::LARGE - self::SMALL);
    $large = $this->applyAndRollBack();
    $growth = count($large) - count($small);
    $this->assertLessThan(intdiv(self::LARGE - self::SMALL, 10), $growth, "Applying ran $growth more queries on " . (self::LARGE - self::SMALL) . " more items:\n" . $this->grown($small, $large));
  }

  /**
   * Comparing both engines costs the same per query on any site.
   */
  public function testVerifyQueriesDoNotGrowWithContent(): void {
    $this->createNodes(self::SMALL);
    $this->updateCoreIndex();
    $this->applyPlan();
    $verifier = \Drupal::service('search_api_switch.verifier');
    $verifier->verify(['acme']);
    $small = $this->countQueries(static fn () => $verifier->verify(['acme']));

    $this->createNodes(self::LARGE - self::SMALL);
    $this->updateCoreIndex();
    \Drupal::service('search_api_switch.indexer')->indexAll();
    $verifier->verify(['acme']);
    $large = $this->countQueries(static fn () => $verifier->verify(['acme']));
    $this->assertCount(count($small), $large, "Verifying one query ran a different number of queries on more content:\n" . $this->grown($small, $large));
  }

  /**
   * Indexing works in batches of the requested size and frees memory.
   */
  public function testIndexingWorksInBatches(): void {
    $nodes = $this->createNodes(120);
    $this->applyPlanWithoutIndexing();
    $batches = [];
    $cache = \Drupal::service('entity.memory_cache');
    $indexed = \Drupal::service('search_api_switch.indexer')->indexAll(50, function (int $done, int $total) use (&$batches, $cache, $nodes): void {
      // Loaded content does not pile up between batches.
      $this->assertFalse($cache->get('values:node:' . reset($nodes)), 'Content stays in memory between batches.');
      $batches[] = [$done, $total];
    });
    $this->assertSame(120, $indexed);
    $this->assertSame([[50, 120], [100, 120], [120, 120]], $batches);
  }

  /**
   * Creates made-up nodes that all match "acme".
   *
   * @return list<int>
   *   The node IDs.
   */
  protected function createNodes(int $count): array {
    $words = ['northwind', 'catalogue', 'parts', 'tea', 'anvil', 'skates', 'review', 'guide'];
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
      $node = Node::create([
        'type' => $i % 3 ? 'article' : 'page',
        'title' => sprintf('Acme %s %s item %05d', $words[$i % 8], $words[($i * 3) % 8], $i),
        'uid' => 0,
      ]);
      $node->save();
      $ids[] = (int) $node->id();
    }
    \Drupal::service('entity.memory_cache')->deleteAll();
    return $ids;
  }

  /**
   * Applies the default plan without indexing it.
   */
  protected function applyPlanWithoutIndexing(): void {
    $options = new PlanOptions();
    \Drupal::service('search_api_switch.applier')->applyAll($options, $this->plan($options)->fingerprint());
  }

  /**
   * Applies the default plan, rolls it back, and returns the queries.
   *
   * @return list<string>
   *   The queries the switch ran while applying, without Search API's
   *   tracking of every item, and with literal values masked.
   */
  protected function applyAndRollBack(): array {
    $plan = $this->plan();
    $queries = $this->countQueries(fn () => \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint()));
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    return array_values(array_filter($queries, static fn (string $query): bool => !preg_match('/search_api_item|search_api_task|node_field_data|node_access|["`][a-z0-9_]*node["`]/i', $query)));
  }

  /**
   * Lists the queries that ran more often in the second list, for messages.
   *
   * @param list<string> $before
   *   The queries of the first run.
   * @param list<string> $after
   *   The queries of the second run.
   */
  protected function grown(array $before, array $after): string {
    $counts = array_count_values($before);
    $lines = [];
    foreach (array_count_values($after) as $query => $count) {
      if ($count > ($counts[$query] ?? 0)) {
        $lines[] = sprintf('%+d %s', $count - ($counts[$query] ?? 0), $query);
      }
    }
    return implode("\n", $lines);
  }

  /**
   * Runs a callable and returns the queries it ran.
   *
   * @return list<string>
   *   The queries, with placeholders but not values, in order.
   */
  protected function countQueries(callable $step): array {
    $key = 'search_api_switch_' . uniqid();
    Database::startLog($key);
    $step();
    $log = Database::getLog($key);
    Database::getConnection()->getLogger()?->end($key);
    return array_values(array_map(static fn (array $entry): string => (string) $entry['query'], $log));
  }

}
