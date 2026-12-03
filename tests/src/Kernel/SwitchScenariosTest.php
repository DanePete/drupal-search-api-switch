<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\search\Entity\SearchPage;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\DefinitionBuilder;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\SwitchUninstallValidator;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the sites that make a switch hard: several pages, themes, servers.
 */
#[CoversClass(SwitchUninstallValidator::class)]
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchScenariosTest extends SwitchKernelTestBase {

  /**
   * Several search pages and blocks in several themes.
   */
  public function testSeveralPagesAndThemes(): void {
    // A theme that styles core's search block by its plugin and form IDs,
    // as Olivero does, on every core version.
    \Drupal::service('theme_installer')->install(['search_api_switch_test_theme']);
    $this->createContent();
    SearchPage::create([
      'id' => 'acme_catalogue',
      'label' => 'Catalogue',
      'path' => 'catalogue',
      'plugin' => 'node_search',
      'weight' => 2,
      'configuration' => ['rankings' => []],
    ])->save();
    $users = SearchPage::load('user_search') ?? SearchPage::create([
      'id' => 'user_search',
      'plugin' => 'user_search',
      'configuration' => [],
    ]);
    $users->set('label', 'Users')->set('path', 'user')->set('weight', 5)->enable()->save();
    $this->placeSearchBlock('stark_search');
    $this->placeSearchBlock('acme_catalogue_search', 'acme_catalogue', 'search_api_switch_test_theme', 'secondary_menu', 7);
    $this->placeSearchBlock('stark_user_search', 'user_search', 'stark', 'sidebar_first', 1);
    $old = $this->placeSearchBlock('stark_old_search', NULL, 'stark', 'footer', 9);
    $old->disable()->save();
    $this->updateCoreIndex();

    $plan = $this->applyPlan();
    // The theme styles core's search block with its own templates; that is
    // said, and the theme module makes them apply to the replacement too.
    $styled = array_values(array_filter($plan->notices(), static fn (Notice $notice): bool => $notice->code === 'theme_styles_search_block'));
    $this->assertCount(1, $styled);
    $this->assertSame('search_api_switch_test_theme', $styled[0]->subject);
    $this->assertSame('info', $styled[0]->severity->value);
    $this->assertStringContainsString('search_api_switch_test_theme/templates/block--search-form-block.html.twig', (string) $styled[0]->message);
    $this->assertStringContainsString('search_api_switch_test_theme/templates/form--search-block-form.html.twig', (string) $styled[0]->message);
    $this->assertSame(['search/node', 'search'], $plan->pages['node_search']['paths']);
    $this->assertSame(['search/catalogue'], $plan->pages['acme_catalogue']['paths']);
    $this->assertSame('skip', $plan->pages['user_search']['decision']);

    $catalogue = $this->loadBlock('acme_catalogue_search_search_api');
    $this->assertSame('search_api_switch_test_theme', $catalogue->getTheme());
    $this->assertSame('secondary_menu', $catalogue->getRegion());
    $this->assertSame(7, $catalogue->getWeight());
    $this->assertSame(DefinitionBuilder::formBlockPluginId('site_search_acme_catalogue'), $catalogue->getPluginId());
    $this->assertSame(DefinitionBuilder::formBlockPluginId('site_search_node_search'), $this->loadBlock('stark_search_search_api')->getPluginId());
    $this->assertNull(Block::load('stark_user_search_search_api'));

    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertFalse($this->loadPage('node_search')->status());
    $this->assertFalse($this->loadPage('acme_catalogue')->status());
    $this->assertTrue($this->loadPage('user_search')->status());
    $this->assertTrue($this->loadBlock('stark_user_search')->status());
    $this->assertTrue($this->loadBlock('acme_catalogue_search_search_api')->status());
    $this->assertFalse($this->loadBlock('acme_catalogue_search')->status());
    // A disabled core block is replaced, and both stay disabled.
    $this->assertFalse($this->loadBlock('stark_old_search')->status());
    $this->assertFalse($this->loadBlock('stark_old_search_search_api')->status());

    $owners = [];
    foreach (['/search/node', '/search/catalogue', '/search', '/search/user'] as $path) {
      foreach (\Drupal::service('router.route_provider')->getRoutesByPattern($path) as $name => $route) {
        if ($route->getPath() === $path) {
          $owners[$path] = $route->getDefault('view_id') ?? $name;
        }
      }
    }
    $this->assertSame([
      '/search/node' => 'site_search_node_search',
      '/search/catalogue' => 'site_search_acme_catalogue',
      '/search' => 'site_search_node_search',
      '/search/user' => 'search.view_user_search',
    ], $owners);

    // Uninstalling Search would remove the user search page; that is said.
    $codes = array_map(static fn (Notice $notice): string => $notice->code, \Drupal::service('search_api_switch.cutover')->checks(TRUE));
    $this->assertContains('uninstall_removes_page', $codes);
    $this->assertContains('uninstall_removes', $codes);

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    foreach (['node_search', 'acme_catalogue', 'user_search'] as $id) {
      $this->assertTrue($this->loadPage($id)->status(), $id);
    }
    $this->assertTrue($this->loadBlock('acme_catalogue_search')->status());
    $this->assertFalse($this->loadBlock('stark_old_search')->status());
    $this->assertNull(View::load('site_search_acme_catalogue'));
  }

  /**
   * Translations are indexed separately; the language option filters them.
   */
  public function testMultilingual(): void {
    $this->enableModules(['language', 'content_translation']);
    $this->installConfig(['language']);
    $this->installEntitySchema('configurable_language');
    ConfigurableLanguage::createFromLangcode('de')->save();
    \Drupal::service('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $node = $this->createNode('Acme anvils for every workshop');
    $node->addTranslation('de', ['title' => 'Acme Amboss für jede Werkstatt'])->save();
    $this->createNode('Northwind tea imports');
    $this->updateCoreIndex();

    $plan = $this->applyPlan();
    $codes = array_map(static fn (Notice $notice): string => $notice->code, $plan->notices());
    $this->assertContains('multilingual', $codes);
    $nid = $node->id();
    // Both engines return every language, each translation on its own.
    $this->assertEqualsCanonicalizing(["$nid:en", "$nid:de"], $this->viewResults('site_search_node_search', 'acme'));
    $this->assertSame(["$nid:de"], $this->viewResults('site_search_node_search', 'werkstatt'));

    $report = \Drupal::service('search_api_switch.verifier')->verify(['acme', 'werkstatt']);
    $this->assertEqualsCanonicalizing(["$nid:en", "$nid:de"], $report['rows'][0]['core']);
    $this->assertSame(1.0, $report['rows'][0]['coverage']);
    $this->assertSame(1.0, $report['rows'][1]['coverage']);

    // With "current", the view only answers in the content language.
    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->applyPlan(new PlanOptions(language: PlanOptions::LANGUAGE_CURRENT));
    $this->assertSame(["$nid:en"], $this->viewResults('site_search_node_search', 'acme'));
    $this->assertSame([], $this->viewResults('site_search_node_search', 'werkstatt'));
  }

  /**
   * A Layout Builder search block warns at plan time and blocks cutover.
   */
  public function testLayoutBuilderBlockBlocksCutover(): void {
    $this->enableModules(['layout_discovery', 'layout_builder']);
    $this->installConfig(['layout_builder']);
    $this->createContent();
    $this->updateCoreIndex();
    /** @var \Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay $display */
    $display = \Drupal::service('entity_display.repository')->getViewDisplay('node', 'article');
    $display->enableLayoutBuilder()->appendSection(new Section('layout_onecol', [], [
      new SectionComponent('2f6b9e2c-1d4a-4f4e-9c55-acme00000001', 'content', [
        'id' => 'search_form_block',
        'label' => 'Search',
        'label_display' => '0',
        'provider' => 'search',
        'page_id' => NULL,
      ]),
    ]))->save();

    $plan = $this->plan();
    $codes = array_map(static fn (Notice $notice): string => $notice->code, $plan->notices());
    $this->assertContains('layout_builder_block', $codes);
    $this->applyPlan();
    $cutover = \Drupal::service('search_api_switch.cutover');
    $errors = array_map(static fn (Notice $notice): string => $notice->code, array_filter($cutover->checks(FALSE), static fn (Notice $notice): bool => $notice->severity->value === 'error'));
    $this->assertSame(['layout_builder_block'], array_values($errors));
    $this->expectException(SwitchException::class);
    $cutover->execute(FALSE);
  }

  /**
   * Google-backed pages are an opt-in source, never queried.
   */
  public function testGoogleBackedPage(): void {
    $this->enableModules(['search_api_switch_google_test']);
    $this->createContent();
    $this->updateCoreIndex();
    SearchPage::create([
      'id' => 'acme_google',
      'label' => 'Site search (Google)',
      'path' => 'google',
      'plugin' => 'google_json_api_search',
      'weight' => 1,
      'configuration' => [],
    ])->save();
    Block::create([
      'id' => 'stark_google_search',
      'theme' => 'stark',
      'region' => 'header',
      'weight' => 2,
      'plugin' => 'google_cse',
      'settings' => [
        'id' => 'google_cse',
        'label' => 'Search the site',
        'label_display' => 'visible',
        'provider' => 'search_api_switch_google_test',
        'search_id' => 'acme_google',
        'search_type' => 'google',
      ],
    ])->save();

    // By default the Google page is left alone, with a warning about 2027.
    $plan = $this->plan();
    $this->assertSame('skip', $plan->pages['acme_google']['decision']);
    $codes = array_map(static fn (Notice $notice): string => $notice->code, $plan->notices());
    $this->assertContains('google_json_api', $codes);
    $this->assertSame('keep', $plan->blocks['stark_google_search']['decision']);

    // Selected, it is switched, and the change of source is spelled out.
    $options = new PlanOptions(pages: ['acme_google']);
    $plan = $this->plan($options);
    $this->assertFalse($plan->isBlocked());
    $this->assertSame(['search/google'], $plan->pages['acme_google']['paths']);
    $this->assertContains('google_source_replaced', array_map(static fn (Notice $notice): string => $notice->code, $plan->notices()));
    $this->assertSame('stark_google_search_search_api', $plan->blocks['stark_google_search']['replacement']);
    $this->assertSame('skip', $plan->pages['node_search']['decision']);

    $this->applyPlan($options);
    $replacement = $this->loadBlock('stark_google_search_search_api');
    $this->assertSame('Search the site', $replacement->get('settings')['views_label']);
    // Nothing to compare against: the stand-in throws if it is ever run.
    try {
      \Drupal::service('search_api_switch.verifier')->verify(['acme']);
      $this->fail('A Google-backed page was queried.');
    }
    catch (SwitchException $e) {
      $this->assertStringContainsString('Only Google-backed search pages were switched', $e->getMessage());
    }
    $codes = array_map(static fn (Notice $notice): string => $notice->code, \Drupal::service('search_api_switch.cutover')->checks(FALSE));
    $this->assertContains('not_comparable', $codes);
    $this->assertNotContains('not_verified', $codes);

    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertFalse($this->loadPage('acme_google')->status());
    $this->assertFalse($this->loadBlock('stark_google_search')->status());
    $this->assertTrue($this->loadPage('node_search')->status());
    $owner = NULL;
    foreach (\Drupal::service('router.route_provider')->getRoutesByPattern('/search/google') as $route) {
      if ($route->getPath() === '/search/google') {
        $owner = $route->getDefault('view_id');
      }
    }
    $this->assertSame('site_search_acme_google', $owner);
    $this->assertCount(3, $this->viewResults('site_search_acme_google', 'acme'));

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertTrue($this->loadPage('acme_google')->status());
    $this->assertTrue($this->loadBlock('stark_google_search')->status());
    $this->assertNull(Block::load('stark_google_search_search_api'));
  }

  /**
   * A site with core Search but no content and no blocks switches cleanly.
   */
  public function testEmptySite(): void {
    $plan = $this->plan();
    $this->assertFalse($plan->isBlocked());
    $this->assertSame([], $plan->blocks);
    $this->assertSame(0, $plan->stats['published_nodes']);
    $this->applyPlan();
    $this->assertSame([], \Drupal::service('search_api_switch.verifier')->sampleQueries());
    $codes = array_map(static fn (Notice $notice): string => $notice->code, \Drupal::service('search_api_switch.cutover')->checks(FALSE));
    $this->assertContains('index_complete', $codes);
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame(SwitchLedger::STAGE_CUTOVER, $this->ledger()->stage());
    $this->assertSame([], $this->viewResults('site_search_node_search', 'acme'));
  }

  /**
   * An existing server is used and never deleted.
   */
  public function testExistingServerIsReusedAndKept(): void {
    \Drupal::service('module_installer')->install(['search_api_db']);
    Server::create([
      'id' => 'acme_database',
      'name' => 'Acme database',
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 3,
        'matching' => 'words',
        'phrase' => 'bigram',
      ],
      'status' => TRUE,
    ])->save();
    $this->createContent();
    $this->updateCoreIndex();
    $plan = $this->applyPlan(new PlanOptions(server: 'acme_database'));
    $this->assertSame('reuse', $plan->server['mode']);
    $this->assertSame('acme_database', $this->loadIndex('site_search_content')->getServerId());
    $this->assertSame(['search_api_switch_theme'], $this->ledger()->installedModules());
    $this->assertArrayNotHasKey('search_api.server.acme_database', $this->ledger()->created());

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertNotNull(Server::load('acme_database'));
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('search_api_db'));
    $this->assertNull(Index::load('site_search_content'));
  }

  /**
   * A failure part-way is recorded, and rollback removes what was made.
   */
  public function testPartialFailureCanBeRolledBack(): void {
    $this->enableModules(['search_api_switch_test']);
    $this->createContent();
    $this->placeSearchBlock('stark_search');
    \Drupal::state()->set('search_api_switch_test.fail', 'view');
    $plan = $this->plan();
    $this->assertContains('acme_checked', array_map(static fn (Notice $notice): string => $notice->code, $plan->notices()));
    try {
      \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
      $this->fail('The simulated failure was not raised.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('Simulated failure', $e->getMessage());
    }
    $this->assertSame(SwitchLedger::STAGE_APPLYING, $this->ledger()->stage());
    $created = array_keys($this->ledger()->created());
    sort($created);
    $this->assertSame(['search_api.index.site_search_content', 'search_api.server.site_search'], $created);
    // Applying again is refused until the partial switch is rolled back.
    \Drupal::state()->delete('search_api_switch_test.fail');
    try {
      \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $this->plan()->fingerprint());
      $this->fail('A second plan was applied over a partial one.');
    }
    catch (SwitchException $e) {
      $this->assertStringContainsString('already been applied', $e->getMessage());
    }
    $codes = array_map(static fn (Notice $notice): string => $notice->code, \Drupal::service('search_api_switch.cutover')->checks(FALSE));
    $this->assertSame(['not_applied'], $codes);

    \Drupal::service('search_api_switch.rollback')->execute(FALSE);
    $this->assertNull(Server::load('site_search'));
    $this->assertNull(Index::load('site_search_content'));
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('search_api_db'));

    // Now it applies, and the subscriber's adjustment is in the view.
    $this->applyPlan();
    $this->assertSame('Acme search results, adjusted by a subscriber.', $this->loadView('site_search_node_search')->get('description'));
  }

  /**
   * An error added by a subscriber blocks the plan.
   */
  public function testSubscriberCanBlockPlan(): void {
    $this->enableModules(['search_api_switch_test']);
    \Drupal::state()->set('search_api_switch_test.block', TRUE);
    $plan = $this->plan();
    $this->assertTrue($plan->isBlocked());
    $this->expectException(SwitchException::class);
    \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
  }

  /**
   * Uninstalls are refused while a switch is half done, also on import.
   */
  public function testUninstallValidator(): void {
    $validator = \Drupal::service('search_api_switch.uninstall_validator');
    $this->assertSame([], $validator->validate('search'));
    $this->createContent();
    $this->applyPlan();
    $validator = \Drupal::service('search_api_switch.uninstall_validator');
    $this->assertCount(1, $validator->validate('search'));
    $this->assertCount(1, $validator->validate('search_api_switch'));
    $this->assertSame([], $validator->validate('node'));

    // A deployment that also imports a cut-over ledger may uninstall Search.
    $source = new MemoryStorage();
    $source->write(SwitchLedger::CONFIG, ['stage' => SwitchLedger::STAGE_CUTOVER]);
    $this->assertSame([], $validator->validateConfigImport('search', $source));
    $source->write(SwitchLedger::CONFIG, ['stage' => SwitchLedger::STAGE_APPLIED]);
    $this->assertCount(1, $validator->validateConfigImport('search', $source));
    $this->assertSame([], $validator->validateConfigImport('search_api_switch', $source));

    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame([], \Drupal::service('search_api_switch.uninstall_validator')->validate('search'));
  }

  /**
   * Node grants hide the same content from both engines.
   *
   * A switch that showed visitors what core's node access hid would be the
   * worst outcome. Every node here is controlled by node_access_test's
   * grants, which only accounts with "node test view" (and the author) hold.
   * The same account searches both engines one after the other, so the new
   * view's results cache must keep them apart too.
   */
  public function testNodeGrantsHideTheSameContent(): void {
    $this->enableModules(['node_access_test']);
    $author = User::create(['name' => 'acme_author', 'status' => 1]);
    $author->save();
    $titles = [
      'Acme anvils for every workshop' => TRUE,
      'Visiting the Acme factory' => TRUE,
      'Unpublished Acme roadmap' => FALSE,
    ];
    foreach ($titles as $title => $published) {
      Node::create(['type' => 'article', 'title' => $title, 'status' => $published, 'uid' => $author->id()])->save();
    }
    Role::create(['id' => 'acme_staff', 'label' => 'Acme staff'])
      ->grantPermission('access content')
      ->grantPermission('search content')
      ->grantPermission('node test view')
      ->save();
    $staff = User::create(['name' => 'acme_staff', 'status' => 1, 'roles' => ['acme_staff']]);
    $staff->save();
    $this->updateCoreIndex();
    $this->applyPlan();

    $verifier = \Drupal::service('search_api_switch.verifier');
    foreach ([[NULL, 0], [$staff, 2], [NULL, 0]] as [$account, $expected]) {
      $row = $verifier->verify(['acme'], $account)['rows'][0];
      $this->assertSame($expected, $row['core_total'], 'Core');
      $this->assertSame($expected, $row['search_api_total'], 'Search API');
      $this->assertEqualsCanonicalizing($row['core'], $row['search_api']);
    }
  }

  /**
   * The module that provides a switched page cannot go before cutover.
   *
   * Uninstalling it deletes the core page that still serves visitors, as
   * uninstalling Search would: content search lives in search_node on
   * Drupal 11.4 and in contributed Search, and in Node on 11.3.
   */
  public function testUninstallValidatorKeepsSwitchedPageProviders(): void {
    $this->createContent();
    $this->applyPlan();
    $providers = array_diff($this->loadPage('node_search')->getDependencies()['module'] ?? [], ['search']);
    $this->assertNotEmpty($providers);
    $validator = \Drupal::service('search_api_switch.uninstall_validator');
    foreach ($providers as $module) {
      $this->assertCount(1, $validator->validate($module), $module);
    }
    // After cutover Search goes, and its submodules with it.
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $validator = \Drupal::service('search_api_switch.uninstall_validator');
    foreach ($providers as $module) {
      $this->assertSame([], $validator->validate($module), $module);
    }
  }

  /**
   * The status report follows the stage.
   */
  public function testRuntimeRequirements(): void {
    $requirement = static function (): array {
      $requirements = \Drupal::moduleHandler()->invoke('search_api_switch', 'runtime_requirements');
      return $requirements['search_api_switch'];
    };
    $this->assertSame('Not started', (string) $requirement()['value']);
    $this->createContent();
    $plan = $this->plan();
    \Drupal::service('search_api_switch.applier')->applyAll($plan->options, $plan->fingerprint());
    // Applied but not indexed: a warning.
    $this->assertSame(RequirementSeverity::Warning, $requirement()['severity']);
    $this->assertStringContainsString('6 items are still waiting', (string) $requirement()['description']);
    $this->loadIndex('site_search_content')->indexItems();
    $this->assertSame(RequirementSeverity::Info, $requirement()['severity']);
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame('Cut over to Search API', (string) $requirement()['value']);
    // Someone deletes the view behind the switch's back.
    $this->loadView('site_search_node_search')->delete();
    $this->assertSame(RequirementSeverity::Warning, $requirement()['severity']);
    $this->assertStringContainsString('views.view.site_search_node_search', (string) $requirement()['description']);
  }

  /**
   * The verifier compares as the given account and leaves messages alone.
   */
  public function testVerifier(): void {
    $this->createContent();
    $this->updateCoreIndex();
    $verifier = \Drupal::service('search_api_switch.verifier');
    try {
      $verifier->verify(['acme']);
      $this->fail('Verifying before applying was allowed.');
    }
    catch (SwitchException) {
      // Expected.
    }
    $this->applyPlan();
    // Applying installed the database backend, which rebuilt the container.
    $verifier = \Drupal::service('search_api_switch.verifier');
    \Drupal::messenger()->addStatus('Acme operator note');
    $report = $verifier->verify(['acme', 'zeppelin', 'an']);
    $this->assertSame(['status' => ['Acme operator note']], array_map(static fn (array $list): array => array_map('strval', $list), \Drupal::messenger()->all()));
    [$acme, $zeppelin, $short] = $report['rows'];
    $this->assertSame(3, $acme['core_total']);
    $this->assertSame(3, $acme['search_api_total']);
    $this->assertSame(1.0, $acme['coverage']);
    $this->assertSame(0, $zeppelin['core_total']);
    $this->assertSame(0, $zeppelin['search_api_total']);
    // Shorter than the minimum word length: neither engine searches.
    $this->assertSame(0, $short['core_total']);
    $this->assertSame(0, $short['search_api_total']);
    $this->assertSame(2, $report['summary']['both_empty']);
    // Search API finds everything core finds: what the benchmark used to
    // check at scale, now asserted where correctness is tested.
    $this->assertSame(1.0, $report['summary']['mean_recall']);
    $this->assertSame('anonymous', $report['account']);
    $this->assertSame($report, $verifier->lastReport());

    // An account that may not view content finds nothing in either engine.
    $user = $this->createUserWithoutAccess();
    $report = $verifier->verify(['acme'], $user);
    $this->assertSame(['core' => FALSE, 'search_api' => FALSE], $report['access']);
    $this->assertSame(0, $report['rows'][0]['core_total']);
    $this->assertSame(0, $report['rows'][0]['search_api_total']);
  }

  /**
   * Creates a user whose only role cannot view content.
   */
  protected function createUserWithoutAccess(): UserInterface {
    // User 1 bypasses every access check, so it must not be the auditor.
    User::create(['name' => 'acme_admin', 'mail' => 'admin@example.test', 'status' => 1])->save();
    Role::create(['id' => 'acme_auditor', 'label' => 'Acme auditor'])->save();
    $authenticated = Role::load('authenticated');
    $this->assertNotNull($authenticated);
    $authenticated->revokePermission('access content')->save();
    $user = User::create([
      'name' => 'auditor',
      'mail' => 'auditor@example.test',
      'status' => 1,
      'roles' => ['acme_auditor'],
    ]);
    $user->save();
    return $user;
  }

}
