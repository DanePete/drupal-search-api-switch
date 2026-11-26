<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One thing applying (or cutting over) a plan will do.
 */
final class PlanStep {

  public const INSTALL_MODULE = 'install_module';
  public const CREATE_SERVER = 'create_server';
  public const REUSE_SERVER = 'reuse_server';
  public const CREATE_INDEX = 'create_index';
  public const CREATE_VIEW = 'create_view';
  public const PLACE_BLOCK = 'place_block';
  public const INDEX_ITEMS = 'index_items';
  public const ENABLE_VIEW_PAGE = 'enable_view_page';
  public const ENABLE_BLOCK = 'enable_block';
  public const DISABLE_BLOCK = 'disable_block';
  public const DISABLE_PAGE = 'disable_page';

  /**
   * Constructs a step.
   *
   * @param string $operation
   *   One of the class constants.
   * @param string $target
   *   The module, entity ID or config name the step acts on.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $summary
   *   A one-line description for people.
   * @param array<string, scalar|list<scalar>> $details
   *   Extra facts worth reviewing, such as the region a block goes into.
   */
  public function __construct(
    public readonly string $operation,
    public readonly string $target,
    public readonly TranslatableMarkup|string $summary,
    public readonly array $details = [],
  ) {}

  /**
   * Returns the step as plain values.
   *
   * @return array{operation: string, target: string, summary: string, details: array<string, scalar|list<scalar>>}
   *   The values.
   */
  public function values(): array {
    return [
      'operation' => $this->operation,
      'target' => $this->target,
      'summary' => (string) $this->summary,
      'details' => $this->details,
    ];
  }

}
