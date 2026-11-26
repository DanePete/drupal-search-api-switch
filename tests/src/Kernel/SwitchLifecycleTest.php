<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Utility\IndexingBatchHelper;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\PlanStep;
use Drupal\search_api_switch\Switch\DefinitionBuilder;
use Drupal\search_api_switch\Switch\SwitchApplier;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests apply, cutover, rollback and uninstall end to end.
 */
#[CoversClass(SwitchApplier::class)]
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchLifecycleTest extends SwitchKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createContent();
    $this->placeSearchBlock('stark_search');
    $this->updateCoreIndex();
  }

  /**
   * Applying creates everything disabled and leaves core answering.
   */
  public function testApplyCreatesEverythingDisabled(): void {
    $plan = $this->plan();
    $operations = array_map(static fn (PlanStep $step): string => $step->operation, $plan->steps);
    $this->assertSame([
      PlanStep::INSTALL_MODULE,
      PlanStep::INSTALL_MODULE,
      PlanStep::CREATE_SERVER,
      PlanStep::CREATE_INDEX,
      PlanStep::CREATE_VIEW,
      PlanStep::PLACE_BLOCK,
      PlanStep::INDEX_ITEMS,
    ], $operations);

    $this->assertSame(['search_api_db', 'search_api_switch_theme'], array_values(array_map(static fn (PlanStep $step): string => $step->target, array_filter($plan->steps, static fn (PlanStep $step): bool => $step->operation === PlanStep::INSTALL_MODULE))));

    $this->applyPlan();
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_db'));
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'));

    $server = Server::load('site_search');
    $this->assertNotNull($server);
    $this->assertSame('search_api_db', $server->getBackendId());
    // Core never indexes words shorter than its minimum, so neither do we.
    $this->assertSame(3, $server->getBackendConfig()['min_chars']);

    $index = $this->loadIndex('site_search_content');
    $this->assertSame('site_search', $index->getServerId());
    $this->assertEqualsCanonicalizing(['entity:node'], $index->getDatasourceIds());
    foreach (['title', 'rendered_item', 'type', 'status', 'uid', 'created', 'changed'] as $field) {
      $this->assertNotNull($index->getField($field), "Field $field exists.");
    }
    // Five published nodes reach the server; the unpublished one is skipped.
    $this->assertSame(0, $index->getTrackerInstance()->getRemainingItemsCount());
    $query = $index->query();
    $query->setOption('search_api_bypass_access', TRUE);
    $this->assertSame(5, (int) $query->execute()->getResultCount());

    $view = $this->loadView('site_search_node_search');
    $displays = $view->get('display');
    $this->assertSame('search/node', $displays[DefinitionBuilder::PAGE_DISPLAY]['display_options']['path']);
    $this->assertFalse($displays[DefinitionBuilder::PAGE_DISPLAY]['display_options']['enabled']);
    $this->assertSame('search', $displays[DefinitionBuilder::ROOT_DISPLAY]['display_options']['path']);
    $this->assertSame('keys', $displays['default']['display_options']['filters']['search_api_fulltext']['expose']['identifier']);
    // Core's labels: "Enter your keywords" above the results, "Search" on
    // the block form, which the theme module hides visually as core does.
    $this->assertSame('Enter your keywords', $displays['default']['display_options']['filters']['search_api_fulltext']['expose']['label']);
    $this->assertSame('Search', $displays[DefinitionBuilder::FORM_DISPLAY]['display_options']['filters']['search_api_fulltext']['expose']['label']);
    $this->assertSame('keys', $displays[DefinitionBuilder::FORM_DISPLAY]['display_options']['filters']['search_api_fulltext']['expose']['identifier']);
    $this->assertTrue($view->getThirdPartySetting('search_api_switch_theme', 'core_search'));
    // Plain text in config: no escaping, no placeholder markup.
    $this->assertSame('Search: Content', $view->label());
    $this->assertSame('Created by Search API Switch to replace the core "Content" search page.', $view->get('description'));

    $new = $this->loadBlock('stark_search_search_api');
    $this->assertFalse($new->status());
    $this->assertSame('header', $new->getRegion());
    $this->assertSame(-5, $new->getWeight());
    $this->assertSame('views_exposed_filter_block:site_search_node_search-search_form', $new->getPluginId());
    $this->assertSame($this->loadBlock('stark_search')->getVisibility(), $new->getVisibility());
    $this->assertTrue($this->loadBlock('stark_search')->status());
    $this->assertTrue($this->loadPage('node_search')->status());

    $created = array_keys($this->ledger()->created());
    sort($created);
    $this->assertSame([
      'block.block.stark_search_search_api',
      'search_api.index.site_search_content',
      'search_api.server.site_search',
      'views.view.site_search_node_search',
    ], $created);
    $this->assertSame(['search_api_db', 'search_api_switch_theme'], $this->ledger()->installedModules());

    // Nothing the switch made may depend on Search, or uninstalling Search
    // at the end would delete it.
    foreach ([$server, $index, $view, $new] as $entity) {
      $this->assertEmpty(array_intersect($entity->getDependencies()['module'] ?? [], SwitchApplier::SEARCH_MODULES), $entity->getConfigDependencyName());
    }
  }

  /**
   * The new view finds what core finds, and access is respected.
   */
  public function testViewFindsPublishedContent(): void {
    $this->applyPlan();
    $expected = [];
    foreach (['Acme anvils for every workshop', 'Acme rocket skates review', 'Visiting the Acme factory'] as $title) {
      $expected[] = $this->nodes[$title]->id() . ':en';
    }
    \Drupal::service('account_switcher')->switchTo(new AnonymousUserSession());
    $this->assertEqualsCanonicalizing($expected, $this->viewResults('site_search_node_search', 'acme'));
    $this->assertSame([], $this->viewResults('site_search_node_search', 'roadmap'));
    $this->assertSame([$this->nodes['Northwind tea imports']->id() . ':en'], $this->viewResults('site_search_node_search', 'tea'));
    \Drupal::service('account_switcher')->switchBack();
  }

  /**
   * The UI's apply batch ends by queueing Search API's indexing batch.
   */
  public function testApplyQueuesIndexing(): void {
    $plan = $this->plan();
    $operations = \Drupal::service('search_api_switch.applier')->operations($plan, TRUE);
    $names = array_column($operations, 0);
    // Queued while the plan is still being applied, then the plan finishes.
    $this->assertSame(['queue_indexing', 'finish'], array_slice($names, -2));
    $this->assertCount(1, array_unique(array_column($operations, 2)), 'Every operation belongs to the same run.');
    foreach ($operations as [$operation, $arguments, $run]) {
      \Drupal::service('search_api_switch.applier')->execute($operation, $arguments, $run);
    }
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());
    $batch = batch_get();
    $this->assertNotEmpty($batch['sets'] ?? []);
    $callback = $batch['sets'][0]['operations'][0][0];
    $this->assertIsArray($callback);
    $this->assertInstanceOf(IndexingBatchHelper::class, $callback[0]);
    // Nothing was indexed yet: that is the batch's job. All six items are
    // tracked; the unpublished one is skipped when indexing.
    $tracker = $this->loadIndex('site_search_content')->getTrackerInstance();
    $this->assertSame(6, $tracker->getTotalItemsCount());
    $this->assertSame(6, $tracker->getRemainingItemsCount());
  }

  /**
   * A plan is refused when the site changed after it was reviewed.
   */
  public function testStalePlanIsRefused(): void {
    $plan = $this->plan();
    $this->placeSearchBlock('stark_search_footer', NULL, 'stark', 'footer', 3);
    $this->expectException(SwitchException::class);
    $this->expectExceptionMessage('changed since the plan was reviewed');
    \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
  }

  /**
   * Cutover moves visitors over; rollback restores core exactly.
   */
  public function testCutoverAndRollback(): void {
    $this->applyPlan();
    $cutover = \Drupal::service('search_api_switch.cutover');
    $codes = array_map(static fn ($notice): string => $notice->code, $cutover->checks(FALSE));
    $this->assertContains('not_verified', $codes);
    $this->assertContains('index_complete', $codes);

    $cutover->execute(FALSE);
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());
    $this->assertFalse($this->loadPage('node_search')->status());
    $this->assertFalse($this->loadBlock('stark_search')->status());
    $this->assertTrue($this->loadBlock('stark_search_search_api')->status());
    $displays = $this->loadView('site_search_node_search')->get('display');
    $this->assertTrue($displays[DefinitionBuilder::PAGE_DISPLAY]['display_options']['enabled']);

    // The core path now belongs to the view.
    $routes = \Drupal::service('router.route_provider')->getRoutesByPattern('/search/node');
    $owners = [];
    foreach ($routes as $route) {
      if ($route->getPath() === '/search/node') {
        $owners[] = $route->getDefault('view_id');
      }
    }
    $this->assertSame(['site_search_node_search'], $owners);

    $rollback = \Drupal::service('search_api_switch.rollback');
    $this->assertSame([], array_filter($rollback->checks(FALSE), static fn ($notice): bool => $notice->severity->value === 'error'));
    $this->assertSame([], $rollback->execute(FALSE));

    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledger()->stage());
    $this->assertTrue($this->loadPage('node_search')->status());
    $this->assertTrue($this->loadBlock('stark_search')->status());
    $this->assertNull(Block::load('stark_search_search_api'));
    $this->assertNull(View::load('site_search_node_search'));
    $this->assertNull(Index::load('site_search_content'));
    $this->assertNull(Server::load('site_search'));
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_db'));
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'));
    $this->assertSame([], $this->ledger()->created());
  }

  /**
   * Rollback never deletes what a site builder built on the switch.
   */
  public function testRollbackRefusesForeignDependents(): void {
    $this->applyPlan();
    // A site builder adds a second view on the switch index.
    $values = $this->loadView('site_search_node_search')->toArray();
    unset($values['uuid']);
    $values['id'] = 'acme_extra_search';
    $values['label'] = 'Acme extra search';
    View::create($values)->save();

    $rollback = \Drupal::service('search_api_switch.rollback');
    $errors = array_filter($rollback->checks(TRUE), static fn ($notice): bool => $notice->severity->value === 'error');
    $this->assertSame(['dependent'], array_values(array_unique(array_map(static fn ($notice): string => $notice->code, $errors))));
    try {
      $rollback->execute(TRUE);
      $this->fail('Rollback deleted a site builder view.');
    }
    catch (SwitchException) {
      // Expected.
    }
    $this->assertNotNull(View::load('acme_extra_search'));
    $this->assertNotNull(Index::load('site_search_content'));

    $this->loadView('acme_extra_search')->delete();
    $rollback->execute(FALSE);
    $this->assertNull(Index::load('site_search_content'));
  }

  /**
   * Edited configuration is kept unless the rollback is forced.
   */
  public function testRollbackKeepsEditsUnlessForced(): void {
    $this->applyPlan();
    $view = $this->loadView('site_search_node_search');
    $view->set('label', 'Acme search')->save();
    $this->assertSame(SwitchLedger::CHANGED, $this->ledger()->ownership('views.view.site_search_node_search'));

    $rollback = \Drupal::service('search_api_switch.rollback');
    $codes = array_map(static fn ($notice): string => $notice->code, $rollback->checks(FALSE));
    $this->assertContains('changed', $codes);
    $codes = array_map(static fn ($notice): string => $notice->code, $rollback->checks(TRUE));
    $this->assertContains('changed_deleted', $codes);
    $rollback->execute(TRUE);
    $this->assertNull(View::load('site_search_node_search'));
  }

  /**
   * Uninstalling Search at cutover keeps everything the switch built.
   */
  public function testCutoverUninstallsSearch(): void {
    $this->applyPlan();
    $cutover = \Drupal::service('search_api_switch.cutover');
    // Search cannot be uninstalled behind the switch's back before cutover.
    $reasons = \Drupal::service('module_installer')->validateUninstall(['search']);
    $this->assertNotEmpty($reasons['search'] ?? []);

    $cutover->execute(TRUE);
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search'));
    $this->assertSame(SwitchLedger::STAGE_FINALIZED, $this->ledger()->stage());
    $this->assertNotNull(Server::load('site_search'));
    $this->assertNotNull(Index::load('site_search_content'));
    $this->assertNotNull(View::load('site_search_node_search'));
    $this->assertTrue($this->loadBlock('stark_search_search_api')->status());
    // The core block went with the Search module.
    $this->assertNull(Block::load('stark_search'));

    $codes = array_map(static fn ($notice): string => $notice->code, \Drupal::service('search_api_switch.rollback')->checks(TRUE));
    $this->assertSame(['finalized'], $codes);

    // The switch module itself can now go, and what it built stays. Its own
    // storage goes with it: the ledger and the verification report.
    \Drupal::keyValue('search_api_switch')->set('verification', ['ran' => 1]);
    \Drupal::service('module_installer')->uninstall(['search_api_switch']);
    $this->assertSame([], \Drupal::keyValue('search_api_switch')->getAll());
    $this->assertTrue(\Drupal::config('search_api_switch.ledger')->isNew());
    $this->assertNotNull(Index::load('site_search_content'));
    $view = $this->loadView('site_search_node_search');
    // The theme module does not need this one, and stays to keep rendering
    // the views as core Search was rendered.
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'));
    $this->assertTrue($view->getThirdPartySetting('search_api_switch_theme', 'core_search'));
    // Uninstalling it leaves the views, as ordinary views.
    \Drupal::service('module_installer')->uninstall(['search_api_switch_theme']);
    $view = $this->loadView('site_search_node_search');
    $this->assertNull($view->getThirdPartySetting('search_api_switch_theme', 'core_search'));
    // Still enabled: left to core, Views disables a view it has to change
    // when a module it depends on goes.
    $this->assertTrue($view->status());
    $this->assertTrue($view->get('display')[DefinitionBuilder::PAGE_DISPLAY]['display_options']['enabled']);
    $this->assertNotNull(Block::load('stark_search_search_api'));
    // The view still answers on the core path.
    \Drupal::service('router.builder')->rebuild();
    $owners = [];
    foreach (\Drupal::service('router.route_provider')->getRoutesByPattern('/search/node') as $route) {
      if ($route->getPath() === '/search/node') {
        $owners[] = $route->getDefault('view_id');
      }
    }
    $this->assertSame(['site_search_node_search'], $owners);
  }

}
