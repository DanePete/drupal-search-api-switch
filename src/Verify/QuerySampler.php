<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Verify;

/**
 * Picks sample search words from content titles.
 *
 * Words that appear in many titles make good samples: both engines should
 * find many results, so the comparison says something about ranking, not
 * only about whether anything matched. Among words that are equally common,
 * longer ones win, because short ones tend to be filler. Deterministic, so
 * two runs on the same content compare the same queries.
 */
final class QuerySampler {

  /**
   * Returns up to $count words, most common first.
   *
   * @param list<string> $titles
   *   Content titles.
   * @param int $min_length
   *   Core's minimum word length; shorter words never match.
   * @param int $count
   *   How many words to return.
   *
   * @return list<string>
   *   The words.
   */
  public static function fromTitles(array $titles, int $min_length, int $count): array {
    $frequency = [];
    $min_length = max(3, $min_length);
    foreach ($titles as $title) {
      $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY) ?: [];
      // Count each word once per title: how many titles it appears in.
      foreach (array_unique($words) as $word) {
        if (mb_strlen($word) >= $min_length && !ctype_digit($word)) {
          $frequency[$word] = ($frequency[$word] ?? 0) + 1;
        }
      }
    }
    // Most titles first; among equals, longer words, which say more.
    uksort($frequency, static fn (string $a, string $b): int => [
      $frequency[$b],
      mb_strlen($b),
      $a,
    ] <=> [
      $frequency[$a],
      mb_strlen($a),
      $b,
    ]);
    return array_slice(array_map('strval', array_keys($frequency)), 0, max(0, $count));
  }

  /**
   * Cleans operator-supplied queries: trimmed, unique, non-empty, bounded.
   *
   * @param string $input
   *   One query per line (commas also separate queries).
   * @param int $max
   *   The most queries to keep.
   *
   * @return list<string>
   *   The queries.
   */
  public static function parse(string $input, int $max): array {
    $queries = preg_split('/[\r\n,]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $queries = array_map(static fn (string $query): string => mb_substr(trim($query), 0, 128), $queries);
    $queries = array_values(array_unique(array_filter($queries, static fn (string $query): bool => $query !== '')));
    return array_slice($queries, 0, $max);
  }

}
