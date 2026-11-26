<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

/**
 * A reviewable description of everything a switch will create and change.
 *
 * The plan is computed, never stored: applying rebuilds it from the live site
 * with the same options and refuses to go ahead unless the fingerprint matches
 * the one the operator reviewed. That is what makes "the plan you read is the
 * plan that runs" true even when the site changes in between.
 *
 * @phpstan-type PagePlan array{id: string, label: string, path: string, plugin: string, status: bool, decision: string, reason: string, view: string, paths: list<string>, default: bool, min_length: int}
 * @phpstan-type BlockPlan array{id: string, theme: string, region: string, weight: int, status: bool, page: string, label: string, decision: string, reason: string, replacement: string, view: string}
 */
final class Plan {

  public const DECISION_MIGRATE = 'migrate';
  public const DECISION_SKIP = 'skip';
  public const DECISION_REPLACE = 'replace';
  public const DECISION_KEEP = 'keep';

  /**
   * Findings, in the order they were made.
   *
   * @var list<\Drupal\search_api_switch\Plan\Notice>
   */
  private array $notices = [];

  /**
   * Constructs a plan.
   *
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The options the plan was built from.
   * @param array<string, PagePlan> $pages
   *   Every core search page and what happens to it.
   * @param array<string, BlockPlan> $blocks
   *   Every core search form block and what happens to it.
   * @param array{mode: string, id: string, label: string, backend: string, install_module: string, values: array<string, mixed>} $server
   *   The server to create ("create") or use ("reuse"); "values" holds the
   *   entity values when creating.
   * @param array{id: string, label: string, values: array<string, mixed>} $index
   *   The index to create, with its full entity values.
   * @param array{type: string, perm: string, roles: list<string>} $access
   *   Who may use the new search pages: a permission or a list of roles.
   * @param list<\Drupal\search_api_switch\Plan\PlanStep> $steps
   *   What applying does, in order.
   * @param list<\Drupal\search_api_switch\Plan\PlanStep> $cutoverSteps
   *   What cutting over will do later, for review now.
   * @param string $defaultLangcode
   *   The language new configuration is written in.
   * @param array<string, mixed> $stats
   *   Content counts and index progress: informative, never part of the
   *   fingerprint, because content changes all the time.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Initial findings.
   */
  public function __construct(
    public readonly PlanOptions $options,
    public readonly array $pages,
    public readonly array $blocks,
    public readonly array $server,
    public readonly array $index,
    public readonly array $access,
    public readonly array $steps,
    public readonly array $cutoverSteps,
    public readonly string $defaultLangcode,
    public readonly array $stats = [],
    array $notices = [],
  ) {
    foreach ($notices as $notice) {
      $this->addNotice($notice);
    }
  }

  /**
   * Adds a finding; event subscribers use this to flag site-specific issues.
   */
  public function addNotice(Notice $notice): void {
    $this->notices[] = $notice;
  }

  /**
   * Returns all findings.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   The notices.
   */
  public function notices(): array {
    return $this->notices;
  }

  /**
   * Returns the findings of one severity.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   The notices.
   */
  public function noticesOf(Severity $severity): array {
    return array_values(array_filter($this->notices, static fn (Notice $notice): bool => $notice->severity === $severity));
  }

  /**
   * Whether any finding stops the plan from being applied.
   */
  public function isBlocked(): bool {
    return $this->noticesOf(Severity::Error) !== [];
  }

  /**
   * Returns the pages that will get a Search API view.
   *
   * @return array<string, PagePlan>
   *   The migrated pages keyed by page ID.
   */
  public function migratedPages(): array {
    return array_filter($this->pages, static fn (array $page): bool => $page['decision'] === self::DECISION_MIGRATE);
  }

  /**
   * Returns the blocks that will get a Search API replacement.
   *
   * @return array<string, BlockPlan>
   *   The replaced blocks keyed by block ID.
   */
  public function replacedBlocks(): array {
    return array_filter($this->blocks, static fn (array $block): bool => $block['decision'] === self::DECISION_REPLACE);
  }

  /**
   * Returns a hash of every decision in the plan.
   *
   * Only what decides what gets created goes in: codes, targets and
   * definitions. Messages, step summaries, the "reason" texts and labels are
   * left out because they are translated into the reader's interface
   * language (labels through configuration overrides too), so the same plan
   * fingerprints the same in any language, in the UI and in Drush. Volatile
   * findings, such as core's indexing progress, change with content and are
   * left out as well.
   */
  public function fingerprint(): string {
    // The page selection is left out of the options: the per-page decisions
    // below already say what it means, so "every enabled page" and an
    // explicit list of the same pages fingerprint the same.
    $options = $this->options->values();
    unset($options['pages']);
    $texts = ['reason' => TRUE, 'label' => TRUE];
    $strip = static fn (array $items): array => array_map(static fn (array $item): array => array_diff_key($item, $texts), $items);
    $notices = array_filter($this->notices, static fn (Notice $notice): bool => !$notice->volatile);
    $data = [
      'options' => $options,
      'pages' => $strip($this->pages),
      'blocks' => $strip($this->blocks),
      'server' => array_diff_key($this->server, ['label' => TRUE]),
      'index' => array_diff_key($this->index, ['label' => TRUE]),
      'access' => $this->access,
      'langcode' => $this->defaultLangcode,
      'steps' => array_map(static fn (PlanStep $step): array => [$step->operation, $step->target, $step->details], $this->steps),
      'cutover' => array_map(static fn (PlanStep $step): array => [$step->operation, $step->target, $step->details], $this->cutoverSteps),
      'notices' => array_values(array_map(static fn (Notice $notice): string => $notice->severity->value . ':' . $notice->code . ':' . $notice->subject, $notices)),
    ];
    return hash('sha256', json_encode(self::normalize($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
  }

  /**
   * Returns the plan as plain values for JSON and YAML output.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function values(): array {
    return [
      'fingerprint' => $this->fingerprint(),
      'blocked' => $this->isBlocked(),
      'options' => $this->options->values(),
      'notices' => array_map(static fn (Notice $notice): array => $notice->values(), $this->notices),
      'pages' => $this->pages,
      'blocks' => $this->blocks,
      'server' => $this->server,
      'index' => $this->index,
      'access' => $this->access,
      'steps' => array_map(static fn (PlanStep $step): array => $step->values(), $this->steps),
      'cutover_steps' => array_map(static fn (PlanStep $step): array => $step->values(), $this->cutoverSteps),
      'stats' => $this->stats,
    ];
  }

  /**
   * Sorts string-keyed arrays recursively so equal data hashes equally.
   *
   * Lists keep their order: in a plan, order is meaningful.
   */
  public static function normalize(mixed $data): mixed {
    if (!is_array($data)) {
      return $data;
    }
    if (!array_is_list($data)) {
      ksort($data, SORT_STRING);
    }
    return array_map([self::class, 'normalize'], $data);
  }

}
