<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_google_test\Plugin\Search;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search\Attribute\Search;
use Drupal\search\Plugin\SearchPluginBase;

/**
 * Has the Google JSON API module's plugin ID, and never calls Google.
 */
#[Search(
  id: 'google_json_api_search',
  title: new TranslatableMarkup('Google JSON API (stand-in)'),
)]
class GoogleJsonApiStandInSearch extends SearchPluginBase {

  /**
   * {@inheritdoc}
   *
   * @return list<array<string, mixed>>
   *   No results: a real page would call Google here.
   */
  public function execute(): array {
    throw new \LogicException('The switch must never execute a Google-backed search page.');
  }

}
