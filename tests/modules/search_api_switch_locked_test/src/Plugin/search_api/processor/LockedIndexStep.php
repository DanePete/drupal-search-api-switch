<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_locked_test\Plugin\search_api\processor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Processor\ProcessorPluginBase;

/**
 * Runs while indexing and is always on, like Search API Solr's date ranges.
 *
 * Search API adds a locked processor to an index by itself, so an index
 * created from a definition does not list it, and the Processors tab gives
 * it a weight the first time it is saved.
 */
#[SearchApiProcessor(
  id: 'search_api_switch_locked_test',
  label: new TranslatableMarkup('Locked test step'),
  description: new TranslatableMarkup('Does nothing, at the preprocess index stage.'),
  stages: [
    'preprocess_index' => 0,
  ],
  locked: TRUE,
  hidden: TRUE,
)]
class LockedIndexStep extends ProcessorPluginBase {

}
