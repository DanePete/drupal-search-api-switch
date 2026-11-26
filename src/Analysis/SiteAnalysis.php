<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Analysis;

/**
 * A snapshot of everything about core Search that a switch has to account for.
 *
 * Plain arrays on purpose: the analysis is built from live services by
 * SiteAnalyzer, but the plan is built from this snapshot alone, so plan logic
 * can be unit tested against made-up sites and the snapshot can be printed
 * as JSON for review.
 *
 * @phpstan-type PageInfo array{id: string, label: string, path: string, status: bool, weight: int, plugin: string, provider: string, rankings: array<string, int>, default: bool}
 * @phpstan-type BlockInfo array{id: string, plugin?: string, theme: string, region: string, weight: int, status: bool, page: ?string, label: string, label_display: string, visibility: array<string, mixed>}
 * @phpstan-type BundleInfo array{id: string, label: string, translatable: bool, display: string, fields: list<string>, published: int}
 * @phpstan-type RoleInfo array{label: string, admin: bool, search: bool, content: bool, advanced: bool}
 * @phpstan-type ServerInfo array{id: string, label: string, backend: string, status: bool}
 * @phpstan-type SettingsInfo array{minimum_word_size: int, overlap_cjk: bool, tag_weights: array<string, int>, and_or_limit: int, logging: bool, cron_limit: int}
 */
final class SiteAnalysis {

  /**
   * Constructs the snapshot.
   *
   * @param bool $searchInstalled
   *   Whether the Search module is installed.
   * @param string $searchProvider
   *   'core' or 'contrib' (Drupal 12 moves Search to a contrib project), or ''.
   * @param bool $nodeInstalled
   *   Whether the Node module is installed.
   * @param bool $blockInstalled
   *   Whether the Block module is installed.
   * @param array<string, PageInfo> $pages
   *   Search pages keyed by ID. "default" marks the page that actually serves
   *   /search and blocks without a page: the configured default when enabled,
   *   otherwise the first enabled page.
   * @param array<string, BlockInfo> $blocks
   *   Placed core search form blocks keyed by block ID, in every theme.
   * @param list<array{display: string, page: ?string}> $layoutPlacements
   *   Core search form blocks in Layout Builder defaults, which cannot be
   *   replaced automatically: the entity view display and the page the block
   *   submits to (NULL for the default page).
   * @param SettingsInfo $settings
   *   The search.settings values that have a Search API counterpart.
   * @param array<string, BundleInfo> $bundles
   *   Content types keyed by ID. "display" is the view display core renders
   *   for indexing, "fields" the labels of what that display shows, and
   *   "published" a count for information only.
   * @param array<string, string> $languages
   *   Configurable languages, langcode => name.
   * @param string $defaultLangcode
   *   The site default language.
   * @param bool $configTranslation
   *   Whether Configuration Translation is installed.
   * @param array<string, RoleInfo> $roles
   *   Roles keyed by ID with the permissions that decide who may search.
   * @param array<string, ServerInfo> $servers
   *   Existing Search API servers keyed by ID.
   * @param array{id: string, available: bool, discouraged: list<string>}|null $checkedServer
   *   The result of contacting the server the options select, if any.
   * @param array{installed: bool, installable: bool, present?: bool} $databaseBackend
   *   Whether Search API's database backend module can be used: installed,
   *   installable, and present in the code base at all (it can be present
   *   but declare itself incompatible with this Drupal version).
   * @param array<string, list<string>> $pathConflicts
   *   For every path the switch could answer on, what else already claims it.
   * @param array{server: list<string>, index: list<string>, view: list<string>, block: list<string>} $existingIds
   *   IDs already taken, so new IDs never collide.
   * @param array{total: int, remaining: int}|null $coreIndex
   *   Core's own node index progress, or NULL when no page indexes.
   * @param array<string, list<string>> $themeStyling
   *   For each theme with a core search form block, the templates it (or a
   *   base theme) ships for that block or its form.
   * @param array<string, list<string>> $routeReferences
   *   For each switchable page, what refers to its route by name
   *   ("search.view_<page>"): menu links and theme templates. That route
   *   disappears at cutover.
   * @param array{installed: bool, available: bool} $themeCompat
   *   Whether the Search API Switch theme compatibility module is installed,
   *   and whether it is in the code base to be installed.
   */
  public function __construct(
    public readonly bool $searchInstalled = TRUE,
    public readonly string $searchProvider = 'core',
    public readonly bool $nodeInstalled = TRUE,
    public readonly bool $blockInstalled = TRUE,
    public readonly array $pages = [],
    public readonly array $blocks = [],
    public readonly array $layoutPlacements = [],
    public readonly array $settings = [
      'minimum_word_size' => 3,
      'overlap_cjk' => TRUE,
      'tag_weights' => [],
      'and_or_limit' => 7,
      'logging' => FALSE,
      'cron_limit' => 100,
    ],
    public readonly array $bundles = [],
    public readonly array $languages = ['en' => 'English'],
    public readonly string $defaultLangcode = 'en',
    public readonly bool $configTranslation = FALSE,
    public readonly array $roles = [],
    public readonly array $servers = [],
    public readonly ?array $checkedServer = NULL,
    public readonly array $databaseBackend = ['installed' => TRUE, 'installable' => TRUE],
    public readonly array $pathConflicts = [],
    public readonly array $existingIds = ['server' => [], 'index' => [], 'view' => [], 'block' => []],
    public readonly ?array $coreIndex = NULL,
    public readonly array $themeStyling = [],
    public readonly array $routeReferences = [],
    public readonly array $themeCompat = ['installed' => FALSE, 'available' => TRUE],
  ) {}

  /**
   * Returns the page that serves /search and blocks without a page, if any.
   */
  public function defaultPageId(): ?string {
    foreach ($this->pages as $id => $page) {
      if ($page['default']) {
        return $id;
      }
    }
    return NULL;
  }

  /**
   * Returns the snapshot as plain values for JSON and YAML output.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function values(): array {
    return get_object_vars($this);
  }

}
