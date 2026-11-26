<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_conflict_test\Controller;

/**
 * A page that happens to live where core's content search lives.
 */
class ConflictController {

  /**
   * Returns the page.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(): array {
    return ['#markup' => 'Acme product finder'];
  }

}
