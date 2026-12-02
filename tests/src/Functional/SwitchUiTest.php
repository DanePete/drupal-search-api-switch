<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use Drupal\block\Entity\Block;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_switch\Switch\SwitchLedger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the whole switch through the admin UI, and what visitors see.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchUiTest extends SwitchFunctionalTestBase {

  /**
   * Plan, apply, verify, cut over and roll back through the forms.
   */
  public function testSwitchThroughTheUi(): void {
    $assert = $this->assertSession();

    // Before anything, visitors get core Search.
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Acme anvils for every workshop');
    $assert->elementNotExists('css', 'form#views-exposed-form-site-search-node-search-page');
    $assert->elementExists('css', 'form#search-block-form');

    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    $assert->pageTextContains('Core search pages: 2');
    $assert->pageTextContains('Core search form blocks: 1');
    $assert->pageTextContains('Published content items: 4');
    // Core's user search is listed and explained, not switched.
    $assert->pageTextContains('User search is not switched');
    $assert->elementTextContains('css', 'table caption', 'Findings');
    $assert->pageTextContains('Switched to view site_search_node_search');
    $assert->pageTextContains('Replaced by stark_search_search_api');
    $assert->pageTextContains('Install the Search API Database Search module (search_api_db) for the database backend.');
    $assert->buttonExists('Apply this plan');

    // Changing an option without updating the plan is caught: the plan on
    // screen is not the plan that would run.
    $this->submitForm(['options[language]' => 'current'], 'Apply this plan');
    $assert->pageTextContains('The plan changed since it was shown');
    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledgerStage());

    $this->submitForm(['options[language]' => 'all'], 'Update the plan');
    $this->submitForm([], 'Apply this plan');
    $assert->pageTextContains('The plan was applied.');
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledgerStage());
    $assert->pageTextContains('Applied: core Search still serves visitors');
    // Five tracked items: the unpublished node counts as processed, though
    // the entity status processor keeps it off the server.
    $assert->pageTextContains('5 of 5 items indexed');

    // Applying changes nothing visitors see.
    $this->drupalLogout();
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $assert->elementNotExists('css', 'form#views-exposed-form-site-search-node-search-page');
    $assert->elementExists('css', 'form#search-block-form');

    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/verify');
    $this->submitForm(['queries' => "acme\nnorthwind\nzeppelin", 'account' => 'current'], 'Compare');
    $assert->pageTextContains('Compared 3 queries.');
    $assert->pageTextContains('Neither found anything');
    $assert->elementTextContains('css', 'table', 'acme');
    // A re-run starts from what was last compared, not the suggestions.
    $this->drupalGet('admin/config/search/search-api-switch/verify');
    $assert->fieldValueEquals('queries', "acme\nnorthwind\nzeppelin");
    $assert->fieldValueEquals('account', 'current');

    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $assert->pageTextContains('has indexed all 5 items');
    $this->submitForm([], 'Cut over');
    $assert->pageTextContains('The site now searches with Search API.');
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledgerStage());

    // Visitors now get the view, on the same path with the same parameter.
    $this->drupalLogout();
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $assert->statusCodeEquals(200);
    $assert->elementExists('css', 'form#views-exposed-form-site-search-node-search-page');
    $assert->pageTextContains('Acme anvils for every workshop');
    $assert->pageTextContains('Visiting the Acme factory');
    $assert->pageTextNotContains('Northwind tea imports');
    $assert->pageTextNotContains('Unpublished Acme roadmap');
    // The results are core's: Stark prints them as core's item list and
    // search result templates do, not as the view's own list.
    $assert->elementsCount('css', 'ol > li > h3 > a', 3);
    $assert->elementNotExists('css', 'li.search-result');
    // The excerpt highlights the keyword, as core's snippet did.
    $assert->elementExists('css', 'ol > li > p strong');
    // Results vary by the keys ("url" covers "url.query_args" after cache
    // context optimization), also for the anonymous page cache.
    $contexts = explode(' ', (string) $this->getSession()->getResponseHeader('X-Drupal-Cache-Contexts'));
    $this->assertNotEmpty(array_intersect(['url', 'url.query_args', 'url.query_args:keys'], $contexts), implode(' ', $contexts));
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->drupalGet('search/node', ['query' => ['keys' => 'tea']]);
    $assert->pageTextContains('Northwind tea imports');
    $assert->pageTextNotContains('Acme anvils for every workshop');

    // The header form is the view's exposed form, where the core form was.
    $assert->elementNotExists('css', 'form#search-block-form');
    $form = $assert->elementExists('css', '#block-stark-search-search-api form');
    $this->assertStringEndsWith('/search/node', (string) $form->getAttribute('action'));
    $this->submitForm(['keys' => 'northwind'], 'Search', 'views-exposed-form-site-search-node-search-search-form');
    $this->assertStringContainsString('/search/node?keys=northwind', $this->getUrl());
    $assert->pageTextContains('Northwind tea imports');

    // /search answers too, where core redirected.
    $this->drupalGet('search', ['query' => ['keys' => 'skates']]);
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Acme rocket skates review');

    // Roll back: core Search serves visitors again, exactly as before.
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/rollback');
    $assert->pageTextContains('views.view.site_search_node_search will be deleted.');
    $this->submitForm([], 'Roll back');
    $assert->pageTextContains('The switch was rolled back.');
    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledgerStage());

    $this->drupalLogout();
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $assert->statusCodeEquals(200);
    $assert->elementNotExists('css', 'form#views-exposed-form-site-search-node-search-page');
    $assert->elementExists('css', 'form#search-block-form');
    $assert->pageTextContains('Acme anvils for every workshop');
  }

  /**
   * A site change between reviewing and applying is caught.
   */
  public function testSiteChangeAfterReviewIsCaught(): void {
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    // Someone else moves the search block while the plan is on screen.
    $block = Block::load('stark_search');
    $this->assertNotNull($block);
    $block->setWeight(12)->save();
    $this->submitForm([], 'Apply this plan');
    $this->assertSession()->pageTextContains('The plan changed since it was shown');
    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledgerStage());
    // The page now shows the plan for the site as it is.
    $this->submitForm([], 'Apply this plan');
    $this->assertSession()->pageTextContains('The plan was applied.');
  }

  /**
   * A blocked plan cannot be applied from the UI.
   */
  public function testBlockedPlanCannotBeApplied(): void {
    // A route of another module already answers on /search/node.
    $this->container->get('module_installer')->install(['search_api_switch_conflict_test']);
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    $this->assertSession()->pageTextContains('is already used by');
    $this->assertSession()->buttonExists('Apply this plan');
    $button = $this->assertSession()->buttonExists('Apply this plan');
    $this->assertTrue($button->hasAttribute('disabled'));
    $this->assertSession()->pageTextContains('Resolve the errors in the findings above to apply the plan.');
  }

  /**
   * Saving the index's Processors tab unchanged keeps the index as it is.
   *
   * The switch stores processor settings as the form saves them, including
   * the weights of processors Search API adds by itself; otherwise the first
   * save of the tab queues every item for reindexing.
   */
  public function testProcessorsTabSavedUnchangedKeepsTheIndex(): void {
    // A processor Search API adds by itself and that runs while indexing,
    // as Search API Solr's date ranges are.
    $this->container->get('module_installer')->install(['search_api_switch_locked_test']);
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    $this->submitForm([], 'Apply this plan');
    $this->assertSession()->pageTextContains('5 of 5 items indexed');
    $before = $this->processorSettings();

    $this->drupalLogin($this->drupalCreateUser(['administer search_api', 'access administration pages']));
    $this->drupalGet('admin/config/search/search-api/index/site_search_content/processors');
    $this->submitForm([], 'Save');
    $after = $this->processorSettings();
    $both = json_encode(['before' => $before, 'after' => $after]);
    $this->assertSame($before, $after, 'The form saved the settings the switch stored: ' . $both);
    $this->assertSession()->pageTextContains('No values were changed.');
    $index = Index::load('site_search_content');
    $this->assertNotNull($index);
    $this->assertSame(0, $index->getTrackerInstance()->getRemainingItemsCount(), 'Nothing was queued for reindexing.');
  }

  /**
   * Reads the stored processor settings of the switched index afresh.
   *
   * @return array<string, mixed>
   *   The settings, keys sorted at every level so only values count.
   */
  protected function processorSettings(): array {
    $this->container->get('config.factory')->reset('search_api.index.site_search_content');
    $settings = (array) $this->config('search_api.index.site_search_content')->get('processor_settings');
    $sort = static function (array &$value) use (&$sort): void {
      if (!array_is_list($value)) {
        ksort($value);
      }
      foreach ($value as &$child) {
        if (is_array($child)) {
          $sort($child);
        }
      }
    };
    $sort($settings);
    return $settings;
  }

  /**
   * Returns the ledger stage as the site sees it.
   */
  protected function ledgerStage(): string {
    $this->container->get('config.factory')->reset('search_api_switch.ledger');
    return (string) $this->config('search_api_switch.ledger')->get('stage');
  }

}
