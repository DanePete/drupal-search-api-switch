<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use Drupal\search\Entity\SearchPage;
use Drupal\search\Plugin\SearchIndexingInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\search_api_switch\Traits\RequiresSearchTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;

/**
 * A made-up site that searches with core Search, for browser tests.
 */
abstract class SwitchFunctionalTestBase extends BrowserTestBase {

  use RequiresSearchTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    // The testing profile installs both on Drupal 11, not on Drupal 12.
    'dynamic_page_cache',
    'node',
    'page_cache',
    'search',
    'search_api',
    'search_api_switch',
    // On Drupal 12, lets Search API 1.43's database backend install.
    'search_api_switch_backend_test',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A user who may run the switch.
   */
  protected UserInterface $operator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->requireSearch();
    // Drupal 11.4 moved the content search plugin into search_node.
    static::$modules = array_values(array_unique(array_merge(static::$modules, static::searchPluginModules())));
    parent::setUp();

    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $this->drupalCreateContentType(['type' => 'page', 'name' => 'Basic page']);
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $id) {
      $role = Role::load($id);
      $this->assertNotNull($role);
      $role->grantPermission('access content')->grantPermission('search content')->save();
    }
    $page = SearchPage::load('node_search') ?? SearchPage::create(['id' => 'node_search', 'plugin' => 'node_search']);
    $page->set('label', 'Content')->set('path', 'node')->set('weight', -10)->enable()->save();
    $this->config('search.settings')->set('default_page', 'node_search')->save();

    foreach ([
      'Acme anvils for every workshop' => 'article',
      'Acme rocket skates review' => 'article',
      'Northwind tea imports' => 'article',
      'Visiting the Acme factory' => 'page',
    ] as $title => $type) {
      $this->drupalCreateNode(['type' => $type, 'title' => $title]);
    }
    $this->drupalCreateNode(['type' => 'article', 'title' => 'Unpublished Acme roadmap', 'status' => 0]);

    $plugin = $this->container->get('plugin.manager.search')->createInstance('node_search');
    $this->assertInstanceOf(SearchIndexingInterface::class, $plugin);
    $plugin->updateIndex();
    $this->container->get('search.index')->updateWordWeights([]);

    $this->drupalPlaceBlock('search_form_block', [
      'id' => 'stark_search',
      'region' => 'header',
      'weight' => -5,
      'label' => 'Search',
    ]);
    $this->operator = $this->drupalCreateUser([
      'administer search_api_switch',
      'access administration pages',
      'administer site configuration',
    ]);
  }

}
