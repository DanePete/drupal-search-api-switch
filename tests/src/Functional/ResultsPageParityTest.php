<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the switched results page renders as core's results page did.
 *
 * The test theme overrides core's "search-result" and
 * "item-list--search-results" templates and the "search_form" form, as
 * Olivero does, with marker classes. The tests never use Olivero or Claro,
 * which Drupal 12 does not ship.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class ResultsPageParityTest extends SwitchFunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'search_api_switch_test_theme';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test theme has no page title of its own.
    $this->drupalPlaceBlock('page_title_block', ['region' => 'content', 'weight' => -10]);
  }

  /**
   * Switches the site and cuts over, then visits as an anonymous visitor.
   */
  protected function switchAndCutOver(): void {
    $options = new PlanOptions();
    $plan = $this->container->get('search_api_switch.planner')->plan($options);
    $this->container->get('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    \Drupal::service('search_api_switch.indexer')->indexAll();
    $this->rebuildAll();
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->submitForm([], 'Cut over');
    $this->assertSession()->pageTextContains('The site now searches with Search API.');
    $this->drupalLogout();
  }

  /**
   * Asserts the results page for "anvils" is core's, as the theme styles it.
   *
   * @param string $stage
   *   Says when, for the failure message.
   */
  protected function assertCoreResultsPage(string $stage): void {
    $assert = $this->assertSession();
    $this->drupalGet('search/node', ['query' => ['keys' => 'anvils']]);
    $assert->statusCodeEquals(200);

    // The page is titled as core titles it, in the heading and the tab.
    $assert->elementTextEquals('css', 'h1', 'Search for anvils');
    $assert->elementTextContains('css', 'title', 'Search for anvils');

    // Results go through the item list and search result theme hooks.
    $assert->elementsCount('css', 'ol.acme-search-results > li.acme-search-results__item', 1);
    $assert->elementExists('css', 'li.acme-search-results__item > article.acme-search-result');
    $assert->elementTextContains('css', '.acme-search-result__title a', 'Acme anvils for every workshop');
    $assert->elementExists('css', '.acme-search-result__title a[href$="/node/1"]');
    // The meta line is made from the author and the date, as core's is.
    $assert->elementTextContains('css', '.acme-search-result__by', 'By ');
    $assert->elementTextContains('css', '.acme-search-result__by', 'Anonymous');
    $date = $this->getSession()->getPage()->find('css', '.acme-search-result__date');
    $this->assertNotNull($date, "$stage: the date is in the meta line.");
    $this->assertMatchesRegularExpression('#\d{4}#', $date->getText());
    $assert->elementExists('css', '.acme-search-result__snippet');
    $snippet = $this->getSession()->getPage()->find('css', '.acme-search-result__snippet');
    $this->assertNotNull($snippet);
    $this->assertStringContainsStringIgnoringCase('anvils', $snippet->getText());

    // None of the view's own list is left.
    $assert->elementNotExists('css', 'li.search-result');
    $assert->elementNotExists('css', '.search-result__title');
    $assert->elementNotExists('css', '.search-result__info');

    // The form above the results is core's search page form.
    $assert->elementExists('css', 'form.acme-search-page-form.search-form.container-inline');
    $assert->elementExists('css', 'form.search-form input[type="search"][name="keys"][value="anvils"]');
    $assert->elementExists('css', 'form.search-form[action$="/search/node"]');

    // Results follow the form, and the "Search results" heading is between.
    $html = $this->getSession()->getPage()->getContent();
    $form = strpos($html, 'acme-search-page-form');
    $heading = strpos($html, '<h2>Search results</h2>');
    $list = strpos($html, 'acme-search-results"');
    $this->assertNotFalse($heading, "$stage: the heading is there.");
    $this->assertTrue($form < $heading && $heading < $list, "$stage: form, heading, results.");

    // The title says what was searched for, also when nothing is found.
    $this->drupalGet('search/node', ['query' => ['keys' => 'zeppelin']]);
    $assert->elementTextEquals('css', 'h1', 'Search for zeppelin');
    $assert->pageTextContains('Your search yielded no results.');
    $assert->elementNotExists('css', 'article.acme-search-result');

    // Without keywords it is the view's own title and the form alone.
    $this->drupalGet('search/node');
    $assert->elementTextEquals('css', 'h1', 'Search');
    $assert->elementExists('css', 'form.acme-search-page-form');
    $assert->elementNotExists('css', 'article.acme-search-result');

    // What a visitor types is text, never a template.
    $this->drupalGet('search/node', ['query' => ['keys' => '{{ 7*7 }} <b>x</b>']]);
    $assert->elementTextEquals('css', 'h1', 'Search for {{ 7*7 }} <b>x</b>');
    $assert->elementNotExists('css', 'h1 b');
  }

  /**
   * The results page is core's before and after core Search is uninstalled.
   */
  public function testResultsPageThroughCoreThemeHooks(): void {
    $this->switchAndCutOver();
    $this->assertCoreResultsPage('Search installed');
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search'));
    $this->assertArrayHasKey('search_result', \Drupal::service('theme.registry')->get());

    // Uninstall Search, on its confirmation page, as a site builder would.
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/uninstall-search');
    $this->submitForm([], 'Uninstall core Search');
    $this->assertSession()->pageTextContains('The Search module has been uninstalled. The switch is complete.');
    $this->drupalLogout();
    $this->container->get('config.factory')->reset('core.extension');
    $this->assertArrayNotHasKey('search', (array) $this->config('core.extension')->get('module'));

    $this->assertCoreResultsPage('Search uninstalled');

    // A theme that overrides nothing gets the stand-in template's markup.
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->drupalGet('search/node', ['query' => ['keys' => 'anvils']]);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->elementTextContains('css', 'title', 'Search for anvils');
    $assert->elementExists('css', 'ol > li > h3 > a[href$="/node/1"]');
    $assert->elementTextContains('css', 'ol > li', 'Acme anvils for every workshop');
    $assert->elementExists('css', 'ol > li > p');
    $assert->elementExists('css', 'form.search-form.container-inline');
    $assert->elementNotExists('css', 'li.search-result');
  }

  /**
   * The views stay ordinary views: unmarked, they print their own list.
   */
  public function testUnmarkedViewKeepsItsOwnMarkup(): void {
    $this->switchAndCutOver();
    $view = View::load('site_search_node_search');
    $this->assertNotNull($view);
    $this->assertTrue($view->getThirdPartySetting('search_api_switch_theme', 'core_search'));
    $view->unsetThirdPartySetting('search_api_switch_theme', 'core_search')->save();

    $assert = $this->assertSession();
    $this->drupalGet('search/node', ['query' => ['keys' => 'anvils']]);
    $assert->statusCodeEquals(200);
    $assert->elementTextEquals('css', 'h1', 'Search');
    $assert->elementExists('css', 'li.search-result');
    $assert->elementNotExists('css', 'article.acme-search-result');
    $assert->elementNotExists('css', 'form.search-form');
  }

}
