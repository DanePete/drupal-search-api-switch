<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Benchmark;

use Drupal\Core\Database\Database;
use Drupal\node\Entity\Node;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\Tests\search_api_switch\Kernel\SwitchKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Times plan, apply, index and verify on a site of realistic size.
 *
 * A benchmark, not a test: it asserts no timings, and no test suite runs it
 * (it is outside tests/src/Kernel, and CI selects only the
 * "search_api_switch" group). Run it on purpose, and read the results from
 * search_api_switch-benchmark.txt in the browser output directory:
 *
 * @code
 * scripts/module-test.sh web/modules/contrib/search_api_switch/tests/src/Benchmark kernel
 * @endcode
 *
 * The figures in the best-in-class report come from here, with the machine
 * and load they were taken on.
 */
#[Group('search_api_switch_benchmark')]
#[RunTestsInSeparateProcesses]
class SwitchBenchmarkTest extends SwitchKernelTestBase {

  /**
   * Content items.
   */
  protected const NODES = 1500;

  /**
   * Times each step.
   */
  public function testTimings(): void {
    $words = ['acme', 'northwind', 'catalogue', 'parts', 'tea', 'anvil', 'skates', 'review', 'guide'];
    for ($i = 0; $i < self::NODES; $i++) {
      Node::create([
        'type' => $i % 3 ? 'article' : 'page',
        'title' => sprintf('%s %s item %05d', ucfirst($words[$i % 9]), $words[($i * 7) % 9], $i),
        'uid' => 0,
      ])->save();
    }
    \Drupal::service('entity.memory_cache')->deleteAll();
    $this->placeSearchBlock('stark_search');
    $this->updateCoreIndex();

    $options = new PlanOptions();
    $start = microtime(TRUE);
    $plan = $this->plan($options);
    $this->record('plan', microtime(TRUE) - $start, 'one plan, cold caches');

    $start = microtime(TRUE);
    \Drupal::service('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    $this->record('apply', microtime(TRUE) - $start, 'configuration only, includes installing search_api_db and tracking every item');

    $start = microtime(TRUE);
    $indexed = \Drupal::service('search_api_switch.indexer')->indexAll(50);
    $elapsed = microtime(TRUE) - $start;
    $this->record('index', $elapsed, sprintf('%d items, %.0f items/s', $indexed, $indexed / max($elapsed, 0.001)));
    $this->assertSame(self::NODES, $indexed);

    $start = microtime(TRUE);
    $report = \Drupal::service('search_api_switch.verifier')->verify([...$words, 'item']);
    $this->record('verify', microtime(TRUE) - $start, '10 queries through both engines');
    $this->assertCount(10, $report['rows']);
  }

  /**
   * Appends a measurement to the results file, when output is kept.
   *
   * Tests run in separate processes, where printing fails the test.
   */
  protected function record(string $step, float $seconds, string $note): void {
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (is_string($directory) && $directory !== '' && is_dir($directory) && is_writable($directory)) {
      $line = sprintf("%s: %.3f s (%s; %d nodes; %s)\n", $step, $seconds, $note, self::NODES, Database::getConnection()->databaseType());
      file_put_contents($directory . '/search_api_switch-benchmark.txt', $line, FILE_APPEND);
    }
  }

}
