<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

/**
 * Fails fast when the test environment cannot exercise the module.
 *
 * The kernel, functional and browser suites need the Search module: core on
 * Drupal 11, the contributed drupal/search project (in require-dev) on
 * Drupal 12. Without it their base classes fail too, but this says why in
 * the first, fastest suite.
 */
#[CoversNothing]
#[Group('search_api_switch')]
class EnvironmentTest extends UnitTestCase {

  /**
   * The Search module and its content search plugin are available.
   */
  public function testSearchModuleIsAvailable(): void {
    $this->assertTrue(class_exists('Drupal\search\Entity\SearchPage'), sprintf('The Search module is missing on Drupal %s. On Drupal 12 install the contributed project: composer require --dev drupal/search.', \Drupal::VERSION));
    // Drupal 11.4 and contributed Search have it in search_node; 11.3 in
    // the Node module.
    $this->assertTrue(class_exists('Drupal\search_node\Plugin\Search\SearchNode') || class_exists('Drupal\node\Plugin\Search\NodeSearch'), 'The content search plugin is missing.');
    if (version_compare(\Drupal::VERSION, '12.0.0-dev', '>=')) {
      $this->assertTrue(class_exists('Drupal\search_node\Plugin\Search\SearchNode'), 'On Drupal 12 content search comes from the contributed search_node module.');
    }
  }

  /**
   * Search API and its database backend are available.
   */
  public function testSearchApiIsAvailable(): void {
    $this->assertTrue(class_exists('Drupal\search_api\Entity\Index'), 'Search API is missing.');
    $this->assertTrue(class_exists('Drupal\search_api_db\Plugin\search_api\backend\Database'), 'Search API Database Search is missing.');
  }

}
