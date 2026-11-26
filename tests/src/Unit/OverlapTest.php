<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Unit;

use Drupal\search_api_switch\Verify\Overlap;
use Drupal\search_api_switch\Verify\QuerySampler;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the comparison metrics and the query sampler.
 */
#[CoversClass(Overlap::class)]
#[CoversClass(QuerySampler::class)]
#[Group('search_api_switch')]
class OverlapTest extends UnitTestCase {

  /**
   * Coverage and Jaccard on real numbers, including the empty edges.
   */
  public function testCompare(): void {
    // Search API has 3 of core's 4 in its top 4, plus one more.
    $this->assertSame(
      ['common' => 3, 'coverage' => 0.75, 'jaccard' => 0.6, 'found' => 3, 'recall' => 0.75],
      Overlap::compare(['1:en', '2:en', '3:en', '4:en'], ['2:en', '1:en', '3:en', '9:en']),
    );
    // Core's fourth result is further down Search API's list: ranked
    // differently, not missed.
    $this->assertSame(
      ['common' => 3, 'coverage' => 0.75, 'jaccard' => 0.6, 'found' => 4, 'recall' => 1.0],
      Overlap::compare(['1:en', '2:en', '3:en', '4:en'], ['2:en', '1:en', '3:en', '9:en'], [
        '1:en',
        '2:en',
        '3:en',
        '4:en',
      ]),
    );
    // Search API does not match core's third result at all.
    $this->assertSame(
      ['common' => 2, 'coverage' => 0.5, 'jaccard' => 2 / 6, 'found' => 3, 'recall' => 0.75],
      Overlap::compare(['1:en', '2:en', '3:en', '4:en'], ['2:en', '1:en', '8:en', '9:en', '7:en', '6:en'], [
        '1:en',
        '2:en',
        '4:en',
      ]),
    );
    // Translations are separate results.
    $this->assertSame(['common' => 0, 'coverage' => 0.0, 'jaccard' => 0.0, 'found' => 0, 'recall' => 0.0], Overlap::compare([
      '1:en',
    ], ['1:de']));
    // Nothing from core: coverage and recall are undefined, not zero.
    $this->assertSame(['common' => 0, 'coverage' => NULL, 'jaccard' => 0.0, 'found' => 0, 'recall' => NULL], Overlap::compare([], [
      '5:en',
    ]));
    // Both empty agree completely.
    $this->assertSame(['common' => 0, 'coverage' => NULL, 'jaccard' => 1.0, 'found' => 0, 'recall' => NULL], Overlap::compare([], []));
    // Duplicates are counted once.
    $this->assertSame(['common' => 1, 'coverage' => 1.0, 'jaccard' => 1.0, 'found' => 1, 'recall' => 1.0], Overlap::compare([
      '1:en',
      '1:en',
    ], ['1:en']));
  }

  /**
   * The summary averages coverage over comparable queries only.
   */
  public function testSummarize(): void {
    $summary = Overlap::summarize([
      ['core_total' => 12, 'search_api_total' => 9, 'coverage' => 0.8, 'recall' => 1.0],
      ['core_total' => 3, 'search_api_total' => 0, 'coverage' => 0.0, 'recall' => 0.0],
      ['core_total' => 0, 'search_api_total' => 4, 'coverage' => NULL],
      ['core_total' => 0, 'search_api_total' => 0, 'coverage' => NULL],
    ]);
    $this->assertSame(4, $summary['queries']);
    $this->assertSame(2, $summary['compared']);
    $this->assertEqualsWithDelta(0.4, $summary['mean_coverage'], 1e-9);
    $this->assertEqualsWithDelta(0.5, $summary['mean_recall'], 1e-9);
    $this->assertSame(1, $summary['regressions']);
    $this->assertSame(1, $summary['gains']);
    $this->assertSame(1, $summary['both_empty']);
    $this->assertNull(Overlap::summarize([])['mean_coverage']);
  }

  /**
   * Samples are the commonest words, longer ones first among equals.
   */
  public function testSampler(): void {
    $titles = [
      'Acme anvils for every workshop',
      'Acme rocket skates review',
      'Visiting the Acme factory',
      'Northwind tea imports',
      'Northwind coffee: a guide',
      'Café Northwind in 2026',
      'Ein Café für Acme',
    ];
    $this->assertSame(['acme', 'northwind', 'café', 'visiting', 'workshop'], QuerySampler::fromTitles($titles, 3, 5));
    // A higher minimum length drops short words; numbers never count.
    $this->assertNotContains('2026', QuerySampler::fromTitles($titles, 3, 50));
    $this->assertNotContains('tea', QuerySampler::fromTitles($titles, 4, 50));
    $this->assertSame([], QuerySampler::fromTitles([], 3, 5));
    $this->assertSame([], QuerySampler::fromTitles($titles, 3, 0));
  }

  /**
   * Operator input is trimmed, deduplicated and bounded.
   */
  public function testParse(): void {
    $this->assertSame(['acme', 'northwind tea', 'café'], QuerySampler::parse("  acme \n\nnorthwind tea\r\nacme, café ,", 20));
    $this->assertSame(['a', 'b'], QuerySampler::parse("a\nb\nc", 2));
    $this->assertSame(128, mb_strlen(QuerySampler::parse(str_repeat('é', 300), 20)[0]));
    $this->assertSame([], QuerySampler::parse(" \n , ", 20));
  }

}
