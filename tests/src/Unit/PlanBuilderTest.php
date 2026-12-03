<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Unit;

use Drupal\search_api_switch\Analysis\SiteAnalysis;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Plan\PlanStep;
use Drupal\search_api_switch\Plan\Severity;
use Drupal\Component\Gettext\PoItem;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests plan building against made-up sites.
 */
#[CoversClass(PlanBuilder::class)]
#[CoversClass(Plan::class)]
#[Group('search_api_switch')]
class PlanBuilderTest extends UnitTestCase {

  /**
   * The builder under test.
   */
  protected PlanBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->builder = new PlanBuilder();
    $this->builder->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Returns a typical site: content, user and help search, two themes.
   *
   * @param array<string, mixed> $overrides
   *   Constructor arguments to replace.
   */
  protected function site(array $overrides = []): SiteAnalysis {
    $page = static fn (string $id, string $label, string $path, string $plugin, bool $default = FALSE, bool $status = TRUE, int $weight = 0): array => [
      'id' => $id,
      'label' => $label,
      'path' => $path,
      'status' => $status,
      'weight' => $weight,
      'plugin' => $plugin,
      'provider' => 'core',
      'rankings' => [],
      'default' => $default,
    ];
    $block = static fn (string $id, string $theme, string $region, int $weight, ?string $page, bool $status = TRUE): array => [
      'id' => $id,
      'theme' => $theme,
      'region' => $region,
      'weight' => $weight,
      'status' => $status,
      'page' => $page,
      'label' => 'Search',
      'label_display' => '0',
      'visibility' => [],
    ];
    $role = static fn (string $label, bool $search, bool $content = TRUE, bool $admin = FALSE, bool $advanced = FALSE): array => [
      'label' => $label,
      'admin' => $admin,
      'search' => $search,
      'content' => $content,
      'advanced' => $advanced,
    ];
    $arguments = [
      'pages' => [
        'node_search' => $page('node_search', 'Content', 'node', 'node_search', TRUE, TRUE, -10),
        'user_search' => $page('user_search', 'Users', 'user', 'user_search'),
        'help_search' => $page('help_search', 'Help', 'help', 'help_search'),
      ],
      'blocks' => [
        'acme_theme_search' => $block('acme_theme_search', 'acme_theme', 'header', -5, NULL),
        'northwind_theme_search' => $block('northwind_theme_search', 'northwind_theme', 'sidebar', 3, 'node_search'),
        'claro_help_search' => $block('claro_help_search', 'claro', 'help', -4, 'help_search'),
        'acme_theme_old_search' => $block('acme_theme_old_search', 'acme_theme', 'footer', 9, NULL, FALSE),
      ],
      'bundles' => [
        'article' => [
          'id' => 'article',
          'label' => 'Article',
          'translatable' => FALSE,
          'display' => 'default',
          'fields' => ['Title', 'Body'],
          'published' => 40,
        ],
        'page' => [
          'id' => 'page',
          'label' => 'Basic page',
          'translatable' => FALSE,
          'display' => 'search_index',
          'fields' => ['Title', 'Body'],
          'published' => 2,
        ],
      ],
      'roles' => [
        'anonymous' => $role('Anonymous user', TRUE),
        'authenticated' => $role('Authenticated user', TRUE),
        'administrator' => $role('Administrator', FALSE, FALSE, TRUE),
      ],
      'settings' => [
        'minimum_word_size' => 3,
        'overlap_cjk' => TRUE,
        'tag_weights' => ['h1' => 25, 'h2' => 18, 'b' => 3],
        'and_or_limit' => 7,
        'logging' => FALSE,
        'cron_limit' => 100,
      ],
    ];
    // The theme compatibility module is already installed unless a test says
    // otherwise, so step lists stay about the switch itself.
    $arguments['themeCompat'] = ['installed' => TRUE, 'available' => TRUE];
    return new SiteAnalysis(...array_replace($arguments, $overrides));
  }

  /**
   * Returns the codes of a plan's notices, optionally of one severity.
   *
   * @return list<string>
   *   The codes.
   */
  protected function codes(Plan $plan, ?Severity $severity = NULL): array {
    $notices = $severity === NULL ? $plan->notices() : $plan->noticesOf($severity);
    return array_map(static fn (Notice $notice): string => $notice->code, $notices);
  }

  /**
   * A typical site switches its content page and leaves the rest alone.
   */
  public function testTypicalSite(): void {
    $plan = $this->builder->build($this->site(), new PlanOptions());
    $this->assertFalse($plan->isBlocked(), implode(', ', $this->codes($plan, Severity::Error)));

    $this->assertSame(Plan::DECISION_MIGRATE, $plan->pages['node_search']['decision']);
    $this->assertSame('site_search_node_search', $plan->pages['node_search']['view']);
    $this->assertSame(['search/node', 'search'], $plan->pages['node_search']['paths']);
    $this->assertSame(Plan::DECISION_SKIP, $plan->pages['user_search']['decision']);
    $this->assertSame(Plan::DECISION_SKIP, $plan->pages['help_search']['decision']);
    // Enabled pages first, by weight: content (-10), then help and users.
    $this->assertSame(['node_search', 'help_search', 'user_search'], array_keys($plan->pages));

    // Blocks in every theme that submit to the content page are replaced in
    // place; the help block is left alone, a disabled block stays disabled.
    $this->assertSame('acme_theme_search_search_api', $plan->blocks['acme_theme_search']['replacement']);
    $this->assertSame('northwind_theme_search_search_api', $plan->blocks['northwind_theme_search']['replacement']);
    $this->assertSame(Plan::DECISION_KEEP, $plan->blocks['claro_help_search']['decision']);
    $this->assertSame(Plan::DECISION_REPLACE, $plan->blocks['acme_theme_old_search']['decision']);

    $operations = array_map(static fn (PlanStep $step): string => $step->operation . ':' . $step->target, $plan->steps);
    $this->assertSame([
      'create_server:site_search',
      'create_index:site_search_content',
      'create_view:site_search_node_search',
      'place_block:acme_theme_old_search_search_api',
      'place_block:acme_theme_search_search_api',
      'place_block:northwind_theme_search_search_api',
      'index_items:site_search_content',
    ], $operations);
    // The disabled block is placed but neither it nor its core block is
    // toggled at cutover.
    $cutover = array_map(static fn (PlanStep $step): string => $step->operation . ':' . $step->target, $plan->cutoverSteps);
    $this->assertSame([
      'enable_view_page:site_search_node_search',
      'enable_block:acme_theme_search_search_api',
      'disable_block:acme_theme_search',
      'enable_block:northwind_theme_search_search_api',
      'disable_block:northwind_theme_search',
      'disable_page:node_search',
    ], $cutover);

    $this->assertContains('page_unsupported', $this->codes($plan, Severity::Warning));
    $this->assertSame(['type' => 'perm', 'perm' => 'access content', 'roles' => []], $plan->access);
    $this->assertSame(['published_nodes' => 42, 'languages' => 1, 'core_index' => NULL], $plan->stats);
  }

  /**
   * The index carries core's settings over.
   */
  public function testIndexDefinition(): void {
    $plan = $this->builder->build($this->site(), new PlanOptions());
    $values = $plan->index['values'];
    $this->assertSame('site_search', $values['server']);
    $this->assertSame(100, $values['options']['cron_limit']);
    $this->assertSame('3', $values['processor_settings']['tokenizer']['minimum_word_size']);
    $this->assertSame(1, $values['processor_settings']['tokenizer']['overlap_cjk']);
    // h1 25 -> 5.0, h2 18 -> 3.0 (3.83 snapped), b 3 -> 1.3 (1.33 snapped).
    $this->assertSame(['b' => 1.3, 'h1' => 5.0, 'h2' => 3.0], $values['processor_settings']['html_filter']['tags']);
    $this->assertSame(5.0, $values['field_settings']['title']['boost']);
    $view_mode = $values['field_settings']['rendered_item']['configuration']['view_mode'];
    $this->assertSame(['entity:node' => [':default' => 'search_index']], $view_mode);
    $this->assertArrayNotHasKey('number_field_boost', $values['processor_settings']);
    $this->assertArrayNotHasKey('stopwords', $values['processor_settings'], 'Core has no stop words, so neither does the switch.');
    $this->assertSame(3, $plan->server['values']['backend_config']['min_chars']);
  }

  /**
   * Rankings with an equivalent become boosts; the rest are reported.
   */
  public function testRankings(): void {
    $site = $this->site();
    $pages = $site->pages;
    $pages['node_search']['rankings'] = [
      'relevance' => 5,
      'sticky' => 4,
      'promote' => 0,
      'recent' => 2,
      'comments' => 1,
    ];
    $pages['node_search_2'] = [
      'id' => 'node_search_2',
      'label' => 'Acme catalogue',
      'path' => 'catalogue',
      'plugin' => 'node_search',
      'rankings' => ['sticky' => 9],
    ] + $pages['node_search'];
    $pages['node_search_2']['default'] = FALSE;
    $plan = $this->builder->build($this->site(['pages' => $pages]), new PlanOptions());

    $boost = $plan->index['values']['processor_settings']['number_field_boost']['boosts'];
    $this->assertSame(['sticky' => ['boost_factor' => 3.0, 'aggregation' => 'max']], $boost);
    $this->assertSame('integer', $plan->index['values']['field_settings']['sticky']['type']);
    $this->assertArrayNotHasKey('promote', $plan->index['values']['field_settings']);
    $warnings = $this->codes($plan, Severity::Warning);
    $this->assertCount(2, array_keys($warnings, 'ranking_unmapped', TRUE), 'recent and comments');
    $this->assertContains('rankings_differ', $warnings);
    $this->assertSame('site_search_node_search_2', $plan->pages['node_search_2']['view']);
    $this->assertSame(['search/catalogue'], $plan->pages['node_search_2']['paths']);
  }

  /**
   * Google-backed pages are switched only when asked, and say what changes.
   */
  public function testGooglePages(): void {
    $site = $this->site();
    $pages = $site->pages;
    $google = [
      'plugin' => 'google_json_api_search',
      'provider' => 'google_json_api',
      'default' => FALSE,
      'weight' => 3,
    ];
    $content = $pages['node_search'];
    $pages['acme_google'] = ['id' => 'acme_google', 'label' => 'Acme web', 'path' => 'web'] + $google + $content;
    $cse = ['id' => 'acme_cse', 'label' => 'Acme CSE', 'path' => 'cse', 'plugin' => 'google_cse_search'];
    $pages['acme_cse'] = $cse + $pages['acme_google'];
    $site = $this->site(['pages' => $pages]);

    $plan = $this->builder->build($site, new PlanOptions());
    $this->assertSame(Plan::DECISION_SKIP, $plan->pages['acme_google']['decision']);
    $this->assertSame(Plan::DECISION_SKIP, $plan->pages['acme_cse']['decision']);
    $this->assertContains('google_json_api', $this->codes($plan, Severity::Warning));
    $this->assertContains('google_cse', $this->codes($plan, Severity::Info));
    $this->assertStringContainsString('1 January 2027', $plan->pages['acme_google']['reason']);

    $plan = $this->builder->build($site, new PlanOptions(pages: ['acme_google', 'node_search']));
    $this->assertFalse($plan->isBlocked());
    $this->assertSame(Plan::DECISION_MIGRATE, $plan->pages['acme_google']['decision']);
    $this->assertSame(['search/web'], $plan->pages['acme_google']['paths']);
    $this->assertContains('google_source_replaced', $this->codes($plan, Severity::Warning));
    // Rankings come from content pages only; Google pages have none.
    $this->assertNotContains('rankings_differ', $this->codes($plan));
    $this->assertTrue(PlanBuilder::isSwitchable('google_cse_search'));
    $this->assertFalse(PlanBuilder::isSwitchable('user_search'));
  }

  /**
   * Each refusal names the problem and blocks the plan.
   *
   * @param array<string, mixed> $overrides
   *   Site overrides.
   * @param array<string, mixed> $options
   *   Plan option values.
   * @param string $code
   *   The expected error code.
   */
  #[DataProvider('refusals')]
  public function testRefusals(array $overrides, array $options, string $code): void {
    $plan = $this->builder->build($this->site($overrides), PlanOptions::fromValues($options));
    $this->assertTrue($plan->isBlocked());
    $this->assertContains($code, $this->codes($plan, Severity::Error));
  }

  /**
   * Data for testRefusals().
   *
   * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}>
   *   Cases.
   */
  public static function refusals(): array {
    return [
      'search not installed' => [
        ['searchInstalled' => FALSE, 'pages' => [], 'blocks' => []],
        [],
        'search_not_installed',
      ],
      'node not installed' => [['nodeInstalled' => FALSE], [], 'node_not_installed'],
      'unknown page' => [[], ['pages' => 'acme_search'], 'page_unknown'],
      'user page requested' => [[], ['pages' => 'node_search,user_search'], 'page_not_migratable'],
      'nothing selected' => [[], ['pages' => []], 'nothing_to_migrate'],
      'path taken' => [['pathConflicts' => ['/search/node' => ['route acme.finder']]], [], 'path_conflict'],
      'no database backend' => [
        ['databaseBackend' => ['installed' => FALSE, 'installable' => FALSE]],
        [],
        'no_database_backend',
      ],
      'unknown server' => [[], ['server' => 'northwind_solr'], 'server_unknown'],
      'disabled server' => [
        [
          'servers' => [
            'acme_solr' => [
              'id' => 'acme_solr',
              'label' => 'Acme Solr',
              'backend' => 'search_api_solr',
              'status' => FALSE,
            ],
          ],
        ],
        ['server' => 'acme_solr'],
        'server_disabled',
      ],
      'unreachable server' => [
        [
          'servers' => [
            'acme_solr' => [
              'id' => 'acme_solr',
              'label' => 'Acme Solr',
              'backend' => 'search_api_solr',
              'status' => TRUE,
            ],
          ],
          'checkedServer' => ['id' => 'acme_solr', 'available' => FALSE, 'discouraged' => []],
        ],
        ['server' => 'acme_solr'],
        'server_unavailable',
      ],
    ];
  }

  /**
   * An existing, reachable server is reused and its advice is followed.
   */
  public function testReusedServer(): void {
    $plan = $this->builder->build($this->site([
      'servers' => [
        'acme_solr' => ['id' => 'acme_solr', 'label' => 'Acme Solr', 'backend' => 'search_api_solr', 'status' => TRUE],
      ],
      'checkedServer' => [
        'id' => 'acme_solr',
        'available' => TRUE,
        'discouraged' => ['ignorecase', 'tokenizer', 'transliteration'],
      ],
    ]), new PlanOptions(server: 'acme_solr'));
    $this->assertFalse($plan->isBlocked());
    $this->assertSame('reuse', $plan->server['mode']);
    $this->assertSame([], $plan->server['values']);
    $this->assertSame(PlanStep::REUSE_SERVER, $plan->steps[0]->operation);
    $processors = array_keys($plan->index['values']['processor_settings']);
    $this->assertNotContains('tokenizer', $processors);
    $this->assertNotContains('ignorecase', $processors);
    $this->assertContains('html_filter', $processors);
    $this->assertSame('acme_solr', $plan->index['values']['server']);
  }

  /**
   * The database backend is installed by the plan when it is missing.
   */
  public function testDatabaseBackendIsInstalledWhenMissing(): void {
    $plan = $this->builder->build($this->site(['databaseBackend' => ['installed' => FALSE, 'installable' => TRUE]]), new PlanOptions());
    $this->assertSame('search_api_db', $plan->server['install_module']);
    $this->assertSame(PlanStep::INSTALL_MODULE, $plan->steps[0]->operation);
  }

  /**
   * Who may search decides the view's access.
   */
  public function testAccessByRole(): void {
    $site = $this->site();
    $roles = $site->roles;
    // Visitors may read content but not search it today.
    $roles['anonymous']['search'] = FALSE;
    $roles['authenticated']['advanced'] = TRUE;
    $plan = $this->builder->build($this->site(['roles' => $roles]), new PlanOptions());
    $this->assertSame(['type' => 'role', 'perm' => '', 'roles' => ['administrator', 'authenticated']], $plan->access);
    $this->assertContains('access_by_role', $this->codes($plan, Severity::Info));
    $this->assertContains('advanced_search_dropped', $this->codes($plan, Severity::Warning));

    $roles['authenticated']['search'] = FALSE;
    $roles['administrator']['admin'] = FALSE;
    $plan = $this->builder->build($this->site(['roles' => $roles]), new PlanOptions());
    $this->assertContains('nobody_can_search', $this->codes($plan, Severity::Warning));
  }

  /**
   * A role's permissions add up with the authenticated role's, as in core.
   *
   * Core lets anyone search who holds both permissions through any of their
   * roles. Here "access content" comes from the authenticated role and
   * "search content" from the member role alone, so members search today
   * and must keep searching, while other signed-in users must not start.
   */
  public function testAccessAddsUpAuthenticatedPermissions(): void {
    $role = static fn (string $label, bool $search, bool $content): array => [
      'label' => $label,
      'admin' => FALSE,
      'search' => $search,
      'content' => $content,
      'advanced' => FALSE,
    ];
    $plan = $this->builder->build($this->site([
      'roles' => [
        'anonymous' => $role('Anonymous user', FALSE, FALSE),
        'authenticated' => $role('Authenticated user', FALSE, TRUE),
        'member' => $role('Acme member', TRUE, FALSE),
      ],
    ]), new PlanOptions());
    $this->assertSame(['type' => 'role', 'perm' => '', 'roles' => ['member']], $plan->access);
    $this->assertNotContains('nobody_can_search', $this->codes($plan, Severity::Warning));

    // The other way round: "search content" for every signed-in user,
    // "access content" for members only. Again only members may search.
    $plan = $this->builder->build($this->site([
      'roles' => [
        'anonymous' => $role('Anonymous user', FALSE, FALSE),
        'authenticated' => $role('Authenticated user', TRUE, FALSE),
        'member' => $role('Acme member', FALSE, TRUE),
      ],
    ]), new PlanOptions());
    $this->assertSame(['type' => 'perm', 'perm' => 'access content', 'roles' => []], $plan->access);
  }

  /**
   * IDs never collide with existing configuration.
   */
  public function testIdsAvoidCollisions(): void {
    $plan = $this->builder->build($this->site([
      'existingIds' => [
        'server' => ['site_search'],
        'index' => ['site_search_content', 'site_search_content_2'],
        'view' => ['site_search_node_search'],
        'block' => ['acme_theme_search_search_api'],
      ],
    ]), new PlanOptions());
    $this->assertSame('site_search_2', $plan->server['id']);
    $this->assertSame('site_search_content_3', $plan->index['id']);
    $this->assertSame('site_search_2', $plan->index['values']['server']);
    $this->assertSame('site_search_node_search_2', $plan->pages['node_search']['view']);
    $this->assertSame('acme_theme_search_search_api_2', $plan->blocks['acme_theme_search']['replacement']);
  }

  /**
   * Paths, layouts and languages each produce their notice.
   */
  public function testSiteNotices(): void {
    $plan = $this->builder->build($this->site([
      'pathConflicts' => ['/search' => ['view acme_landing']],
      'layoutPlacements' => [
        ['display' => 'node.article.full', 'page' => NULL],
        ['display' => 'node.page.full', 'page' => 'help_search'],
      ],
      'languages' => ['en' => 'English', 'de' => 'German', 'ja' => 'Japanese'],
      'coreIndex' => ['total' => 42, 'remaining' => 7],
      'themeStyling' => [
        'acme_theme' => ['acme_theme/templates/block--search-form-block.html.twig'],
        'claro' => ['claro/templates/form--search-block-form.html.twig'],
      ],
      'settings' => [
        'minimum_word_size' => 2,
        'overlap_cjk' => FALSE,
        'tag_weights' => [],
        'and_or_limit' => 7,
        'logging' => TRUE,
        'cron_limit' => 20,
      ],
    ]), new PlanOptions(language: PlanOptions::LANGUAGE_CURRENT));
    $this->assertFalse($plan->isBlocked());
    $this->assertSame(['search/node'], $plan->pages['node_search']['paths']);
    $warnings = $this->codes($plan, Severity::Warning);
    $this->assertContains('search_root_conflict', $warnings);
    $this->assertContains('core_index_incomplete', $warnings);
    // Only a theme whose search block is replaced is warned about.
    $themes = array_values(array_map(static fn (Notice $notice): string => $notice->subject, array_filter($plan->notices(), static fn (Notice $notice): bool => $notice->code === 'theme_styles_search_block')));
    $this->assertSame(['acme_theme'], $themes);
    // Only the layout block that submits to the switched page is flagged.
    $this->assertCount(1, array_keys($warnings, 'layout_builder_block', TRUE));
    $info = $this->codes($plan, Severity::Info);
    $this->assertContains('multilingual', $info);
    $this->assertContains('config_translation', $info);
    $this->assertContains('search_logging', $info);
    $this->assertSame(0, $plan->index['values']['processor_settings']['tokenizer']['overlap_cjk']);
    $this->assertSame(2, $plan->pages['node_search']['min_length']);
  }

  /**
   * The fingerprint changes with decisions, and only with decisions.
   */
  public function testFingerprint(): void {
    $site = $this->site();
    $a = $this->builder->build($site, new PlanOptions());
    $b = $this->builder->build($site, new PlanOptions(pages: ['node_search']));
    $this->assertSame($a->fingerprint(), $b->fingerprint(), 'Every enabled page and an explicit list of it are the same plan.');
    $this->assertSame(64, strlen($a->fingerprint()));

    $blocks = $site->blocks;
    $blocks['acme_theme_search']['weight'] = 6;
    $c = $this->builder->build($this->site(['blocks' => $blocks]), new PlanOptions());
    $this->assertNotSame($a->fingerprint(), $c->fingerprint(), 'Moving a block changes the plan.');

    $bundles = $site->bundles;
    $bundles['article']['published'] = 4000;
    $d = $this->builder->build($this->site(['bundles' => $bundles]), new PlanOptions());
    $this->assertSame($a->fingerprint(), $d->fingerprint(), 'New content does not change the plan.');

    // New content also leaves core's own index behind until cron runs; the
    // finding is shown, but it does not change the plan either.
    $indexed = $this->builder->build($this->site(['coreIndex' => ['total' => 40, 'remaining' => 0]]), new PlanOptions());
    $behind = $this->builder->build($this->site(['coreIndex' => ['total' => 41, 'remaining' => 1]]), new PlanOptions());
    $this->assertNotContains('core_index_incomplete', $this->codes($indexed, Severity::Warning));
    $this->assertContains('core_index_incomplete', $this->codes($behind, Severity::Warning));
    $this->assertSame($indexed->fingerprint(), $behind->fingerprint(), 'Core indexing progress does not change the plan.');
    $this->assertSame($a->fingerprint(), $indexed->fingerprint());

    $e = $this->builder->build($site, new PlanOptions(searchRoot: FALSE));
    $this->assertNotSame($a->fingerprint(), $e->fingerprint());
  }

  /**
   * The same plan has the same fingerprint in every interface language.
   */
  public function testFingerprintIsTheSameInEveryLanguage(): void {
    $english = $this->builder->build($this->site(), new PlanOptions())->fingerprint();

    // A reader with a German interface: messages, reasons and labels come
    // out in German, and so do config overrides of page and block labels.
    $german = new class implements TranslationInterface {

      /**
       * {@inheritdoc}
       */
      public function translate($string, array $args = [], array $options = []) {
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        return new TranslatableMarkup($string, $args, $options, $this);
      }

      /**
       * {@inheritdoc}
       */
      public function translateString(TranslatableMarkup $translated_string) {
        // Text written into configuration names its language; only the
        // reader's own texts are translated.
        $langcode = $translated_string->getOptions()['langcode'] ?? 'de';
        return $langcode === 'de' ? 'DE: ' . $translated_string->getUntranslatedString() : $translated_string->getUntranslatedString();
      }

      /**
       * {@inheritdoc}
       */
      public function formatPlural($count, $singular, $plural, array $args = [], array $options = []) {
        return new PluralTranslatableMarkup($count, $singular, $plural, $args, $options, $this);
      }

      /**
       * Picks the singular or the plural form; Drupal 12 adds this method.
       */
      public function selectPluralForm(int|float $count, string $string, ?string $langcode = NULL): string {
        $forms = explode(PoItem::DELIMITER, $string);
        return $count == 1 || count($forms) === 1 ? $forms[0] : $forms[1];
      }

    };
    $builder = new PlanBuilder();
    $builder->setStringTranslation($german);
    $site = $this->site();
    $pages = $site->pages;
    foreach ($pages as $id => $page) {
      $pages[$id]['label'] = 'DE: ' . $page['label'];
    }
    $blocks = $site->blocks;
    foreach ($blocks as $id => $block) {
      $blocks[$id]['label'] = 'DE: ' . $block['label'];
    }
    $plan = $builder->build($this->site(['pages' => $pages, 'blocks' => $blocks]), new PlanOptions());
    $this->assertStringStartsWith('DE: ', $plan->pages['help_search']['reason']);
    $this->assertSame($english, $plan->fingerprint());
  }

  /**
   * A database backend that is present but incompatible is named as such.
   */
  public function testIncompatibleDatabaseBackend(): void {
    $backend = ['installed' => FALSE, 'installable' => FALSE, 'present' => TRUE];
    $plan = $this->builder->build($this->site(['databaseBackend' => $backend]), new PlanOptions());
    $this->assertTrue($plan->isBlocked());
    $this->assertStringContainsString('does not support this version of Drupal', $this->message($plan, 'no_database_backend'));

    $backend['present'] = FALSE;
    $plan = $this->builder->build($this->site(['databaseBackend' => $backend]), new PlanOptions());
    $this->assertStringContainsString('is not available on this site', $this->message($plan, 'no_database_backend'));
  }

  /**
   * Without /search, the plan says where /search goes after cutover.
   */
  public function testSearchRootRedirect(): void {
    $plan = $this->builder->build($this->site(), new PlanOptions(searchRoot: FALSE));
    $this->assertSame(['search/node'], $plan->pages['node_search']['paths']);
    $this->assertStringContainsString('/search keeps redirecting to /search/node', $this->message($plan, 'search_root_redirect'));
    $this->assertNotContains('search_root_redirect', $this->codes($this->builder->build($this->site(), new PlanOptions()), Severity::Info));
  }

  /**
   * Menu links and templates that use a page's route name are flagged.
   */
  public function testRouteReferences(): void {
    $plan = $this->builder->build($this->site([
      'routeReferences' => [
        'node_search' => [
          'menu link Search in the main menu',
          'template or theme file themes/custom/acme_theme/templates/page.html.twig',
        ],
        'user_search' => ['menu link People in the main menu'],
      ],
    ]), new PlanOptions());
    $notices = array_values(array_filter($plan->notices(), static fn (Notice $notice): bool => $notice->code === 'route_references'));
    // Only the switched page's route goes away.
    $this->assertCount(1, $notices);
    $this->assertSame('node_search', $notices[0]->subject);
    $this->assertSame(Severity::Warning, $notices[0]->severity);
    $this->assertStringContainsString('search.view_node_search', (string) $notices[0]->message);
    $this->assertStringContainsString('acme_theme/templates/page.html.twig', (string) $notices[0]->message);
  }

  /**
   * The theme compatibility module is installed by the plan when needed.
   */
  public function testThemeModule(): void {
    $installs = static function (Plan $plan): array {
      $steps = array_filter($plan->steps, static fn (PlanStep $step): bool => $step->operation === PlanStep::INSTALL_MODULE);
      return array_values(array_map(static fn (PlanStep $step): string => $step->target, $steps));
    };
    $plan = $this->builder->build($this->site(['themeCompat' => ['installed' => FALSE, 'available' => TRUE]]), new PlanOptions());
    $this->assertSame([PlanBuilder::THEME_MODULE], $installs($plan));
    $plan = $this->builder->build($this->site(['themeCompat' => ['installed' => TRUE, 'available' => TRUE]]), new PlanOptions());
    $this->assertSame([], $installs($plan));
    $plan = $this->builder->build($this->site(['themeCompat' => ['installed' => FALSE, 'available' => FALSE]]), new PlanOptions());
    $this->assertSame([], $installs($plan));
    $this->assertContains('theme_module_missing', $this->codes($plan, Severity::Warning));
  }

  /**
   * Returns the message of the one finding with a code.
   */
  protected function message(Plan $plan, string $code): string {
    $found = array_values(array_filter($plan->notices(), static fn (Notice $notice): bool => $notice->code === $code));
    $this->assertCount(1, $found, $code);
    return (string) $found[0]->message;
  }

  /**
   * Core tag weights map onto Search API boosts, keeping their order.
   *
   * @param array<string, int> $weights
   *   Core weights.
   * @param array<string, float> $expected
   *   Search API boosts.
   */
  #[DataProvider('tagWeights')]
  public function testTagBoosts(array $weights, array $expected): void {
    $this->assertSame($expected, PlanBuilder::tagBoosts($weights));
  }

  /**
   * Data for testTagBoosts().
   *
   * @return array<string, array{0: array<string, int>, 1: array<string, float>}>
   *   Cases.
   */
  public static function tagWeights(): array {
    return [
      "core's defaults" => [
        [
          'h1' => 25,
          'h2' => 18,
          'h3' => 15,
          'h4' => 14,
          'h5' => 9,
          'h6' => 6,
          'u' => 3,
          'b' => 3,
          'i' => 3,
          'strong' => 3,
          'em' => 3,
          'a' => 10,
        ],
        [
          'a' => 2.0,
          'b' => 1.3,
          'em' => 1.3,
          'h1' => 5.0,
          'h2' => 3.0,
          'h3' => 3.0,
          'h4' => 3.0,
          'h5' => 2.0,
          'h6' => 2.0,
          'i' => 1.3,
          'strong' => 1.3,
          'u' => 1.3,
        ],
      ],
      'weight 1 is plain text and is left out' => [['span' => 1, 'h1' => 121], ['h1' => 21.0]],
      'weight 0 lowers the score' => [['small' => 0], ['small' => 0.8]],
      'nothing' => [[], []],
    ];
  }

  /**
   * Boosts snap to Search API's factors, preferring the lower on a tie.
   */
  public function testSnapAndRankingBoost(): void {
    $this->assertSame(2.0, PlanBuilder::snapBoost(2.5));
    $this->assertSame(21.0, PlanBuilder::snapBoost(400.0));
    $this->assertSame(0.0, PlanBuilder::snapBoost(-3.0));
    $this->assertSame(1.5, PlanBuilder::rankingBoost(1));
    $this->assertSame(3.0, PlanBuilder::rankingBoost(4));
    $this->assertSame(5.0, PlanBuilder::rankingBoost(10));
    $this->assertSame(5.0, PlanBuilder::rankingBoost(99));
    $this->assertSame(1.0, PlanBuilder::rankingBoost(-2));
  }

  /**
   * IDs are machine names, unique and within the length limit.
   */
  public function testAllocateId(): void {
    $this->assertSame('site_search', PlanBuilder::allocateId('site_search', [], 50));
    $this->assertSame('acme_nw_search', PlanBuilder::allocateId('Acme-NW Search!', [], 50));
    $this->assertSame('site_search_3', PlanBuilder::allocateId('site_search', ['site_search', 'site_search_2'], 50));
    $long = str_repeat('a', 60);
    $this->assertSame(str_repeat('a', 50), PlanBuilder::allocateId($long, [], 50));
    $this->assertSame(str_repeat('a', 48) . '_2', PlanBuilder::allocateId($long, [str_repeat('a', 50)], 50));
  }

}
