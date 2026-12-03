<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\search\Entity\SearchPage;
use Drupal\search_api\Entity\Server;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\SwitchCutover;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Verify\SwitchVerifier;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that cutover leaves no page broken and refuses when it would.
 */
#[CoversClass(SwitchCutover::class)]
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchCutoverSafetyTest extends SwitchKernelTestBase {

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
   * Core search blocks placed after apply are replaced at cutover too.
   *
   * The reviewer's R1 and R5: a block placed while the index fills, and the
   * blocks a theme installed after apply brings along. Either would throw
   * once its search page is disabled, on every page it is on.
   */
  public function testLateBlocksAreReplaced(): void {
    $this->applyPlan();
    $this->placeSearchBlock('late_search', 'node_search', 'stark', 'footer', 1);
    $this->placeSearchBlock('late_disabled', NULL, 'stark', 'footer', 2)->disable()->save();
    // This theme ships an optional search block, as Olivero does.
    \Drupal::service('theme_installer')->install(['search_api_switch_test_theme']);
    $this->assertNotNull(Block::load('search_api_switch_test_theme_search'));

    $cutover = \Drupal::service('search_api_switch.cutover');
    $checks = $cutover->checks(FALSE);
    $this->assertNotice($checks, 'warning', 'late_block', 'late_search');
    $this->assertNotice($checks, 'warning', 'late_block', 'search_api_switch_test_theme_search');
    $this->assertNotice($checks, 'info', 'late_block', 'late_disabled');
    $this->assertSame([], $this->errors($checks));

    $cutover->execute(FALSE);
    foreach (['late_search' => 'footer', 'search_api_switch_test_theme_search' => 'header'] as $id => $region) {
      $this->assertFalse($this->loadBlock($id)->status(), $id);
      $new = $this->loadBlock($id . '_search_api');
      $this->assertTrue($new->status(), $id);
      $this->assertSame($region, $new->getRegion());
      $this->assertSame('views_exposed_filter_block:site_search_node_search-search_form', $new->getPluginId());
      $this->assertSame('block.block.' . $id, $this->ledger()->created()['block.block.' . $id . '_search_api']['source']);
    }
    $this->assertFalse($this->loadBlock('late_disabled')->status());
    $this->assertFalse($this->loadBlock('late_disabled_search_api')->status());
    // Every block still renders.
    foreach (['late_search_search_api', 'search_api_switch_test_theme_search_search_api', 'stark_search_search_api'] as $id) {
      $this->assertNotEmpty($this->renderBlock($id), $id);
    }

    // Rollback removes the late replacements too and restores the blocks.
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertNull(Block::load('late_search_search_api'));
    $this->assertNull(Block::load('search_api_switch_test_theme_search_search_api'));
    $this->assertTrue($this->loadBlock('late_search')->status());
    $this->assertTrue($this->loadBlock('search_api_switch_test_theme_search')->status());
    $this->assertStringContainsString('search/node', $this->renderBlock('late_search'));
  }

  /**
   * A core block placed after cutover is hidden rather than breaking pages.
   */
  public function testBlockPlacedAfterCutoverIsHidden(): void {
    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $block = $this->placeSearchBlock('after_cutover', 'node_search', 'stark', 'footer', 3);
    $this->assertFalse($block->access('view'), 'A block whose page is disabled is not shown.');
    // Its own render would throw: the page's route is gone.
    $this->assertSame([], \Drupal::service('router.route_provider')->getRoutesByNames(['search.view_node_search']));
    // The default page's block still shows (core picks an enabled page or
    // says search is disabled), and the status report names both.
    $default = $this->placeSearchBlock('after_cutover_default', NULL, 'stark', 'footer', 4);
    $this->assertTrue($default->access('view'));
    $requirement = $this->requirement();
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('after_cutover, after_cutover_default', (string) $requirement['description']);

    // Rolling back shows the block again: its page is back.
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    \Drupal::entityTypeManager()->getAccessControlHandler('block')->resetCache();
    $this->assertTrue($this->loadBlock('after_cutover')->access('view'));
  }

  /**
   * Without /search, /search keeps redirecting where it did.
   *
   * The reviewer's R2: with the user search page enabled, core would send
   * /search to user search once the content page is disabled.
   */
  public function testSearchRootKeepsRedirecting(): void {
    $this->enableUserSearch();
    $this->applyPlan(new PlanOptions(searchRoot: FALSE));
    $this->assertSame('/search/node', $this->redirectTarget('/search'));
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    // Core alone would now choose the user search page.
    $this->assertSame('user_search', \Drupal::service('search.search_page_repository')->getDefaultSearchPage());
    $this->assertSame('/search/node', $this->redirectTarget('/search'));

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $route = \Drupal::service('router.route_provider')->getRouteByName('search.view');
    $this->assertSame('node_search', $route->getDefault('entity'));
    $this->assertSame('/search/node', $this->redirectTarget('/search'));
  }

  /**
   * The /search path keeps redirecting when no other core page is enabled.
   *
   * Core builds its /search route only while some search page is enabled, so
   * on a site whose only page is the switched one the route is gone after
   * cutover, and it goes with Search when that is uninstalled.
   */
  public function testSearchRootRedirectsWithoutOtherPages(): void {
    foreach (SearchPage::loadMultiple() as $id => $page) {
      if ($id !== 'node_search') {
        $page->disable()->save();
      }
    }
    $this->applyPlan(new PlanOptions(searchRoot: FALSE));
    $this->assertSame('/search/node', $this->redirectTarget('/search'));
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame([], \Drupal::service('search.search_page_repository')->getActiveSearchPages());
    $this->assertSame('/search/node', $this->redirectTarget('/search'));

    \Drupal::service('search_api_switch.cutover')->execute(TRUE);
    $this->assertSame(SwitchLedger::STAGE_FINALIZED, $this->ledger()->stage());
    $this->assertSame('/search/node', $this->redirectTarget('/search'));
  }

  /**
   * A cutover stopped by a failed save never leaves a theme without a form.
   *
   * Any block save can fail: a module's presave hook throws, the database
   * goes away. Whichever of the two saves fails, one of the two search forms
   * stays enabled, and cutting over again finishes the job.
   */
  public function testInterruptedCutoverKeepsSearchForm(): void {
    $this->enableModules(['search_api_switch_test']);
    $this->applyPlan();
    $failures = [
      ['id' => 'stark_search_search_api', 'status' => TRUE],
      ['id' => 'stark_search', 'status' => FALSE],
    ];
    foreach ($failures as $failure) {
      \Drupal::state()->set('search_api_switch_test.fail_block_save', $failure);
      try {
        \Drupal::service('search_api_switch.cutover')->execute(FALSE);
        $this->fail('The simulated failure did not stop the cutover.');
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('Simulated failure', $e->getMessage());
      }
      $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());
      $this->assertTrue($this->loadBlock('stark_search')->status() || $this->loadBlock('stark_search_search_api')->status(), $failure['id'] . ': a search form is still shown.');
    }

    \Drupal::state()->delete('search_api_switch_test.fail_block_save');
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());
    $this->assertFalse($this->loadBlock('stark_search')->status());
    $this->assertTrue($this->loadBlock('stark_search_search_api')->status());

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertTrue($this->loadBlock('stark_search')->status());
    $this->assertNull(Block::load('stark_search_search_api'));
  }

  /**
   * A cutover that 1.0.2 left half-done is finished by the next one.
   *
   * Release 1.0.2 disabled the core block before enabling its replacement,
   * so a failed save could leave both disabled, with the core block recorded
   * as taken over.
   */
  public function testHalfDoneCutoverIsFinished(): void {
    $this->applyPlan();
    $core = $this->loadBlock('stark_search');
    $this->ledger()->recordModified($core, TRUE, FALSE);
    $core->disable()->save();
    $this->assertFalse($this->loadBlock('stark_search_search_api')->status());

    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertFalse($this->loadBlock('stark_search')->status());
    $this->assertTrue($this->loadBlock('stark_search_search_api')->status());
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertTrue($this->loadBlock('stark_search')->status());
  }

  /**
   * New content between review and apply does not invalidate the plan.
   *
   * The reviewer's R3, with core's own index: saving a node leaves it one
   * item behind until cron runs.
   */
  public function testNewContentKeepsReviewedPlan(): void {
    $plan = $this->plan();
    $this->createNode('Acme spring catalogue');
    $codes = array_map(static fn (Notice $notice): string => $notice->code, $this->plan()->notices());
    $this->assertContains('core_index_incomplete', $codes);
    \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());
  }

  /**
   * A site without the Block module switches, cuts over and rolls back.
   *
   * The reviewer's R9.
   */
  public function testWithoutBlockModule(): void {
    \Drupal::service('module_installer')->uninstall(['block']);
    $plan = $this->plan();
    $this->assertSame([], $plan->blocks);
    $this->applyPlan();
    $cutover = \Drupal::service('search_api_switch.cutover');
    $this->assertSame([], $this->errors($cutover->checks(FALSE)));
    $cutover->execute(FALSE);
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());
    $this->assertFalse($this->loadPage('node_search')->status());
    $this->assertSame([$this->nodes['Northwind tea imports']->id() . ':en'], $this->viewResults('site_search_node_search', 'tea'));
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertTrue($this->loadPage('node_search')->status());
    $this->assertNull(View::load('site_search_node_search'));
  }

  /**
   * What the switch created must still be there and its own.
   */
  public function testCreatedConfigurationMustBeIntact(): void {
    $this->applyPlan();
    $this->loadBlock('stark_search_search_api')->delete();
    $values = $this->loadView('site_search_node_search')->toArray();
    $this->loadView('site_search_node_search')->delete();
    unset($values['uuid']);
    View::create($values)->save();
    $checks = \Drupal::service('search_api_switch.cutover')->checks(FALSE);
    $this->assertNotice($checks, 'error', 'created_missing', 'block.block.stark_search_search_api');
    $this->assertNotice($checks, 'error', 'created_replaced', 'views.view.site_search_node_search');
    $this->assertCutoverRefused();
    // Nothing visitors see changed.
    $this->assertTrue($this->loadPage('node_search')->status());
    $this->assertTrue($this->loadBlock('stark_search')->status());
  }

  /**
   * The index must be enabled, fully tracked and indexed, its server up.
   */
  public function testIndexChecks(): void {
    $this->applyPlan();
    $index = $this->loadIndex('site_search_content');
    // Search API is still listing items.
    $task = ['datasource' => 'entity:node', 'page' => 0];
    \Drupal::service('search_api.task_manager')->addTask('trackItems', NULL, $index, $task);
    $this->assertNotice(\Drupal::service('search_api_switch.cutover')->checks(FALSE), 'error', 'tracking_incomplete', '');
    \Drupal::service('search_api.task_manager')->deleteTasks(['index_id' => $index->id()]);

    $index->disable()->save();
    $this->assertNotice(\Drupal::service('search_api_switch.cutover')->checks(FALSE), 'error', 'index_disabled', '');
    $this->assertCutoverRefused();
    $index->enable()->save();
    \Drupal::service('search_api_switch.indexer')->indexAll();
    $this->assertSame([], $this->errors(\Drupal::service('search_api_switch.cutover')->checks(FALSE)));
  }

  /**
   * A server that cannot be reached at cutover stops it.
   */
  public function testUnreachableServer(): void {
    $this->enableModules(['search_api_test']);
    Server::create([
      'id' => 'acme_remote',
      'name' => 'Acme remote search',
      'backend' => 'search_api_test',
      'backend_config' => [],
    ])->save();
    $options = new PlanOptions(server: 'acme_remote');
    $plan = $this->plan($options);
    \Drupal::service('search_api_switch.applier')->applyAll($options, $plan->fingerprint());
    $this->loadIndex('site_search_content')->indexItems();
    $this->assertNotContains('server_unavailable', $this->errors(\Drupal::service('search_api_switch.cutover')->checks(FALSE)));
    \Drupal::state()->set('search_api_test.backend.return.isAvailable', FALSE);
    $this->assertNotice(\Drupal::service('search_api_switch.cutover')->checks(FALSE), 'error', 'server_unavailable', '');
    $this->assertCutoverRefused();
  }

  /**
   * A path taken since apply stops cutover; a weak comparison warns.
   */
  public function testSiteAndVerificationChecks(): void {
    $this->applyPlan();
    $this->enableModules(['search_api_switch_conflict_test']);
    \Drupal::service('router.builder')->rebuild();
    $this->assertNotice(\Drupal::service('search_api_switch.cutover')->checks(FALSE), 'error', 'path_conflict', 'node_search');
    $this->assertCutoverRefused();
    \Drupal::service('module_installer')->uninstall(['search_api_switch_conflict_test']);
    \Drupal::service('router.builder')->rebuild();

    // The last comparison found little of what core finds.
    \Drupal::keyValue(SwitchVerifier::COLLECTION)->set('verification', [
      'ran' => \Drupal::time()->getRequestTime() + 1,
      'summary' => [
        'queries' => 4,
        'regressions' => 2,
        'gains' => 0,
        'both_empty' => 0,
        'mean_recall' => 0.25,
        'mean_coverage' => 0.25,
      ],
      'rows' => [],
    ]);
    $checks = \Drupal::service('search_api_switch.cutover')->checks(FALSE);
    $this->assertNotice($checks, 'warning', 'regressions', '');
    $this->assertNotice($checks, 'warning', 'low_coverage', '');
    $this->assertStringContainsString('25%', $this->message($checks, 'low_coverage'));
    // Warnings, not errors: relevance legitimately differs.
    $this->assertSame([], $this->errors($checks));
  }

  /**
   * Menu links and templates that name a switched page's route are flagged.
   */
  public function testRouteReferences(): void {
    $this->enableModules(['link', 'menu_link_content']);
    $this->installEntitySchema('menu_link_content');
    MenuLinkContent::create([
      'title' => 'Search the Acme site',
      'link' => ['uri' => 'route:search.view_node_search'],
      'menu_name' => 'main',
    ])->save();
    // A theme with a template that builds the page's URL by route name.
    \Drupal::service('theme_installer')->install(['search_api_switch_test_theme']);
    $notices = array_values(array_filter($this->plan()->notices(), static fn (Notice $notice): bool => $notice->code === 'route_references'));
    $this->assertCount(1, $notices);
    $this->assertStringContainsString('Search the Acme site', (string) $notices[0]->message);
    $this->assertStringContainsString('search_api_switch_test_theme/templates/acme-search-link.html.twig', (string) $notices[0]->message);
    $this->applyPlan();
    $this->assertNotice(\Drupal::service('search_api_switch.cutover')->checks(FALSE), 'warning', 'route_references', 'node_search');
  }

  /**
   * The status report says when the sync directory would undo the switch.
   */
  public function testSyncDirectoryDrift(): void {
    $sync = new MemoryStorage();
    $this->assertNull($this->ledger()->syncStage($sync), 'An empty sync directory is not an export.');
    $sync->write('core.extension', ['module' => [], 'theme' => []]);
    $this->assertNull($this->ledger()->syncStage($sync), 'Nothing applied, nothing exported: they agree.');
    $this->applyPlan();
    $this->assertSame('', $this->ledger()->syncStage($sync));
    $sync->write(SwitchLedger::CONFIG, ['stage' => SwitchLedger::STAGE_APPLIED]);
    $this->assertNull($this->ledger()->syncStage($sync));
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->syncStage($sync));
  }

  /**
   * Places the user search page, enabled, as most sites have it.
   */
  protected function enableUserSearch(): void {
    $page = SearchPage::load('user_search') ?? SearchPage::create([
      'id' => 'user_search',
      'plugin' => 'user_search',
      'configuration' => [],
    ]);
    $page->set('label', 'Users')->set('path', 'user')->set('weight', 5)->enable()->save();
  }

  /**
   * Requests a path and returns the path it redirects to.
   */
  protected function redirectTarget(string $path): string {
    \Drupal::service('router.builder')->rebuildIfNeeded();
    $response = \Drupal::service('http_kernel')->handle(Request::create($path));
    $this->assertInstanceOf(RedirectResponse::class, $response, "$path redirects.");
    return (string) parse_url($response->getTargetUrl(), PHP_URL_PATH);
  }

  /**
   * Renders a block entity and returns the markup.
   */
  protected function renderBlock(string $id): string {
    $build = \Drupal::entityTypeManager()->getViewBuilder('block')->view($this->loadBlock($id));
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * Returns the module's status report entry.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  protected function requirement(): array {
    $requirements = \Drupal::moduleHandler()->invoke('search_api_switch', 'runtime_requirements');
    return $requirements['search_api_switch'];
  }

  /**
   * Asserts that cutover is refused and changes nothing.
   */
  protected function assertCutoverRefused(): void {
    try {
      \Drupal::service('search_api_switch.cutover')->execute(FALSE);
      $this->fail('The cutover was not refused.');
    }
    catch (SwitchException $e) {
      $this->assertStringContainsString('Cutover refused', $e->getMessage());
    }
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());
  }

  /**
   * Asserts that a notice with the code and subject is among the findings.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   * @param string $severity
   *   The severity value.
   * @param string $code
   *   The code.
   * @param string $subject
   *   The subject.
   */
  protected function assertNotice(array $notices, string $severity, string $code, string $subject): void {
    $found = array_map(static fn (Notice $notice): string => $notice->severity->value . ':' . $notice->code . ':' . $notice->subject, $notices);
    $this->assertContains("$severity:$code:$subject", $found, implode("\n", $found));
  }

  /**
   * Returns the codes of the error findings.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   *
   * @return list<string>
   *   The codes.
   */
  protected function errors(array $notices): array {
    return array_values(array_map(static fn (Notice $notice): string => $notice->code, array_filter($notices, static fn (Notice $notice): bool => $notice->severity->value === 'error')));
  }

  /**
   * Returns the message of the first finding with a code.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   * @param string $code
   *   The code.
   */
  protected function message(array $notices, string $code): string {
    foreach ($notices as $notice) {
      if ($notice->code === $code) {
        return (string) $notice->message;
      }
    }
    $this->fail("No $code finding.");
  }

}
