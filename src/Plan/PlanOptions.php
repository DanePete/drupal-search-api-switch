<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

/**
 * The choices an operator makes before a plan is built.
 *
 * Kept as a small immutable value so the same options produce the same plan
 * (and fingerprint) in the UI, in Drush and when the plan is re-checked
 * immediately before it is applied.
 */
final class PlanOptions {

  public const LANGUAGE_ALL = 'all';
  public const LANGUAGE_CURRENT = 'current';

  /**
   * Constructs the options.
   *
   * @param string $server
   *   An existing Search API server ID, or an empty string to create a
   *   database server.
   * @param list<string>|null $pages
   *   Core search page IDs to migrate, or NULL for every enabled content
   *   page.
   * @param string $language
   *   The language mode: "all" returns results in every language (as core
   *   does), "current" only in the current content language.
   * @param bool $searchRoot
   *   Whether the default page's view also answers on /search, which core
   *   redirects to the default search page.
   */
  public function __construct(
    public readonly string $server = '',
    public readonly ?array $pages = NULL,
    public readonly string $language = self::LANGUAGE_ALL,
    public readonly bool $searchRoot = TRUE,
  ) {
    if (!in_array($language, [self::LANGUAGE_ALL, self::LANGUAGE_CURRENT], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown language mode "%s".', $language));
    }
  }

  /**
   * Creates options from loosely typed input (form values, Drush options).
   *
   * @param array<string, mixed> $values
   *   Keys: server, pages (array, comma-separated string, or NULL for every
   *   enabled content page), language, search_root.
   *
   * @return self
   *   The options.
   */
  public static function fromValues(array $values): self {
    $pages = $values['pages'] ?? NULL;
    if (is_string($pages)) {
      $pages = $pages === '' ? NULL : preg_split('/\s*,\s*/', trim($pages), -1, PREG_SPLIT_NO_EMPTY);
    }
    // NULL means "every enabled content page"; an empty list means none.
    if (is_array($pages)) {
      $pages = array_values(array_unique(array_filter(array_map('strval', $pages), static fn (string $page): bool => $page !== '')));
      sort($pages);
    }
    else {
      $pages = NULL;
    }
    $search_root = $values['search_root'] ?? TRUE;
    return new self(
      server: trim((string) ($values['server'] ?? '')),
      pages: $pages,
      language: (string) ($values['language'] ?? self::LANGUAGE_ALL),
      searchRoot: filter_var($search_root, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? TRUE,
    );
  }

  /**
   * Returns the options as plain values, in the ledger's schema shape.
   *
   * @return array{server: string, pages: list<string>|null, language: string, search_root: bool}
   *   The values.
   */
  public function values(): array {
    return [
      'server' => $this->server,
      'pages' => $this->pages,
      'language' => $this->language,
      'search_root' => $this->searchRoot,
    ];
  }

}
