<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_switch\Analysis\SiteAnalysis;

/**
 * Turns a site analysis and the operator's options into a plan.
 *
 * Pure logic: everything it needs is in the analysis, so every rule here is
 * covered by unit tests against made-up sites. Live lookups belong in
 * SiteAnalyzer; side effects belong in SwitchApplier.
 */
class PlanBuilder {

  use StringTranslationTrait;

  /**
   * Core's content search plugin ID: switched by default.
   */
  public const NODE_PLUGIN = 'node_search';

  /**
   * Google-backed search page plugins: switched only when selected.
   *
   * Pages of the google_json_api module call Google's Custom Search JSON API,
   * which Google shuts down on 1 January 2027; google_cse pages embed
   * Programmable Search, whose "search the entire web" option ends the same
   * day. Switching either replaces Google's results with the site's own
   * content, which changes what is found, so the operator has to ask for it.
   */
  public const GOOGLE_PLUGINS = ['google_cse_search', 'google_json_api_search'];

  /**
   * Search API boost factors offered in its UI, used to snap mapped boosts.
   */
  public const BOOST_FACTORS = [
    0.0, 0.1, 0.2, 0.3, 0.5, 0.6, 0.7, 0.8, 0.9, 1.0, 1.1,
    1.2, 1.3, 1.4, 1.5, 2.0, 3.0, 5.0, 8.0, 13.0, 21.0,
  ];

  /**
   * The submodule that presents the new views to themes as core Search.
   *
   * It stays useful after the switch (and after this module is uninstalled):
   * it gives the replacement form blocks core's search block template
   * suggestions and form treatment, and puts the "Search results" heading
   * after the form as core does.
   */
  public const THEME_MODULE = 'search_api_switch_theme';

  /**
   * Longest ID Search API's machine-name widgets accept.
   */
  protected const MAX_ID_LENGTH = 50;

  /**
   * Builds the plan.
   */
  public function build(SiteAnalysis $analysis, PlanOptions $options): Plan {
    $notices = [];
    $langcode = $analysis->defaultLangcode;

    if (!$analysis->searchInstalled) {
      $notices[] = new Notice(Severity::Error, 'search_not_installed', $this->t('The Search module is not installed, so there is nothing to switch.'));
    }
    if (!$analysis->nodeInstalled) {
      $notices[] = new Notice(Severity::Error, 'node_not_installed', $this->t('The Node module is not installed. Only content search pages can be switched to Search API.'));
    }

    $pages = $this->planPages($analysis, $options, $notices);
    $server = $this->planServer($analysis, $options, $notices);
    $access = $this->planAccess($analysis, $notices);
    $rankings = $this->planRankings($pages, $analysis, $notices);
    $index = $this->planIndex($analysis, $server, $rankings);
    $blocks = $this->planBlocks($analysis, $pages, $notices);
    $this->addGeneralNotices($analysis, $options, $pages, $notices);

    $steps = [];
    if ($server['install_module'] !== '') {
      $steps[] = new PlanStep(PlanStep::INSTALL_MODULE, $server['install_module'], $this->t('Install the Search API Database Search module (search_api_db) for the database backend.'));
    }
    $migrating = array_filter($pages, static fn (array $page): bool => $page['decision'] === Plan::DECISION_MIGRATE) !== [];
    if ($migrating && !$analysis->themeCompat['installed']) {
      if ($analysis->themeCompat['available']) {
        $steps[] = new PlanStep(PlanStep::INSTALL_MODULE, self::THEME_MODULE, $this->t('Install Search API Switch theme compatibility (search_api_switch_theme), so themes render the new search forms, the results page (its title, the results list and each result) and the form above the results as they rendered core Search. It can stay installed after the switch, also after core Search is uninstalled.'));
      }
      else {
        $notices[] = new Notice(Severity::Warning, 'theme_module_missing', $this->t('The Search API Switch theme compatibility module is missing from the code base, so themes will render the new search forms as plain Views exposed forms. Restore the complete Search API Switch package.'));
      }
    }
    if ($server['mode'] === 'create') {
      $steps[] = new PlanStep(PlanStep::CREATE_SERVER, $server['id'], $this->t('Create the Search API server %label (%id) on the site database.', [
        '%label' => $server['label'],
        '%id' => $server['id'],
      ]), ['backend' => $server['backend']]);
    }
    elseif ($server['id'] !== '') {
      $steps[] = new PlanStep(PlanStep::REUSE_SERVER, $server['id'], $this->t('Use the existing Search API server %label (%id). It is not changed and is never deleted by a rollback.', [
        '%label' => $server['label'],
        '%id' => $server['id'],
      ]), ['backend' => $server['backend']]);
    }
    $steps[] = new PlanStep(PlanStep::CREATE_INDEX, $index['id'], $this->t('Create the content index %label (%id) with @count fields.', [
      '%label' => $index['label'],
      '%id' => $index['id'],
      '@count' => count($index['values']['field_settings']),
    ]), [
      'fields' => array_keys($index['values']['field_settings']),
      'processors' => array_keys($index['values']['processor_settings']),
    ]);
    $cutover = [];
    foreach ($pages as $page) {
      if ($page['decision'] !== Plan::DECISION_MIGRATE) {
        continue;
      }
      $steps[] = new PlanStep(PlanStep::CREATE_VIEW, $page['view'], $this->t('Create the view %view for the %label search page, answering on @paths with the keys query parameter. Its page stays disabled until cutover.', [
        '%view' => $page['view'],
        '%label' => $page['label'],
        '@paths' => implode(', ', array_map(static fn (string $path): string => '/' . $path, $page['paths'])),
      ]), ['paths' => $page['paths']]);
      $cutover[] = new PlanStep(PlanStep::ENABLE_VIEW_PAGE, $page['view'], $this->t('Enable the page of view %view so it answers on @paths.', [
        '%view' => $page['view'],
        '@paths' => implode(', ', array_map(static fn (string $path): string => '/' . $path, $page['paths'])),
      ]), ['paths' => $page['paths']]);
    }
    foreach ($blocks as $block) {
      if ($block['decision'] !== Plan::DECISION_REPLACE) {
        continue;
      }
      $steps[] = new PlanStep(PlanStep::PLACE_BLOCK, $block['replacement'], $this->t('Place block %new in the %region region of the %theme theme at weight @weight, disabled until cutover, to replace %old.', [
        '%new' => $block['replacement'],
        '%region' => $block['region'],
        '%theme' => $block['theme'],
        '@weight' => $block['weight'],
        '%old' => $block['id'],
      ]), ['theme' => $block['theme'], 'region' => $block['region'], 'weight' => $block['weight']]);
      if ($block['status']) {
        $cutover[] = new PlanStep(PlanStep::ENABLE_BLOCK, $block['replacement'], $this->t('Enable block %block.', ['%block' => $block['replacement']]));
        $cutover[] = new PlanStep(PlanStep::DISABLE_BLOCK, $block['id'], $this->t('Disable the core search block %block.', ['%block' => $block['id']]));
      }
    }
    foreach ($pages as $page) {
      if ($page['decision'] === Plan::DECISION_MIGRATE && $page['status']) {
        $cutover[] = new PlanStep(PlanStep::DISABLE_PAGE, $page['id'], $this->t('Disable the core search page %label.', ['%label' => $page['label']]));
      }
    }
    $steps[] = new PlanStep(PlanStep::INDEX_ITEMS, $index['id'], $this->t('Index all content in batches. Search API also keeps the index current from then on.'));

    $published = array_sum(array_map(static fn (array $bundle): int => $bundle['published'], $analysis->bundles));
    $stats = [
      'published_nodes' => $published,
      'languages' => count($analysis->languages),
      'core_index' => $analysis->coreIndex,
    ];

    return new Plan(
      options: $options,
      pages: $pages,
      blocks: $blocks,
      server: $server,
      index: $index,
      access: $access,
      steps: $steps,
      cutoverSteps: $cutover,
      defaultLangcode: $langcode,
      stats: $stats,
      notices: $notices,
    );
  }

  /**
   * Decides what happens to each core search page.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The options.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return array<string, array{id: string, label: string, path: string, plugin: string, status: bool, decision: string, reason: string, view: string, paths: list<string>, default: bool, min_length: int}>
   *   Page plans keyed by page ID.
   */
  protected function planPages(SiteAnalysis $analysis, PlanOptions $options, array &$notices): array {
    $pages = $analysis->pages;
    // Enabled pages first, then by weight and label, as core lists them.
    uasort($pages, static fn (array $a, array $b): int => self::pageSortKey($a) <=> self::pageSortKey($b));

    foreach ($options->pages ?? [] as $requested) {
      if (!isset($pages[$requested])) {
        $notices[] = new Notice(Severity::Error, 'page_unknown', $this->t('There is no search page with the ID %id.', ['%id' => $requested]), $requested);
      }
      elseif (!self::isSwitchable($pages[$requested]['plugin'])) {
        $notices[] = new Notice(Severity::Error, 'page_not_migratable', $this->t('Search page %label searches with the %plugin plugin; only content search pages and Google search pages can be switched.', [
          '%label' => $pages[$requested]['label'],
          '%plugin' => $pages[$requested]['plugin'],
        ]), $requested);
      }
    }

    $taken_views = $analysis->existingIds['view'];
    $plans = [];
    foreach ($pages as $id => $page) {
      $plan = [
        'id' => $id,
        'label' => $page['label'],
        'path' => $page['path'],
        'plugin' => $page['plugin'],
        'status' => $page['status'],
        'decision' => Plan::DECISION_SKIP,
        'reason' => '',
        'view' => '',
        'paths' => [],
        'default' => $page['default'],
        'min_length' => $analysis->settings['minimum_word_size'],
      ];
      if (!self::isSwitchable($page['plugin'])) {
        $plan['reason'] = $this->unsupportedReason($page, $notices);
        $plans[$id] = $plan;
        continue;
      }
      $google = in_array($page['plugin'], self::GOOGLE_PLUGINS, TRUE);
      $selected = $options->pages === NULL ? $page['status'] && !$google : in_array($id, $options->pages, TRUE);
      if (!$selected) {
        $plan['reason'] = $page['status'] ? (string) $this->t('Not selected.') : (string) $this->t('Disabled in core and not selected.');
        if ($google && $page['status']) {
          $plan['reason'] = (string) $this->googleNotice($page, FALSE, $notices);
        }
        $plans[$id] = $plan;
        continue;
      }
      if ($google) {
        $this->googleNotice($page, TRUE, $notices);
      }
      $path = 'search/' . $page['path'];
      if (!empty($analysis->pathConflicts['/' . $path])) {
        $notices[] = new Notice(Severity::Error, 'path_conflict', $this->t('The path /@path of search page %label is already used by: @what. Resolve that before switching.', [
          '@path' => $path,
          '%label' => $page['label'],
          '@what' => implode('; ', $analysis->pathConflicts['/' . $path]),
        ]), $id);
      }
      if (!$page['status']) {
        $notices[] = new Notice(Severity::Warning, 'page_disabled', $this->t('Search page %label is disabled in core. Its view will start answering on /@path at cutover.', [
          '%label' => $page['label'],
          '@path' => $path,
        ]), $id);
      }
      $view_id = self::allocateId('site_search_' . $id, $taken_views, 128);
      $taken_views[] = $view_id;
      $plan['decision'] = Plan::DECISION_MIGRATE;
      $plan['view'] = $view_id;
      $plan['paths'] = [$path];
      if ($page['default'] && $options->searchRoot) {
        if (!empty($analysis->pathConflicts['/search'])) {
          $notices[] = new Notice(Severity::Warning, 'search_root_conflict', $this->t('The path /search is used by @what, so the new search will not answer there, and the switch leaves /search alone.', ['@what' => implode('; ', $analysis->pathConflicts['/search'])]), $id);
        }
        else {
          $plan['paths'][] = 'search';
        }
      }
      elseif ($page['default']) {
        // Core redirects /search to its default page. Once that page is
        // disabled core would pick another one (often user search), so the
        // switch keeps the redirect pointing at the same path.
        $notices[] = new Notice(Severity::Info, 'search_root_redirect', $this->t('The new search will not answer on /search itself. After cutover /search keeps redirecting to /@path, as core does now, and the new view answers there.', ['@path' => $path]), $id);
      }
      if (!empty($analysis->routeReferences[$id])) {
        $notices[] = new Notice(Severity::Warning, 'route_references', $this->t('These refer to search page %label by its route name (search.view_@id), which no longer exists after cutover: @what. Menu links to it disappear and a template that builds its URL fails. Point them at the path /@path instead, which the new view answers.', [
          '%label' => $page['label'],
          '@id' => $id,
          '@what' => implode('; ', $analysis->routeReferences[$id]),
          '@path' => $path,
        ]), $id);
      }
      $plans[$id] = $plan;
    }

    $migrated = array_filter($plans, static fn (array $plan): bool => $plan['decision'] === Plan::DECISION_MIGRATE);
    if ($analysis->searchInstalled && $migrated === []) {
      $notices[] = new Notice(Severity::Error, 'nothing_to_migrate', $this->t('No content search page is selected for the switch.'));
    }
    return $plans;
  }

  /**
   * Whether the switch can move a page with this plugin to Search API.
   */
  public static function isSwitchable(string $plugin_id): bool {
    return $plugin_id === self::NODE_PLUGIN || in_array($plugin_id, self::GOOGLE_PLUGINS, TRUE);
  }

  /**
   * Explains what switching a Google-backed page means, and records it.
   *
   * @param array{id: string, label: string, plugin: string} $page
   *   The page.
   * @param bool $selected
   *   Whether the page is being switched.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The explanation.
   */
  protected function googleNotice(array $page, bool $selected, array &$notices): TranslatableMarkup {
    $args = ['%label' => $page['label']];
    if ($selected) {
      $message = $this->t("Search page %label will show this site's own published content instead of Google's results. Pages on other sites the Google engine covered, and files only Google indexed, will no longer be found.", $args);
      $notices[] = new Notice(Severity::Warning, 'google_source_replaced', $message, $page['id']);
      return $message;
    }
    if ($page['plugin'] === 'google_json_api_search') {
      $message = $this->t("Search page %label gets its results from Google's Custom Search JSON API, which Google shuts down on 1 January 2027. Select it to switch it to this site's own content index.", $args);
      $notices[] = new Notice(Severity::Warning, 'google_json_api', $message, $page['id']);
      return $message;
    }
    $message = $this->t('Search page %label shows Google Programmable Search results. Google ends "search the entire web" for these engines on 1 January 2027. Select it to switch it to this site\'s own content index instead.', $args);
    $notices[] = new Notice(Severity::Info, 'google_cse', $message, $page['id']);
    return $message;
  }

  /**
   * Explains why a search page with another plugin is left alone.
   *
   * @param array{id: string, label: string, status: bool, plugin: string, provider: string} $page
   *   The page.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   */
  protected function unsupportedReason(array $page, array &$notices): string {
    $args = ['%label' => $page['label'], '%plugin' => $page['plugin'], '%provider' => $page['provider']];
    switch ($page['plugin']) {
      case 'user_search':
        $reason = $this->t("User search is not switched: Search API cannot reproduce core's rule that only user administrators may match email addresses and blocked accounts. A view of people is the usual replacement.");
        $severity = Severity::Warning;
        break;

      case 'help_search':
        $reason = $this->t('Help search is not switched: there is no Search API datasource for help topics. It is an administrator tool.');
        $severity = Severity::Info;
        break;

      default:
        $reason = $this->t('Search page %label uses the %plugin plugin from %provider, which this module cannot switch.', $args);
        $severity = Severity::Warning;
    }
    if ($page['status']) {
      $notices[] = new Notice($severity, 'page_unsupported', $this->t('@reason %label keeps working until the Search module is uninstalled; uninstalling removes it.', [
        '@reason' => $reason,
        '%label' => $page['label'],
      ]), $page['id']);
    }
    return (string) $reason;
  }

  /**
   * Decides which server the index goes on.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The options.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return array{mode: string, id: string, label: string, backend: string, install_module: string, values: array<string, mixed>}
   *   The server plan.
   */
  protected function planServer(SiteAnalysis $analysis, PlanOptions $options, array &$notices): array {
    if ($options->server === '') {
      $backend = $analysis->databaseBackend;
      if (!$backend['installed'] && !$backend['installable']) {
        $notices[] = new Notice(Severity::Error, 'no_database_backend', ($backend['present'] ?? FALSE)
          ? $this->t('Search API Database Search (search_api_db) is in the code base but its version does not support this version of Drupal, so no database server can be created. Update Search API to a release that supports it, or create a Search API server first (for example Solr) and choose it.')
          : $this->t('Search API Database Search (search_api_db) is not available on this site, so no database server can be created. Create a Search API server first (for example Solr) and choose it.'));
      }
      $id = self::allocateId('site_search', $analysis->existingIds['server'], self::MAX_ID_LENGTH);
      $label = (string) $this->t('Site search (database)', [], ['langcode' => $analysis->defaultLangcode]);
      return [
        'mode' => 'create',
        'id' => $id,
        'label' => $label,
        'backend' => 'search_api_db',
        'install_module' => $backend['installed'] ? '' : 'search_api_db',
        'values' => [
          'id' => $id,
          'name' => $label,
          'description' => (string) $this->t('Created by Search API Switch to replace core Search.', [], ['langcode' => $analysis->defaultLangcode]),
          'backend' => 'search_api_db',
          'backend_config' => [
            'database' => 'default:default',
            // Core never indexes words shorter than this, so neither do we.
            'min_chars' => $analysis->settings['minimum_word_size'],
            'matching' => 'words',
            'phrase' => 'bigram',
            'autocomplete' => [
              'suggest_suffix' => TRUE,
              'suggest_words' => TRUE,
            ],
          ],
          'status' => TRUE,
          'langcode' => $analysis->defaultLangcode,
        ],
      ];
    }

    $id = $options->server;
    $server = $analysis->servers[$id] ?? NULL;
    if ($server === NULL) {
      $notices[] = new Notice(Severity::Error, 'server_unknown', $this->t('There is no Search API server with the ID %id.', ['%id' => $id]), $id);
      return ['mode' => 'reuse', 'id' => $id, 'label' => $id, 'backend' => '', 'install_module' => '', 'values' => []];
    }
    if (!$server['status']) {
      $notices[] = new Notice(Severity::Error, 'server_disabled', $this->t('Search API server %label is disabled.', ['%label' => $server['label']]), $id);
    }
    elseif (($analysis->checkedServer['id'] ?? NULL) !== $id || empty($analysis->checkedServer['available'])) {
      $notices[] = new Notice(Severity::Error, 'server_unavailable', $this->t('Search API server %label could not be reached. Check its connection settings.', ['%label' => $server['label']]), $id);
    }
    return [
      'mode' => 'reuse',
      'id' => $id,
      'label' => $server['label'],
      'backend' => $server['backend'],
      'install_module' => '',
      'values' => [],
    ];
  }

  /**
   * Works out who may use the new search pages.
   *
   * Core requires both "search content" and the plugin's own "access
   * content". The view must not depend on "search content", or uninstalling
   * Search would delete it, so we use "access content" when that grants the
   * same roles and fall back to an explicit role list when it does not.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return array{type: string, perm: string, roles: list<string>}
   *   The access plan.
   */
  protected function planAccess(SiteAnalysis $analysis, array &$notices): array {
    $can_search = [];
    $can_view = [];
    $advanced = [];
    // Every signed-in user also holds the authenticated role, so core lets a
    // role search when it has one permission and that role the other.
    $authenticated = $analysis->roles['authenticated'] ?? NULL;
    foreach ($analysis->roles as $id => $role) {
      if ($authenticated !== NULL && $id !== 'anonymous') {
        foreach (['search', 'content', 'advanced'] as $permission) {
          $role[$permission] = $role[$permission] || $authenticated[$permission];
        }
      }
      if ($role['admin'] || $role['content']) {
        $can_view[] = (string) $id;
        if ($role['admin'] || $role['search']) {
          $can_search[] = (string) $id;
          if ($role['admin'] || $role['advanced']) {
            $advanced[] = $role['label'];
          }
        }
      }
    }
    sort($can_search);
    sort($can_view);

    if ($advanced !== []) {
      $notices[] = new Notice(Severity::Warning, 'advanced_search_dropped', $this->t('Roles that may use advanced search today (@roles) lose the advanced search form; links with f[] filters will show keyword results without those filters.', ['@roles' => implode(', ', $advanced)]));
    }
    if ($can_search === []) {
      $notices[] = new Notice(Severity::Warning, 'nobody_can_search', $this->t('No role may search content today, so nobody will be able to use the new search pages either.'));
    }
    if ($can_search === $can_view) {
      return ['type' => 'perm', 'perm' => 'access content', 'roles' => []];
    }
    $notices[] = new Notice(Severity::Info, 'access_by_role', $this->t('Some roles may view content but not search it, so the new pages are limited to the roles that may search today: @roles.', ['@roles' => implode(', ', $can_search)]));
    return ['type' => 'role', 'perm' => '', 'roles' => $can_search];
  }

  /**
   * Maps core ranking influences onto Search API boosts.
   *
   * @param array<string, array{id: string, label: string, decision: string}> $pages
   *   Page plans.
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return array<string, float>
   *   Boost factors keyed by node field (sticky, promote).
   */
  protected function planRankings(array $pages, SiteAnalysis $analysis, array &$notices): array {
    $migrated = array_keys(array_filter($pages, static fn (array $page): bool => $page['decision'] === Plan::DECISION_MIGRATE));
    if ($migrated === []) {
      return [];
    }
    // One index serves every migrated page, so one page's rankings must win:
    // the default page's, as the one most visitors reach.
    // Only core's content pages have rankings; Google pages have none.
    $migrated = array_values(array_filter($migrated, static fn (string $id): bool => $analysis->pages[$id]['plugin'] === self::NODE_PLUGIN));
    if ($migrated === []) {
      return [];
    }
    $source = $migrated[0];
    foreach ($migrated as $id) {
      if (!empty($analysis->pages[$id]['default'])) {
        $source = $id;
      }
    }
    $rankings = array_filter($analysis->pages[$source]['rankings']);
    foreach ($migrated as $id) {
      if ($id !== $source && array_filter($analysis->pages[$id]['rankings']) != $rankings) {
        $notices[] = new Notice(Severity::Warning, 'rankings_differ', $this->t('Search pages %page and %source have different content rankings. All switched pages share one index, which uses the rankings of %source.', [
          '%page' => $analysis->pages[$id]['label'],
          '%source' => $analysis->pages[$source]['label'],
        ]), $id);
      }
    }

    $boosts = [];
    foreach ($rankings as $key => $influence) {
      switch ($key) {
        case 'relevance':
          break;

        case 'sticky':
        case 'promote':
          $boosts[$key] = self::rankingBoost((int) $influence);
          $notices[] = new Notice(Severity::Info, 'ranking_mapped', $this->t('The %ranking ranking (influence @influence) becomes a boost of @boost for that content.', [
            '%ranking' => $key,
            '@influence' => $influence,
            '@boost' => number_format($boosts[$key], 1),
          ]), $key);
          break;

        default:
          $notices[] = new Notice(Severity::Warning, 'ranking_unmapped', $this->t('The %ranking ranking (influence @influence) has no Search API equivalent and is dropped. Results are ordered by relevance.', [
            '%ranking' => $key,
            '@influence' => $influence,
          ]), $key);
      }
    }
    ksort($boosts);
    return $boosts;
  }

  /**
   * Builds the full values of the content index.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param array{mode: string, id: string, label: string, backend: string, install_module: string, values: array<string, mixed>} $server
   *   The server plan.
   * @param array<string, float> $boosts
   *   Ranking boosts keyed by node field.
   *
   * @return array{id: string, label: string, values: array<string, mixed>}
   *   The index plan.
   */
  protected function planIndex(SiteAnalysis $analysis, array $server, array $boosts): array {
    $langcode = $analysis->defaultLangcode;
    $settings = $analysis->settings;
    $id = self::allocateId('site_search_content', $analysis->existingIds['index'], self::MAX_ID_LENGTH);
    $label = (string) $this->t('Site search: content', [], ['langcode' => $langcode]);
    $tags = self::tagBoosts($settings['tag_weights']);
    $fulltext = ['rendered_item', 'title'];

    $field = fn (string $label, string $type, string $property, bool $locked = FALSE): array => [
      'label' => $label,
      'type' => $type,
      'datasource_id' => 'entity:node',
      'property_path' => $property,
    ] + ($locked ? ['indexed_locked' => TRUE, 'type_locked' => TRUE] : []);
    $in = ['langcode' => $langcode];

    $fields = [
      'changed' => $field((string) $this->t('Changed', [], $in), 'date', 'changed'),
      'created' => $field((string) $this->t('Authored on', [], $in), 'date', 'created'),
      'rendered_item' => [
        'label' => (string) $this->t('Rendered item', [], $in),
        'type' => 'text',
        'property_path' => 'rendered_item',
        'configuration' => [
          // Core renders the "search_index" view mode during cron, which runs
          // as the anonymous user.
          'roles' => ['anonymous'],
          'view_mode' => ['entity:node' => [':default' => 'search_index']],
        ],
      ],
      'status' => $field((string) $this->t('Published', [], $in), 'boolean', 'status', TRUE),
      // Core indexes the title as an h1, so it weighs what h1 weighs.
      'title' => $field((string) $this->t('Title', [], $in), 'text', 'title') + ['boost' => $tags['h1'] ?? 1.0],
      'type' => $field((string) $this->t('Content type', [], $in), 'string', 'type'),
      'uid' => $field((string) $this->t('Author ID', [], $in), 'integer', 'uid', TRUE),
    ];
    if (isset($boosts['sticky'])) {
      $fields['sticky'] = $field((string) $this->t('Sticky at top of lists', [], $in), 'integer', 'sticky');
    }
    if (isset($boosts['promote'])) {
      $fields['promote'] = $field((string) $this->t('Promoted to front page', [], $in), 'integer', 'promote');
    }
    ksort($fields);

    $processors = [
      'add_url' => ['weights' => ['preprocess_index' => -30]],
      'aggregated_field' => ['weights' => ['add_properties' => 20]],
      'content_access' => ['weights' => ['preprocess_index' => -6, 'preprocess_query' => -4]],
      'entity_status' => ['weights' => ['preprocess_index' => -10]],
      'highlight' => [
        'weights' => ['postprocess_query' => 0],
        'prefix' => '<strong>',
        'suffix' => '</strong>',
        'excerpt' => TRUE,
        'excerpt_always' => FALSE,
        'excerpt_length' => 256,
        // The title is shown above the excerpt already, as in core.
        'exclude_fields' => ['title'],
        'highlight' => 'always',
        'highlight_partial' => FALSE,
      ],
      'html_filter' => [
        'weights' => ['preprocess_index' => -3, 'preprocess_query' => -6],
        'fields' => $fulltext,
        'title' => TRUE,
        'alt' => TRUE,
        'tags' => $tags,
      ],
      'ignorecase' => ['weights' => ['preprocess_index' => -5, 'preprocess_query' => -8], 'fields' => $fulltext],
      'rendered_item' => ['weights' => ['add_properties' => 0, 'pre_index_save' => -10]],
      'tokenizer' => [
        'weights' => ['preprocess_index' => -2, 'preprocess_query' => -5],
        'fields' => $fulltext,
        'spaces' => '',
        'ignored' => '._-',
        'overlap_cjk' => $settings['overlap_cjk'] ? 1 : 0,
        'minimum_word_size' => (string) $settings['minimum_word_size'],
      ],
      // Core transliterates while indexing so "café" matches "cafe".
      'transliteration' => ['weights' => ['preprocess_index' => -4, 'preprocess_query' => -7], 'fields' => $fulltext],
    ];
    if ($boosts !== []) {
      $processors['number_field_boost'] = [
        'weights' => ['preprocess_index' => 0],
        'boosts' => array_map(static fn (float $factor): array => ['boost_factor' => $factor, 'aggregation' => 'max'], $boosts),
      ];
    }
    // A backend that does its own text analysis (Solr) says which of these
    // would fight it.
    if ($server['mode'] === 'reuse' && ($analysis->checkedServer['id'] ?? NULL) === $server['id']) {
      foreach ($analysis->checkedServer['discouraged'] ?? [] as $discouraged) {
        unset($processors[$discouraged]);
      }
    }
    ksort($processors);

    return [
      'id' => $id,
      'label' => $label,
      'values' => [
        'id' => $id,
        'name' => $label,
        'description' => (string) $this->t('Created by Search API Switch to replace core content search.', [], ['langcode' => $langcode]),
        'read_only' => FALSE,
        'field_settings' => $fields,
        'datasource_settings' => [
          'entity:node' => [
            'bundles' => ['default' => TRUE, 'selected' => []],
            'languages' => ['default' => TRUE, 'selected' => []],
          ],
        ],
        'processor_settings' => $processors,
        'tracker_settings' => ['default' => ['indexing_order' => 'fifo']],
        'options' => [
          'cron_limit' => $settings['cron_limit'],
          'delete_on_fail' => TRUE,
          'index_directly' => TRUE,
          'track_changes_in_references' => TRUE,
        ],
        'server' => $server['id'],
        'status' => TRUE,
        'langcode' => $langcode,
      ],
    ];
  }

  /**
   * Decides what happens to each core search form block.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param array<string, array{id: string, label: string, decision: string, view: string}> $pages
   *   Page plans.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   *
   * @return array<string, array{id: string, theme: string, region: string, weight: int, status: bool, page: string, label: string, decision: string, reason: string, replacement: string, view: string}>
   *   Block plans keyed by block ID.
   */
  protected function planBlocks(SiteAnalysis $analysis, array $pages, array &$notices): array {
    $default = $analysis->defaultPageId();
    $taken = $analysis->existingIds['block'];
    $plans = [];
    $blocks = $analysis->blocks;
    ksort($blocks);
    foreach ($blocks as $id => $block) {
      $target = $block['page'] ?? $default;
      $plan = [
        'id' => $id,
        'theme' => $block['theme'],
        'region' => $block['region'],
        'weight' => $block['weight'],
        'status' => $block['status'],
        'page' => (string) $target,
        'label' => $block['label'],
        'decision' => Plan::DECISION_KEEP,
        'reason' => '',
        'replacement' => '',
        'view' => '',
      ];
      if ($target === NULL || !isset($pages[$target])) {
        $plan['reason'] = (string) $this->t('It does not point at any enabled search page.');
      }
      elseif ($pages[$target]['decision'] !== Plan::DECISION_MIGRATE) {
        $plan['reason'] = (string) $this->t('It submits to the %label search page, which is not switched.', ['%label' => $pages[$target]['label']]);
        if ($block['status']) {
          $notices[] = new Notice(Severity::Info, 'block_kept', $this->t('Block %block in the %theme theme submits to %label, which is not switched, so it is left as it is.', [
            '%block' => $id,
            '%theme' => $block['theme'],
            '%label' => $pages[$target]['label'],
          ]), $id);
        }
      }
      else {
        $replacement = self::allocateId($id . '_search_api', $taken, 64);
        $taken[] = $replacement;
        $plan['decision'] = Plan::DECISION_REPLACE;
        $plan['replacement'] = $replacement;
        $plan['view'] = $pages[$target]['view'];
      }
      $plans[$id] = $plan;
    }
    $replaced_themes = [];
    foreach ($plans as $plan) {
      if ($plan['decision'] === Plan::DECISION_REPLACE) {
        $replaced_themes[$plan['theme']] = TRUE;
      }
    }
    foreach (array_keys($replaced_themes) as $theme) {
      if (!empty($analysis->themeStyling[$theme])) {
        $notices[] = new Notice(Severity::Info, 'theme_styles_search_block', $this->t('The %theme theme styles the core search block with its own templates (@files). The theme compatibility module presents the replacement block to the theme as the core search block, so they apply to it too. Look at the search form in %theme before cutting over all the same.', [
          '%theme' => $theme,
          '@files' => implode(', ', $analysis->themeStyling[$theme]),
        ]), $theme);
      }
    }
    foreach ($analysis->layoutPlacements as $placement) {
      $target = $placement['page'] ?? $default;
      if ($target !== NULL && ($pages[$target]['decision'] ?? NULL) === Plan::DECISION_MIGRATE) {
        $notices[] = new Notice(Severity::Warning, 'layout_builder_block', $this->t('The Layout Builder layout of %display contains a core search form block for %label. Layout Builder blocks are not replaced automatically, and the core block breaks once its page is disabled: replace it with the new exposed form block before cutover, which refuses until then.', [
          '%display' => $placement['display'],
          '%label' => $pages[$target]['label'],
        ]), $placement['display']);
      }
    }
    return $plans;
  }

  /**
   * Adds findings that are about the site as a whole.
   *
   * @param \Drupal\search_api_switch\Analysis\SiteAnalysis $analysis
   *   The analysis.
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The options.
   * @param array<string, array{decision: string}> $pages
   *   Page plans.
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   Findings, added to.
   */
  protected function addGeneralNotices(SiteAnalysis $analysis, PlanOptions $options, array $pages, array &$notices): void {
    if (!$analysis->searchInstalled) {
      return;
    }
    $notices[] = new Notice(Severity::Info, 'keyword_syntax', $this->t('The new pages match all words, quoted "phrases" and -excluded words, like core. Core also treats an upper-case OR between words as "either"; Search API treats OR as an ordinary word.'));
    if ($analysis->settings['logging']) {
      $notices[] = new Notice(Severity::Info, 'search_logging', $this->t('Core logs every search to the site log. Search API does not; add a search analytics module if you rely on those entries.'));
    }
    if ($analysis->coreIndex !== NULL && $analysis->coreIndex['remaining'] > 0) {
      // Volatile: every content save changes it until cron runs.
      $notices[] = new Notice(Severity::Warning, 'core_index_incomplete', $this->t("Core's own index still has @remaining of @total items to index, so verification will compare against incomplete core results. Run cron until it reaches 100% for a fair comparison.", [
        '@remaining' => $analysis->coreIndex['remaining'],
        '@total' => $analysis->coreIndex['total'],
      ]), '', TRUE);
    }
    if (count($analysis->languages) > 1) {
      $notices[] = new Notice(Severity::Info, 'multilingual', $options->language === PlanOptions::LANGUAGE_ALL
        ? $this->t('Every translation is indexed separately and results come in every language, as in core.')
        : $this->t('Every translation is indexed separately, but results are limited to the current content language. Core returned every language.'));
      $notices[] = new Notice(Severity::Info, 'config_translation', $analysis->configTranslation
        ? $this->t("The texts visitors see on the new pages (headings, labels, buttons, the pager) are translated into every language from the site's interface translations, as core translated them, and the block titles keep their translations. They can be edited with Configuration Translation.")
        : $this->t("The texts visitors see on the new pages (headings, labels, buttons, the pager) are translated into every language from the site's interface translations, as core translated them, and the block titles keep their translations. Install Configuration Translation to edit them."));
    }
    if (array_filter($pages, static fn (array $page): bool => $page['decision'] === Plan::DECISION_MIGRATE) && $analysis->searchProvider === 'core') {
      $notices[] = new Notice(Severity::Info, 'drupal_12', $this->t('Drupal 12 removes Search from core. After cutover, the Search module can be uninstalled instead of being replaced by its contributed project.'));
    }
  }

  /**
   * Returns the key core sorts search pages by: enabled first, then weight.
   *
   * @param array{id: string, label: string, status: bool, weight: int} $page
   *   A page.
   *
   * @return array{0: int, 1: int, 2: string, 3: string}
   *   The sort key.
   */
  protected static function pageSortKey(array $page): array {
    return [$page['status'] ? 0 : 1, $page['weight'], $page['label'], $page['id']];
  }

  /**
   * Maps core HTML tag weights to Search API's HTML filter boosts.
   *
   * Core scores plain text as 1 and its default h1 as 25; Search API's
   * default h1 boost is 5. A linear map that keeps 1 at 1 and takes 25 to 5
   * preserves the site's ordering of tags, then each value is snapped to the
   * nearest boost Search API offers so the result stays editable in its UI.
   *
   * @param array<string, int|float> $weights
   *   Core tag weights keyed by tag name.
   *
   * @return array<string, float>
   *   Boosts keyed by tag, without tags that would not change the score.
   */
  public static function tagBoosts(array $weights): array {
    $boosts = [];
    foreach ($weights as $tag => $weight) {
      $boost = self::snapBoost(1 + ((float) $weight - 1) / 6);
      if ($boost !== 1.0) {
        $boosts[(string) $tag] = $boost;
      }
    }
    ksort($boosts);
    return $boosts;
  }

  /**
   * Maps a core ranking influence (0-10) to a number field boost factor.
   *
   * An approximation: core adds weighted, normalized scores, Search API
   * multiplies an item boost. 1 + influence / 2 keeps "more influence means
   * a larger boost" and stays within the factors Search API offers.
   */
  public static function rankingBoost(int $influence): float {
    return self::snapBoost(1 + max(0, min(10, $influence)) / 2);
  }

  /**
   * Snaps a value to the nearest boost factor, preferring the lower on ties.
   */
  public static function snapBoost(float $value): float {
    $best = self::BOOST_FACTORS[0];
    foreach (self::BOOST_FACTORS as $factor) {
      if (abs($factor - $value) < abs($best - $value) - 1e-9) {
        $best = $factor;
      }
    }
    return $best;
  }

  /**
   * Returns $base, or $base with the lowest free numeric suffix.
   *
   * @param string $base
   *   The preferred ID; anything but lower-case letters, digits and
   *   underscores is replaced.
   * @param list<string> $taken
   *   IDs already in use.
   * @param int $max
   *   The longest allowed ID.
   */
  public static function allocateId(string $base, array $taken, int $max): string {
    $base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($base)), '_');
    $base = substr($base, 0, $max);
    $taken = array_flip($taken);
    $candidate = $base;
    for ($i = 2; isset($taken[$candidate]); $i++) {
      $suffix = '_' . $i;
      $candidate = substr($base, 0, $max - strlen($suffix)) . $suffix;
    }
    return $candidate;
  }

}
