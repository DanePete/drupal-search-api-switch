<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Analysis;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\path_alias\AliasRepositoryInterface;
use Drupal\search\SearchPageInterface;
use Drupal\search\SearchPageRepositoryInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\user\RoleInterface;

/**
 * Reads everything a switch depends on from the live site.
 *
 * Read-only by design: analyzing never writes, so the plan page and the Drush
 * plan command are safe to run on production at any time. The only outbound
 * call is a reachability check of the server the options select.
 */
class SiteAnalyzer {

  use StringTranslationTrait;

  /**
   * Constructs the analyzer.
   *
   * The Search module's services are optional: it may be uninstalled, or on
   * Drupal 12 not even present, and analyzing must still work.
   */
  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected ModuleExtensionList $moduleList,
    protected ThemeExtensionList $themeList,
    protected RouteProviderInterface $routeProvider,
    protected ?AliasRepositoryInterface $aliasRepository = NULL,
    protected ?SearchPageRepositoryInterface $searchPageRepository = NULL,
    protected ?PluginManagerInterface $searchPluginManager = NULL,
    protected ?MenuLinkManagerInterface $menuLinkManager = NULL,
  ) {}

  /**
   * Analyzes the site.
   *
   * @param \Drupal\search_api_switch\Plan\PlanOptions $options
   *   The plan options; the selected server, if any, is contacted.
   * @param list<string> $ownViews
   *   Views the current switch created, which never count as conflicts.
   */
  public function analyze(PlanOptions $options, array $ownViews = []): SiteAnalysis {
    $search_installed = $this->moduleHandler->moduleExists('search') && $this->entityTypeManager->hasDefinition('search_page');
    $pages = $search_installed ? $this->pages() : [];
    $blocks = $search_installed ? $this->blocks() : [];
    $paths = ['/search'];
    foreach ($pages as $page) {
      if (PlanBuilder::isSwitchable($page['plugin'])) {
        $paths[] = '/search/' . $page['path'];
      }
    }

    return new SiteAnalysis(
      searchInstalled: $search_installed,
      searchProvider: $search_installed ? $this->searchProvider() : '',
      nodeInstalled: $this->moduleHandler->moduleExists('node'),
      blockInstalled: $this->entityTypeManager->hasDefinition('block'),
      pages: $pages,
      blocks: $blocks,
      layoutPlacements: $search_installed ? $this->layoutPlacements() : [],
      settings: $this->settings(),
      bundles: $this->bundles(),
      languages: array_map(static fn (LanguageInterface $language): string => $language->getName(), $this->languageManager->getLanguages()),
      defaultLangcode: $this->languageManager->getDefaultLanguage()->getId(),
      configTranslation: $this->moduleHandler->moduleExists('config_translation'),
      roles: $this->roles(),
      servers: $this->servers(),
      checkedServer: $this->checkServer($options->server),
      databaseBackend: $this->databaseBackend(),
      pathConflicts: $this->pathConflicts(array_values(array_unique($paths)), $ownViews),
      existingIds: [
        'server' => $this->ids('search_api_server'),
        'index' => $this->ids('search_api_index'),
        'view' => $this->ids('view'),
        'block' => $this->ids('block'),
      ],
      coreIndex: $search_installed ? $this->coreIndex() : NULL,
      themeStyling: $this->themeStyling(array_values(array_unique(array_column($blocks, 'theme')))),
      routeReferences: $this->routeReferences(array_keys(array_filter($pages, static fn (array $page): bool => PlanBuilder::isSwitchable($page['plugin'])))),
      themeCompat: [
        'installed' => $this->moduleHandler->moduleExists(PlanBuilder::THEME_MODULE),
        'available' => $this->moduleList->exists(PlanBuilder::THEME_MODULE),
      ],
    );
  }

  /**
   * Returns the search pages.
   *
   * @return array<string, array{id: string, label: string, path: string, status: bool, weight: int, plugin: string, provider: string, rankings: array<string, int>, default: bool}>
   *   Pages keyed by ID.
   */
  protected function pages(): array {
    $default = $this->searchPageRepository?->getDefaultSearchPage() ?: NULL;
    $pages = [];
    foreach ($this->entityTypeManager->getStorage('search_page')->loadMultiple() as $id => $page) {
      $plugin_id = (string) $page->get('plugin');
      $definition = $this->searchPluginManager?->getDefinition($plugin_id, FALSE);
      $configuration = $page->get('configuration');
      $rankings = is_array($configuration) && is_array($configuration['rankings'] ?? NULL) ? $configuration['rankings'] : [];
      $pages[(string) $id] = [
        'id' => (string) $id,
        'label' => (string) $page->label(),
        'path' => (string) $page->get('path'),
        'status' => $page->status(),
        'weight' => (int) $page->get('weight'),
        'plugin' => $plugin_id,
        'provider' => is_array($definition) ? (string) ($definition['provider'] ?? '') : '',
        'rankings' => array_map('intval', $rankings),
        'default' => $default !== NULL && (string) $id === (string) $default,
      ];
    }
    ksort($pages);
    return $pages;
  }

  /**
   * Says whether Search comes from core or from its contributed project.
   */
  protected function searchProvider(): string {
    return str_starts_with($this->moduleList->getPath('search'), 'core/') ? 'core' : 'contrib';
  }

  /**
   * Returns every placed search form block, in every theme.
   *
   * Core's own block, and the Google Programmable Search module's block,
   * which submits to a search page named in its "search_id" setting.
   *
   * @return array<string, array{id: string, plugin: string, theme: string, region: string, weight: int, status: bool, page: ?string, label: string, label_display: string, visibility: array<string, mixed>}>
   *   Blocks keyed by ID.
   */
  protected function blocks(): array {
    if (!$this->entityTypeManager->hasDefinition('block')) {
      return [];
    }
    $blocks = [];
    $storage = $this->entityTypeManager->getStorage('block');
    $found = $storage->loadByProperties(['plugin' => 'search_form_block']) + $storage->loadByProperties(['plugin' => 'google_cse']);
    /** @var \Drupal\block\BlockInterface $block */
    foreach ($found as $id => $block) {
      $settings = $block->get('settings');
      $key = $block->getPluginId() === 'google_cse' ? 'search_id' : 'page_id';
      $page = is_array($settings) && isset($settings[$key]) && $settings[$key] !== '' ? (string) $settings[$key] : NULL;
      $blocks[(string) $id] = [
        'id' => (string) $id,
        'plugin' => (string) $block->getPluginId(),
        'theme' => (string) $block->getTheme(),
        'region' => (string) $block->getRegion(),
        'weight' => (int) $block->getWeight(),
        'status' => $block->status(),
        'page' => $page,
        'label' => is_array($settings) ? (string) ($settings['label'] ?? '') : '',
        'label_display' => is_array($settings) ? (string) ($settings['label_display'] ?? '') : '',
        'visibility' => $block->getVisibility(),
      ];
    }
    ksort($blocks);
    return $blocks;
  }

  /**
   * Finds Layout Builder defaults that contain the core search form block.
   *
   * Per-entity layout overrides live in content and are not scanned; the
   * README says so.
   *
   * @return list<array{display: string, page: ?string}>
   *   One entry per placed block: the entity view display ID and the search
   *   page the block submits to (NULL for the default page).
   */
  protected function layoutPlacements(): array {
    $found = [];
    $names = $this->configFactory->listAll('core.entity_view_display.');
    foreach ($this->configFactory->loadMultiple($names) as $name => $config) {
      $sections = $config->get('third_party_settings.layout_builder.sections');
      if (!is_array($sections)) {
        continue;
      }
      foreach ($sections as $section) {
        foreach ((array) ($section['components'] ?? []) as $component) {
          $configuration = (array) ($component['configuration'] ?? []);
          if (($configuration['id'] ?? '') === 'search_form_block') {
            $page = $configuration['page_id'] ?? NULL;
            $found[] = [
              'display' => substr((string) $name, strlen('core.entity_view_display.')),
              'page' => is_string($page) && $page !== '' ? $page : NULL,
            ];
          }
        }
      }
    }
    usort($found, static fn (array $a, array $b): int => strcmp($a['display'] . ':' . $a['page'], $b['display'] . ':' . $b['page']));
    return $found;
  }

  /**
   * Returns the search.settings values that map onto Search API.
   *
   * @return array{minimum_word_size: int, overlap_cjk: bool, tag_weights: array<string, int>, and_or_limit: int, logging: bool, cron_limit: int}
   *   The settings, with core's defaults when Search is not installed.
   */
  protected function settings(): array {
    $config = $this->configFactory->get('search.settings');
    $weights = $config->get('index.tag_weights');
    return [
      'minimum_word_size' => max(1, (int) ($config->get('index.minimum_word_size') ?? 3)),
      'overlap_cjk' => (bool) ($config->get('index.overlap_cjk') ?? TRUE),
      'tag_weights' => is_array($weights) ? array_map('intval', $weights) : [],
      'and_or_limit' => (int) ($config->get('and_or_limit') ?? 7),
      'logging' => (bool) $config->get('logging'),
      'cron_limit' => max(1, (int) ($config->get('index.cron_limit') ?? 100)),
    ];
  }

  /**
   * Describes each content type and what core indexes for it.
   *
   * @return array<string, array{id: string, label: string, translatable: bool, display: string, fields: list<string>, published: int}>
   *   Bundles keyed by ID.
   */
  protected function bundles(): array {
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return [];
    }
    $display_storage = $this->entityTypeManager->getStorage('entity_view_display');
    $node_storage = $this->entityTypeManager->getStorage('node');
    $bundles = [];
    foreach ($this->bundleInfo->getBundleInfo('node') as $bundle => $info) {
      $bundle = (string) $bundle;
      // Core renders "search_index" when that display is customized and
      // enabled, otherwise the default display.
      $display = $display_storage->load("node.$bundle.search_index");
      $display_id = 'search_index';
      if ($display === NULL || !$display->status()) {
        $display = $display_storage->load("node.$bundle.default");
        $display_id = 'default';
      }
      $definitions = $this->entityFieldManager->getFieldDefinitions('node', $bundle);
      // Core always indexes the title (as an h1), whatever the display shows.
      $fields = [isset($definitions['title']) ? (string) $definitions['title']->getLabel() : 'title'];
      if ($display instanceof EntityViewDisplayInterface) {
        $components = $display->getComponents();
        uasort($components, static fn (array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0));
        foreach (array_keys($components) as $component) {
          if ($component !== 'title' && isset($definitions[$component])) {
            $fields[] = (string) $definitions[$component]->getLabel();
          }
        }
      }
      $published = (int) $node_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', $bundle)
        ->condition('status', 1)
        ->count()
        ->execute();
      $bundles[$bundle] = [
        'id' => $bundle,
        'label' => (string) ($info['label'] ?? $bundle),
        'translatable' => !empty($info['translatable']),
        'display' => $display_id,
        'fields' => $fields,
        'published' => $published,
      ];
    }
    ksort($bundles);
    return $bundles;
  }

  /**
   * Returns each role with the permissions that decide who may search.
   *
   * @return array<string, array{label: string, admin: bool, search: bool, content: bool, advanced: bool}>
   *   Roles keyed by ID.
   */
  protected function roles(): array {
    $roles = [];
    /** @var \Drupal\user\RoleInterface $role */
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $id => $role) {
      assert($role instanceof RoleInterface);
      $roles[(string) $id] = [
        'label' => (string) $role->label(),
        'admin' => $role->isAdmin(),
        'search' => $role->hasPermission('search content'),
        'content' => $role->hasPermission('access content'),
        'advanced' => $role->hasPermission('use advanced search'),
      ];
    }
    ksort($roles);
    return $roles;
  }

  /**
   * Returns the existing Search API servers.
   *
   * @return array<string, array{id: string, label: string, backend: string, status: bool}>
   *   Servers keyed by ID.
   */
  protected function servers(): array {
    $servers = [];
    /** @var \Drupal\search_api\ServerInterface $server */
    foreach ($this->entityTypeManager->getStorage('search_api_server')->loadMultiple() as $id => $server) {
      $servers[(string) $id] = [
        'id' => (string) $id,
        'label' => (string) $server->label(),
        'backend' => (string) $server->getBackendId(),
        'status' => $server->status(),
      ];
    }
    ksort($servers);
    return $servers;
  }

  /**
   * Contacts the selected server, if there is one.
   *
   * @return array{id: string, available: bool, discouraged: list<string>}|null
   *   The result, or NULL when a new server will be created.
   */
  protected function checkServer(string $id): ?array {
    if ($id === '') {
      return NULL;
    }
    $server = $this->entityTypeManager->getStorage('search_api_server')->load($id);
    if (!$server instanceof ServerInterface || !$server->status()) {
      return NULL;
    }
    try {
      $available = $server->isAvailable();
      $discouraged = array_values(array_map('strval', $server->getBackend()->getDiscouragedProcessors()));
    }
    catch (\Throwable) {
      // A misconfigured backend throws rather than reporting itself down.
      $available = FALSE;
      $discouraged = [];
    }
    sort($discouraged);
    return ['id' => $id, 'available' => $available, 'discouraged' => $discouraged];
  }

  /**
   * Says whether the database backend is installed or can be installed.
   *
   * @return array{installed: bool, installable: bool}
   *   The answer.
   */
  protected function databaseBackend(): array {
    $installed = $this->moduleHandler->moduleExists('search_api_db');
    $present = $installed || $this->moduleList->exists('search_api_db');
    $installable = FALSE;
    if (!$installed && $present) {
      $list = $this->moduleList->getList();
      $installable = isset($list['search_api_db']) && empty($list['search_api_db']->info['core_incompatible']);
    }
    return ['installed' => $installed, 'installable' => $installable, 'present' => $present];
  }

  /**
   * Finds what refers to a search page's route by its name.
   *
   * Disabling a core search page at cutover removes its route
   * ("search.view_<page>"). Menu links to that route then disappear, and a
   * template that builds its URL (path('search.view_node_search')) throws.
   * Menu links and the templates of installed themes are scanned; module
   * code is not.
   *
   * @param list<string> $page_ids
   *   The switchable search pages.
   *
   * @return array<string, list<string>>
   *   Descriptions keyed by page ID; pages nothing refers to are left out.
   */
  protected function routeReferences(array $page_ids): array {
    if ($page_ids === []) {
      return [];
    }
    $references = [];
    foreach ($page_ids as $id) {
      foreach ($this->menuLinkManager?->loadLinksByRoute('search.view_' . $id) ?? [] as $link) {
        $references[$id][] = (string) $this->t('menu link %title in the %menu menu', [
          '%title' => (string) $link->getTitle(),
          '%menu' => $link->getMenuName(),
        ]);
      }
    }
    $pattern = '/search\.view_(' . implode('|', array_map(static fn (string $id): string => preg_quote($id, '/'), $page_ids)) . ')\b/';
    $root = $this->themeList->getList();
    foreach ($this->themeList->getAllInstalledInfo() as $theme => $info) {
      if (!isset($root[$theme])) {
        continue;
      }
      $directory = $root[$theme]->getPath();
      if (!is_dir($directory) || str_starts_with($directory, 'core/')) {
        continue;
      }
      // Front-end themes often carry build tooling; none of it is theme code.
      $skip = ['node_modules', 'vendor', 'bower_components', '.git', 'tests'];
      $tree = new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        static fn (\SplFileInfo $file): bool => !($file->isDir() && in_array($file->getFilename(), $skip, TRUE)),
      );
      foreach (new \RecursiveIteratorIterator($tree) as $file) {
        if (!$file instanceof \SplFileInfo || !preg_match('/\.(twig|theme|php|inc)$/', $file->getFilename()) || $file->getSize() > 1048576) {
          continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        if (preg_match_all($pattern, $contents, $matches)) {
          foreach (array_unique($matches[1]) as $id) {
            $references[$id][] = (string) $this->t('template or theme file @file', ['@file' => $file->getPathname()]);
          }
        }
      }
    }
    foreach ($references as $id => $list) {
      $list = array_values(array_unique($list));
      sort($list);
      $references[$id] = $list;
    }
    ksort($references);
    return $references;
  }

  /**
   * Finds what else claims each path the switch could answer on.
   *
   * Only routes with exactly the same path conflict: a static path always
   * wins over a pattern with placeholders. Core Search's own routes are what
   * is being replaced, so they do not count unless a view already took them
   * over.
   *
   * @param list<string> $paths
   *   Paths with a leading slash.
   * @param list<string> $ownViews
   *   Views of the current switch.
   *
   * @return array<string, list<string>>
   *   Conflicts keyed by path; paths without conflicts are left out.
   */
  protected function pathConflicts(array $paths, array $ownViews): array {
    $conflicts = [];
    $langcodes = array_keys($this->languageManager->getLanguages());
    $langcodes[] = LanguageInterface::LANGCODE_NOT_SPECIFIED;
    foreach ($paths as $path) {
      foreach ($this->routeProvider->getRoutesByPattern($path) as $name => $route) {
        if ($route->getPath() !== $path) {
          continue;
        }
        $methods = $route->getMethods();
        if ($methods !== [] && !in_array('GET', $methods, TRUE)) {
          continue;
        }
        $view = $route->getDefault('view_id');
        if ($view !== NULL && in_array($view, $ownViews, TRUE)) {
          continue;
        }
        if ($view === NULL && str_starts_with((string) $name, 'search.')) {
          continue;
        }
        $conflicts[$path][] = $view !== NULL
          ? (string) $this->t('view @view', ['@view' => $view])
          : (string) $this->t('route @route', ['@route' => $name]);
      }
      foreach ($langcodes as $langcode) {
        $alias = $this->aliasRepository?->lookupByAlias($path, $langcode);
        if ($alias !== NULL && $alias['path'] !== $path) {
          $conflicts[$path][] = (string) $this->t('a URL alias for @system (@langcode)', [
            '@system' => $alias['path'],
            '@langcode' => $langcode,
          ]);
        }
      }
      if (isset($conflicts[$path])) {
        $conflicts[$path] = array_values(array_unique($conflicts[$path]));
      }
    }
    return $conflicts;
  }

  /**
   * Returns the IDs of one config entity type.
   *
   * @return list<string>
   *   IDs, or none when the entity type does not exist.
   */
  protected function ids(string $entity_type_id): array {
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return [];
    }
    $ids = $this->entityTypeManager->getStorage($entity_type_id)->getQuery()->accessCheck(FALSE)->execute();
    $ids = array_values(array_map('strval', $ids));
    sort($ids);
    return $ids;
  }

  /**
   * Finds theme templates written for core's search block or its form.
   *
   * Themes such as Olivero render the core search block through templates
   * keyed on its plugin and form IDs (a collapsible header search, for
   * example). Core's own base themes only mirror the default markup, so
   * they are not counted.
   *
   * @param list<string> $themes
   *   Theme machine names.
   *
   * @return array<string, list<string>>
   *   Template paths relative to the themes directory, keyed by the theme
   *   whose block they style; themes without such templates are left out.
   */
  protected function themeStyling(array $themes): array {
    $list = $this->themeList->getList();
    $styling = [];
    foreach ($themes as $theme) {
      if (!isset($list[$theme])) {
        continue;
      }
      $chain = array_merge([$theme], array_keys((array) ($list[$theme]->base_themes ?? [])));
      foreach ($chain as $name) {
        if (in_array($name, ['stable9', 'classy', 'stark'], TRUE) || !isset($list[$name])) {
          continue;
        }
        $directory = $list[$name]->getPath() . '/templates';
        if (!is_dir($directory)) {
          continue;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
          if ($file instanceof \SplFileInfo && preg_match('/^(block--(.+--)?search-form-block(--.+)?|form--search-block-form(--.+)?)\.html\.twig$/', $file->getFilename())) {
            $styling[$theme][] = $name . '/templates/' . substr($file->getPathname(), strlen($directory) + 1);
          }
        }
      }
      if (isset($styling[$theme])) {
        sort($styling[$theme]);
      }
    }
    ksort($styling);
    return $styling;
  }

  /**
   * Returns the progress of core's own content index.
   *
   * @return array{total: int, remaining: int}|null
   *   The progress, or NULL without an indexing content page.
   */
  protected function coreIndex(): ?array {
    foreach ($this->searchPageRepository?->getIndexableSearchPages() ?? [] as $page) {
      if ($page instanceof SearchPageInterface && $page->get('plugin') === PlanBuilder::NODE_PLUGIN) {
        /** @var \Drupal\search\Plugin\SearchIndexingInterface $plugin */
        $plugin = $page->getPlugin();
        $status = $plugin->indexStatus();
        return ['total' => (int) $status['total'], 'remaining' => (int) $status['remaining']];
      }
    }
    return NULL;
  }

}
