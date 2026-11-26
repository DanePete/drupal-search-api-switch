<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_google_test\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Has the Google Programmable Search module's block plugin ID.
 */
#[Block(
  id: 'google_cse',
  admin_label: new TranslatableMarkup('Google Programmable Search (stand-in)'),
  category: new TranslatableMarkup('Forms'),
)]
class GoogleCseStandInBlock extends BlockBase {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public function defaultConfiguration(): array {
    return ['search_id' => '', 'search_type' => 'google'];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(): array {
    return ['#markup' => 'Google search form stand-in'];
  }

}
