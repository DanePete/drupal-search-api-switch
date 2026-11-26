<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Traits;

/**
 * Fails, rather than skips, a test that runs without the Search module.
 *
 * Search is core on Drupal 11 and a contributed project (drupal/search,
 * in this module's require-dev) on Drupal 12. A run without it is a broken
 * environment, and a skipped suite must never read as a green one.
 */
trait RequiresSearchTrait {

  /**
   * Fails the test unless the Search module's code is available.
   */
  protected function requireSearch(): void {
    if (!class_exists('Drupal\search\Entity\SearchPage')) {
      $this->fail(sprintf('The Search module is missing on Drupal %s: it is core on Drupal 11 and the contributed project drupal/search on Drupal 12, which composer installs from require-dev.', \Drupal::VERSION));
    }
  }

  /**
   * Returns the modules that provide the content and user search plugins.
   *
   * @return list<string>
   *   "search_node" where content search lives in its own module (core 11.4
   *   and later, and contributed Search), and "search_user" where user
   *   search does (contributed Search). On 11.3 the Node and User modules
   *   provide both, and none is returned.
   */
  protected static function searchPluginModules(): array {
    $modules = [];
    if (class_exists('Drupal\search_node\Plugin\Search\SearchNode')) {
      $modules[] = 'search_node';
    }
    if (class_exists('Drupal\search_user\Plugin\Search\SearchUser')) {
      $modules[] = 'search_user';
    }
    return $modules;
  }

}
