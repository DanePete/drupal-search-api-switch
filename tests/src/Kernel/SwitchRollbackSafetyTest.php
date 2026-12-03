<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\block\Entity\Block;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Switch\SwitchRollback;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests every rule that keeps a rollback from destroying anyone else's work.
 *
 * Each check a rollback can report has a test here that asserts both what
 * it says and what is left on the site afterwards.
 */
#[CoversClass(SwitchRollback::class)]
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchRollbackSafetyTest extends SwitchKernelTestBase {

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
   * A view rebuilt under the switch's machine name is the site builder's.
   *
   * The reviewer's R7: delete the switch's view and create one with the same
   * ID (as rebuilding it in Views UI, or a config import, does). The index
   * the rollback deletes would take that view with it.
   */
  public function testReplacedViewIsKept(): void {
    $this->applyPlan();
    $values = $this->loadView('site_search_node_search')->toArray();
    $this->loadView('site_search_node_search')->delete();
    unset($values['uuid']);
    $values['label'] = 'Acme search, rebuilt';
    $theirs = View::create($values);
    $theirs->save();

    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'warning', 'replaced', 'views.view.site_search_node_search');
    $this->assertNotice($checks, 'error', 'dependent', 'views.view.site_search_node_search');
    $this->assertRollbackRefused(FALSE);
    $this->assertRollbackRefused(TRUE);
    $view = View::load('site_search_node_search');
    $this->assertNotNull($view, "The site builder's view survives the rollback.");
    $this->assertSame($theirs->uuid(), $view->uuid());
    $this->assertNotNull(Index::load('site_search_content'));
    $this->assertSame(SwitchLedger::STAGE_APPLIED, $this->ledger()->stage());

    // Once their view no longer needs the index, the rollback goes ahead
    // and still leaves nothing of the switch behind.
    $view->delete();
    $this->rollback()->execute(FALSE);
    $this->assertNull(Index::load('site_search_content'));
    $this->assertNull(Server::load('site_search'));
  }

  /**
   * A block placed under a replacement block's ID is the site builder's.
   *
   * The reviewer's R8.
   */
  public function testReplacedBlockIsKept(): void {
    $this->applyPlan();
    $values = $this->loadBlock('stark_search_search_api')->toArray();
    $this->loadBlock('stark_search_search_api')->delete();
    unset($values['uuid']);
    $values['region'] = 'footer';
    $theirs = Block::create($values);
    $theirs->save();

    $checks = $this->rollback()->checks(TRUE);
    $this->assertNotice($checks, 'warning', 'replaced', 'block.block.stark_search_search_api');
    $this->assertNotice($checks, 'error', 'dependent', 'block.block.stark_search_search_api');
    $this->assertRollbackRefused(TRUE);
    $block = Block::load('stark_search_search_api');
    $this->assertNotNull($block);
    $this->assertSame($theirs->uuid(), $block->uuid());
    $this->assertSame('footer', $block->getRegion());
  }

  /**
   * An index rebuilt under the switch index's machine name is kept.
   */
  public function testReplacedIndexIsKept(): void {
    $this->applyPlan();
    $values = $this->loadIndex('site_search_content')->toArray();
    // Deleting the index deletes the switch's view and block with it.
    $this->loadIndex('site_search_content')->delete();
    unset($values['uuid']);
    $theirs = Index::create($values);
    $theirs->save();

    $checks = $this->rollback()->checks(TRUE);
    $this->assertNotice($checks, 'warning', 'replaced', 'search_api.index.site_search_content');
    $this->assertNotice($checks, 'info', 'already_deleted', 'views.view.site_search_node_search');
    $this->assertNotice($checks, 'info', 'already_deleted', 'block.block.stark_search_search_api');
    // The switch's server is still its own, but deleting it would delete
    // the site builder's index.
    $this->assertNotice($checks, 'info', 'delete', 'search_api.server.site_search');
    $this->assertNotice($checks, 'error', 'dependent', 'search_api.index.site_search_content');
    $this->assertRollbackRefused(TRUE);
    $index = Index::load('site_search_content');
    $this->assertNotNull($index);
    $this->assertSame($theirs->uuid(), $index->uuid());
    $this->assertNotNull(Server::load('site_search'));
  }

  /**
   * Core pages and blocks are restored only as the switch left them.
   */
  public function testCoreRestoreRules(): void {
    $this->placeSearchBlock('stark_footer_search', NULL, 'stark', 'footer', 4);
    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    // A site builder turns one core block back on and deletes the other,
    // with its replacement: nothing is left there to keep.
    $this->loadBlock('stark_search')->enable()->save();
    $this->loadBlock('stark_footer_search')->delete();
    $this->loadBlock('stark_footer_search_search_api')->delete();

    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'info', 'restore_skipped', 'block.block.stark_search');
    $this->assertNotice($checks, 'info', 'restore_gone', 'block.block.stark_footer_search');
    $this->assertNotice($checks, 'info', 'restore', 'search.page.node_search');
    $this->rollback()->execute(FALSE);
    $this->assertTrue($this->loadBlock('stark_search')->status());
    $this->assertNull(Block::load('stark_footer_search'));
    $this->assertTrue($this->loadPage('node_search')->status());
  }

  /**
   * A replacement whose core block is gone is not deleted by a rollback.
   *
   * Deleting the disabled core block after cutover is ordinary clean-up.
   * Rolling back would then delete the replacement too, and leave that
   * place in the theme without any search form: the rollback refuses and
   * says what to do, unless it is told to delete anyway.
   */
  public function testDeletedCoreBlockKeepsItsReplacement(): void {
    $this->placeSearchBlock('stark_footer_search', NULL, 'stark', 'footer', 4);
    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->loadBlock('stark_footer_search')->delete();

    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'error', 'restore_gone_replacement', 'block.block.stark_footer_search');
    $this->assertStringContainsString('stark_footer_search_search_api', $this->message($checks, 'restore_gone_replacement'));
    try {
      $this->rollback()->execute(FALSE);
      $this->fail('The rollback deleted the only search form in the footer.');
    }
    catch (SwitchException) {
      // Expected.
    }
    $this->assertTrue($this->loadBlock('stark_footer_search_search_api')->status());
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());

    // Told to, it goes ahead and says what is lost.
    $checks = $this->rollback()->checks(TRUE);
    $this->assertNotice($checks, 'warning', 'restore_gone_replacement', 'block.block.stark_footer_search');
    $this->assertSame([], $this->errors($checks));
    $this->rollback()->execute(TRUE);
    $this->assertNull(Block::load('stark_footer_search_search_api'));
    $this->assertTrue($this->loadBlock('stark_search')->status());
  }

  /**
   * A switched core page that is gone keeps its view from a rollback.
   */
  public function testDeletedCorePageKeepsItsView(): void {
    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->loadPage('node_search')->delete();

    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'error', 'restore_gone_replacement', 'search.page.node_search');
    $this->assertStringContainsString('/search/node', $this->message($checks, 'restore_gone_replacement'));
    try {
      $this->rollback()->execute(FALSE);
      $this->fail('The rollback deleted the only search on /search/node.');
    }
    catch (SwitchException) {
      // Expected.
    }
    $this->assertNotNull(View::load('site_search_node_search'));
  }

  /**
   * An edited replacement block is deleted anyway, and says so.
   */
  public function testEditedReplacementBlockIsDeleted(): void {
    $this->applyPlan();
    $this->loadBlock('stark_search_search_api')->setRegion('footer')->save();
    $this->assertSame(SwitchLedger::CHANGED, $this->ledger()->ownership('block.block.stark_search_search_api'));
    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'warning', 'changed_block', 'block.block.stark_search_search_api');
    $this->assertSame([], $this->errors($checks));
    $this->rollback()->execute(FALSE);
    $this->assertNull(Block::load('stark_search_search_api'));
    $this->assertTrue($this->loadBlock('stark_search')->status());
  }

  /**
   * Configuration deleted outside the switch is reported, not missed.
   */
  public function testAlreadyDeletedConfiguration(): void {
    $this->applyPlan();
    $this->loadBlock('stark_search_search_api')->delete();
    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'info', 'already_deleted', 'block.block.stark_search_search_api');
    $this->rollback()->execute(FALSE);
    $this->assertNull(View::load('site_search_node_search'));
    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledger()->stage());
  }

  /**
   * A module the switch installed is kept when something else now uses it.
   */
  public function testModuleInUseIsKept(): void {
    $this->applyPlan();
    Server::create([
      'id' => 'acme_archive',
      'name' => 'Acme archive',
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'words'],
    ])->save();
    $checks = $this->rollback()->checks(FALSE);
    $this->assertNotice($checks, 'info', 'keep_module', 'search_api_db');
    $this->assertNotice($checks, 'info', 'uninstall_module', 'search_api_switch_theme');
    $this->assertSame([], $this->rollback()->execute(FALSE));
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_db'));
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'));
    $this->assertNotNull(Server::load('acme_archive'));
    $this->assertNull(Server::load('site_search'));
  }

  /**
   * A module that cannot be uninstalled after the rollback is reported.
   *
   * The rollback itself is done by then; it says what is left instead of
   * failing.
   */
  public function testModuleThatCannotBeUninstalledIsReported(): void {
    $this->enableModules(['search_api_switch_test']);
    $this->applyPlan();
    \Drupal::state()->set('search_api_switch_test.keep_module', 'search_api_db');
    $after = $this->rollback()->execute(FALSE);
    $this->assertCount(1, $after);
    $this->assertSame('module_kept', $after[0]->code);
    $this->assertSame('search_api_db', $after[0]->subject);
    $this->assertStringContainsString('Acme archive still uses it', (string) $after[0]->message);
    $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledger()->stage());
    $this->assertNull(Server::load('site_search'));
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_db'));
    // The other module the switch installed still went.
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'));
  }

  /**
   * A failure at any step is recorded, and rollback removes what was made.
   *
   * Failures after a save and after installing modules included: the test
   * subscriber throws while each kind of configuration is being created.
   */
  public function testFailureAtEveryStepRollsBackCleanly(): void {
    $this->enableModules(['search_api_switch_test']);
    $expected = [
      'server' => [],
      'index' => ['search_api.server.site_search'],
      'view' => ['search_api.index.site_search_content', 'search_api.server.site_search'],
      'block' => [
        'search_api.index.site_search_content',
        'search_api.server.site_search',
        'views.view.site_search_node_search',
      ],
    ];
    foreach ($expected as $kind => $created) {
      \Drupal::state()->set('search_api_switch_test.fail', $kind);
      $plan = $this->plan();
      try {
        \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
        $this->fail("The simulated $kind failure was not raised.");
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('Simulated failure while creating a ' . $kind, $e->getMessage());
      }
      $this->assertSame(SwitchLedger::STAGE_APPLYING, $this->ledger()->stage(), $kind);
      $names = array_keys($this->ledger()->created());
      sort($names);
      $this->assertSame($created, $names, $kind);
      // Both modules were installed before anything failed, and recorded.
      $this->assertSame(['search_api_db', 'search_api_switch_theme'], $this->ledger()->installedModules(), $kind);

      \Drupal::state()->delete('search_api_switch_test.fail');
      $this->rollback()->execute(FALSE);
      $this->assertSame(SwitchLedger::STAGE_IDLE, $this->ledger()->stage(), $kind);
      $this->assertNull(Server::load('site_search'), $kind);
      $this->assertNull(Index::load('site_search_content'), $kind);
      $this->assertNull(View::load('site_search_node_search'), $kind);
      $this->assertNull(Block::load('stark_search_search_api'), $kind);
      $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_db'), $kind);
      $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_switch_theme'), $kind);
      $this->assertTrue($this->loadBlock('stark_search')->status(), $kind);
    }
  }

  /**
   * An apply run cannot write into a record a rollback started over.
   */
  public function testApplyRunOwnsTheRecord(): void {
    $applier = \Drupal::service('search_api_switch.applier');
    $plan = $this->plan();
    $first = $applier->operations($plan);
    [$operation, $arguments, $run] = $first[0];
    $applier->execute($operation, $arguments, $run);
    $this->assertSame(SwitchLedger::STAGE_APPLYING, $this->ledger()->stage());

    // Another administrator rolls back between two operations of the batch,
    // and applies again.
    $this->rollback()->execute(FALSE);
    $second = $applier->operations($this->plan());
    $this->assertNotSame($run, $second[0][2], 'Every run has its own ID.');
    \Drupal::service('search_api_switch.applier')->execute(...$second[0]);

    // The first batch's next operation is refused: it would write
    // configuration into the second run's record.
    $next = array_values(array_filter($first, static fn (array $operation): bool => $operation[0] === 'create_server'))[0];
    try {
      \Drupal::service('search_api_switch.applier')->execute(...$next);
      $this->fail('An operation of an abandoned run was executed.');
    }
    catch (SwitchException $e) {
      $this->assertStringContainsString('no longer belongs to this run', $e->getMessage());
    }
    $this->assertNull(Server::load('site_search'));
    $this->assertSame([], $this->ledger()->created());
  }

  /**
   * After cutover this module cannot go before Search does.
   */
  public function testSwitchModuleStaysUntilSearchIsUninstalled(): void {
    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $reasons = \Drupal::service('module_installer')->validateUninstall(['search_api_switch']);
    $this->assertNotEmpty($reasons['search_api_switch'] ?? []);
    $this->assertStringContainsString('lose the record that restores them', (string) reset($reasons['search_api_switch']));
    // Search can go, which finishes the switch; then this module can too.
    $this->assertSame([], \Drupal::service('module_installer')->validateUninstall(['search'])['search'] ?? []);
    \Drupal::service('search_api_switch.cutover')->execute(TRUE);
    $this->assertSame([], \Drupal::service('module_installer')->validateUninstall(['search_api_switch'])['search_api_switch'] ?? []);
  }

  /**
   * Uninstalling Search is checked against what the switch built, by UUID.
   */
  public function testUninstallChecks(): void {
    $this->enableModules(['search_api_switch_test', 'search_api_switch_search_dependent_test']);
    $this->applyPlan(new PlanOptions());
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $cutover = \Drupal::service('search_api_switch.cutover');

    // A module that requires Search would go with it.
    $this->assertNotice($cutover->checks(TRUE), 'error', 'search_dependents', '');
    \Drupal::service('module_installer')->uninstall(['search_api_switch_search_dependent_test']);

    // Another module's uninstall validator refuses.
    \Drupal::state()->set('search_api_switch_test.keep_search', TRUE);
    $cutover = \Drupal::service('search_api_switch.cutover');
    $checks = $cutover->checks(TRUE);
    $this->assertNotice($checks, 'error', 'uninstall_validation', 'search');
    $this->assertStringContainsString('Acme reports still read the core search index', $this->message($checks, 'uninstall_validation'));
    \Drupal::state()->delete('search_api_switch_test.keep_search');

    // Someone made the switch's view depend on Search: uninstalling would
    // delete it.
    $view = $this->loadView('site_search_node_search');
    $view->set('dependencies', ['enforced' => ['module' => ['search']]])->save();
    $this->assertNotice($cutover->checks(TRUE), 'error', 'uninstall_deletes_switch', 'views.view.site_search_node_search');

    // The same name, but the site builder's own view: it is listed with the
    // rest of what Search takes along, not mistaken for the switch's.
    $values = $view->toArray();
    $view->delete();
    unset($values['uuid']);
    View::create($values)->save();
    $checks = $cutover->checks(TRUE);
    $this->assertSame([], array_filter($checks, static fn (Notice $notice): bool => $notice->code === 'uninstall_deletes_switch'));
    $this->assertStringContainsString('views.view.site_search_node_search', $this->message($checks, 'uninstall_removes'));
  }

  /**
   * Returns the rollback service from the current container.
   */
  protected function rollback(): SwitchRollback {
    return \Drupal::service('search_api_switch.rollback');
  }

  /**
   * Asserts that a rollback is refused and changes nothing.
   */
  protected function assertRollbackRefused(bool $force): void {
    $created = $this->ledger()->created();
    try {
      $this->rollback()->execute($force);
      $this->fail('The rollback was not refused.');
    }
    catch (SwitchException $e) {
      $this->assertStringContainsString('Rollback refused', $e->getMessage());
    }
    $this->assertSame($created, $this->ledger()->created());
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
   * Returns the error findings.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   *
   * @return list<string>
   *   Their codes.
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
