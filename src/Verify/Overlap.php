<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Verify;

/**
 * Compares the result lists of the two engines.
 *
 * Results are identified as "nid:langcode", because both engines return each
 * translation as its own result.
 */
final class Overlap {

  /**
   * Compares one query's results.
   *
   * @param list<string> $core
   *   Core's top results, best first.
   * @param list<string> $search_api
   *   Search API's top results, best first.
   * @param list<string>|null $matched
   *   Which of core's results Search API matches at all, from a search
   *   limited to them; NULL to judge from $search_api alone.
   *
   * @return array{common: int, coverage: float|null, jaccard: float, found: int, recall: float|null}
   *   - coverage: the share of core's results that are also in Search API's
   *     top results of the same length (ranking agreement); NULL without
   *     core results.
   *   - jaccard: intersection over union of those two lists, 1.0 when both
   *     are empty.
   *   - recall: the share of core's results that Search API matches at all.
   *     Ties in relevance are ordered differently by the two engines, so
   *     this, not coverage, says whether Search API misses what core finds.
   */
  public static function compare(array $core, array $search_api, ?array $matched = NULL): array {
    $core = array_values(array_unique($core));
    $search_api = array_values(array_unique($search_api));
    $top = array_slice($search_api, 0, max(count($core), 1));
    $common = count(array_intersect($core, $top));
    $union = count(array_unique(array_merge($core, $top)));
    $found = count(array_intersect($core, $matched ?? $search_api));
    return [
      'common' => $common,
      'coverage' => $core === [] ? NULL : $common / (float) count($core),
      'jaccard' => $union === 0 ? 1.0 : $common / (float) $union,
      'found' => $found,
      'recall' => $core === [] ? NULL : $found / (float) count($core),
    ];
  }

  /**
   * Summarizes a verification run.
   *
   * @param list<array{core_total: int, search_api_total: int, coverage: float|null, recall?: float|null}> $rows
   *   One row per query.
   *
   * @return array{queries: int, compared: int, mean_coverage: float|null, mean_recall: float|null, regressions: int, gains: int, both_empty: int}
   *   "regressions" counts queries where core found something and Search API
   *   nothing; "gains" the reverse.
   */
  public static function summarize(array $rows): array {
    $coverages = [];
    $recalls = [];
    $regressions = $gains = $both_empty = 0;
    foreach ($rows as $row) {
      if ($row['coverage'] !== NULL) {
        $coverages[] = $row['coverage'];
        $recalls[] = $row['recall'] ?? $row['coverage'];
      }
      if ($row['core_total'] > 0 && $row['search_api_total'] === 0) {
        $regressions++;
      }
      elseif ($row['core_total'] === 0 && $row['search_api_total'] > 0) {
        $gains++;
      }
      elseif ($row['core_total'] === 0 && $row['search_api_total'] === 0) {
        $both_empty++;
      }
    }
    return [
      'queries' => count($rows),
      'compared' => count($coverages),
      'mean_coverage' => $coverages === [] ? NULL : array_sum($coverages) / (float) count($coverages),
      'mean_recall' => $recalls === [] ? NULL : array_sum($recalls) / (float) count($recalls),
      'regressions' => $regressions,
      'gains' => $gains,
      'both_empty' => $both_empty,
    ];
  }

}
