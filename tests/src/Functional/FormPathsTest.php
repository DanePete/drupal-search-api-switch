<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the less traveled form paths: forced rollback, uninstalling Search.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class FormPathsTest extends SwitchFunctionalTestBase {

  /**
   * Applies the default plan in this process and indexes everything.
   */
  protected function applyDefaultPlan(): void {
    $options = new PlanOptions();
    $plan = $this->container->get('search_api_switch.planner')->plan($options);
    $this->container->get('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    \Drupal::service('search_api_switch.indexer')->indexAll();
    $this->rebuildAll();
  }

  /**
   * An edited view stops the rollback until the operator says otherwise.
   */
  public function testForcedRollback(): void {
    $this->applyDefaultPlan();
    $view = View::load('site_search_node_search');
    $this->assertNotNull($view);
    $view->set('label', 'Acme search')->save();

    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    $this->assertSession()->pageTextContains('Edited since the switch wrote it');

    $this->drupalGet('admin/config/search/search-api-switch/rollback');
    $this->assertSession()->pageTextContains('was edited since the switch created it. Roll back with the option to delete edited configuration');
    $this->submitForm([], 'Roll back');
    // Refused: the view and the switch are still there.
    $this->assertSession()->pageTextContains('was edited since the switch created it');
    $this->assertNotNull(View::load('site_search_node_search'));

    $this->submitForm(['force' => TRUE], 'Update the checks');
    $this->assertSession()->pageTextContains('it is deleted with those edits');
    $this->submitForm(['force' => TRUE], 'Roll back');
    $this->assertSession()->pageTextContains('The switch was rolled back.');
    $this->container->get('entity_type.manager')->getStorage('view')->resetCache();
    $this->assertNull(View::load('site_search_node_search'));
  }

  /**
   * A failure inside the apply batch is reported and can be rolled back.
   */
  public function testApplyBatchFailure(): void {
    $this->container->get('module_installer')->install(['search_api_switch_test']);
    \Drupal::state()->set('search_api_switch_test.fail', 'block');
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch');
    $this->submitForm([], 'Apply this plan');
    // The batch ends on the error, not on an AJAX failure or a 500.
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Applying the plan stopped: RuntimeException: Simulated failure while creating a block.');
    $this->assertSession()->pageTextContains('Everything created so far is recorded; roll back to remove it');
    $this->assertSession()->pageTextNotContains('The plan was applied.');
    $this->assertSame('applying', $this->ledgerValue('stage'));
    $this->assertSession()->pageTextContains('views.view.site_search_node_search');

    \Drupal::state()->delete('search_api_switch_test.fail');
    $this->drupalGet('admin/config/search/search-api-switch/rollback');
    $this->submitForm([], 'Roll back');
    $this->assertSession()->pageTextContains('The switch was rolled back.');
    $this->assertSame('', $this->ledgerValue('stage'));
    $this->assertSame([], $this->ledgerValue('created'));
    $this->drupalLogout();
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $this->assertSession()->elementExists('css', 'form#search-block-form');
    $this->assertSession()->pageTextContains('Acme anvils for every workshop');
  }

  /**
   * Cutover is offered only once the index is complete, and says why.
   */
  public function testCutoverWaitsForIndexing(): void {
    $options = new PlanOptions();
    $plan = $this->container->get('search_api_switch.planner')->plan($options);
    $this->container->get('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    $this->rebuildAll();
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->assertSession()->pageTextContains('has indexed 0 of 5 items');
    // The explanation comes before the disabled button, where keyboard and
    // screen reader users reach it.
    $this->assertSession()->pageTextContains('Resolve the errors in the checks above to cut over.');
    $button = $this->assertSession()->buttonExists('Cut over');
    $this->assertTrue($button->hasAttribute('disabled'));

    $this->drupalGet('admin/config/search/search-api-switch');
    $this->submitForm([], 'Index the remaining 5 items');
    $this->assertSession()->pageTextContains('5 of 5 items indexed');
    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->assertFalse($this->assertSession()->buttonExists('Cut over')->hasAttribute('disabled'));
  }

  /**
   * Returns a ledger value as the site sees it.
   */
  protected function ledgerValue(string $key): mixed {
    $this->container->get('config.factory')->reset('search_api_switch.ledger');
    return $this->config('search_api_switch.ledger')->get($key);
  }

  /**
   * Replacement forms placed more than once get distinct ids, as core's do.
   *
   * Views gives every copy of an exposed form the same id, while core's
   * search block forms are numbered: search-block-form, search-block-form--2.
   */
  public function testReplacementFormIdsAreUnique(): void {
    $this->drupalPlaceBlock('search_form_block', [
      'id' => 'stark_search_footer',
      'region' => 'footer',
      'label' => 'Search again',
    ]);
    $this->drupalGet('<front>');
    $core_ids = array_map(static fn ($form) => $form->getAttribute('id'), $this->getSession()->getPage()->findAll('css', 'form.search-block-form'));
    $this->assertCount(2, $core_ids);
    $this->assertCount(2, array_unique($core_ids), 'Core numbers its search block forms.');

    $this->applyDefaultPlan();
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->submitForm([], 'Cut over');
    $this->assertSession()->pageTextContains('The site now searches with Search API.');
    $this->drupalLogout();

    $this->drupalGet('<front>');
    $forms = $this->getSession()->getPage()->findAll('css', 'form[action$="/search/node"]');
    $ids = array_map(static fn ($form) => (string) $form->getAttribute('id'), $forms);
    $this->assertCount(2, $ids);
    $this->assertCount(2, array_unique($ids), 'Each replacement form has its own id: ' . implode(', ', $ids));
    $this->assertNotContains('', $ids);
  }

  /**
   * Search is uninstalled on a confirmation page of its own, after cutover.
   */
  public function testCutoverThenUninstall(): void {
    $this->applyDefaultPlan();
    $this->drupalLogin($this->operator);
    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    // Cutting over and uninstalling are separate steps in the UI.
    $this->assertSession()->fieldNotExists('uninstall');
    $this->assertSession()->pageTextContains('What uninstalling Search would do later');
    $this->submitForm([], 'Cut over');
    $this->assertSession()->pageTextContains('The site now searches with Search API.');

    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->assertSession()->linkExists('uninstall core Search');
    $this->clickLink('uninstall core Search');
    $this->assertSession()->addressEquals('admin/config/search/search-api-switch/uninstall-search');
    $this->assertSession()->pageTextContains('Uninstall core Search and finish the switch?');
    $this->assertSession()->pageTextContains('cannot be undone');
    $this->assertSession()->pageTextContains('The Users search page (user_search) is still in use and has no replacement');
    $this->submitForm([], 'Uninstall core Search');
    $this->assertSession()->pageTextContains('The Search module has been uninstalled. The switch is complete.');
    $this->assertSession()->pageTextContains('Finished: core Search is uninstalled');
    $this->container->get('config.factory')->reset('core.extension');
    $this->assertArrayNotHasKey('search', (array) $this->config('core.extension')->get('module'));

    $this->drupalGet('admin/config/search/search-api-switch/rollback');
    $this->assertSession()->pageTextContains('cannot be rolled back');
    $this->assertSession()->buttonNotExists('Roll back');

    $this->drupalLogout();
    $this->drupalGet('search/node', ['query' => ['keys' => 'northwind']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Northwind tea imports');

    // Search API Switch and its theme module can both go now; the search
    // keeps working, as plain views.
    \Drupal::service('module_installer')->uninstall(['search_api_switch', 'search_api_switch_theme']);
    $this->rebuildAll();
    // As at the end of the request that uninstalls them on a real site.
    \Drupal::service('router.builder')->rebuild();
    $this->drupalGet('search/node', ['query' => ['keys' => 'northwind']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Northwind tea imports');
    $this->assertSession()->elementExists('css', '#block-stark-search-search-api form input[name="keys"]');
  }

}
