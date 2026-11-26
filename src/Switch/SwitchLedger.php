<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanBuilder;

/**
 * The record of everything a switch created or changed.
 *
 * Rollback trusts this record, not guesses: it only touches configuration
 * listed here, only while that configuration still has the UUID it had when
 * the switch wrote it, and (unless forced) only while its content hash shows
 * nobody edited it since. That is how a rollback removes exactly what the
 * switch made and nothing a site builder added or changed later. The hash
 * covers the configuration's translations too, which go with it on delete.
 */
class SwitchLedger {

  public const CONFIG = 'search_api_switch.ledger';

  public const STAGE_IDLE = '';
  public const STAGE_APPLYING = 'applying';
  public const STAGE_APPLIED = 'applied';
  public const STAGE_CUTOVER = 'cutover';
  public const STAGE_FINALIZED = 'finalized';

  public const OWNED = 'owned';
  public const MISSING = 'missing';
  public const REPLACED = 'replaced';
  public const CHANGED = 'changed';

  /**
   * Keys that change without anyone editing the configuration.
   *
   * UUIDs are compared separately; "_core" and dependencies are recomputed by
   * core on every save; Views recomputes each display's cache metadata.
   */
  protected const VOLATILE_KEYS = ['uuid', '_core', 'dependencies'];

  /**
   * Constructs the ledger.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected ?StorageInterface $configStorage = NULL,
  ) {}

  /**
   * Returns the current stage, one of the STAGE_* constants.
   */
  public function stage(): string {
    return (string) $this->configFactory->get(self::CONFIG)->get('stage');
  }

  /**
   * Whether a switch has been applied (fully or partly) and not rolled back.
   */
  public function isActive(): bool {
    return in_array($this->stage(), [self::STAGE_APPLYING, self::STAGE_APPLIED, self::STAGE_CUTOVER], TRUE);
  }

  /**
   * Returns one ledger value.
   */
  public function get(string $key): mixed {
    return $this->configFactory->get(self::CONFIG)->get($key);
  }

  /**
   * Starts a new record for a plan that is about to be applied.
   *
   * @param \Drupal\search_api_switch\Plan\Plan $plan
   *   The plan.
   * @param string $run
   *   An identifier of this apply run. Every later operation of the run
   *   checks it, so a run cannot write into a record that a rollback (and
   *   perhaps another apply) started over in the meantime.
   */
  public function begin(Plan $plan, string $run = ''): void {
    $pages = [];
    foreach ($plan->migratedPages() as $page) {
      $pages[] = [
        'page' => $page['id'],
        'plugin' => $page['plugin'],
        'view' => $page['view'],
        'path' => $page['paths'][0],
        'search_root' => count($page['paths']) > 1,
        'default' => $page['default'],
      ];
    }
    $this->configFactory->getEditable(self::CONFIG)
      ->set('stage', self::STAGE_APPLYING)
      ->set('fingerprint', $plan->fingerprint())
      ->set('run', $run)
      ->set('applied', $this->time->getRequestTime())
      ->set('cutover', 0)
      ->set('options', $plan->options->values())
      ->set('server', $plan->server['id'])
      ->set('index', $plan->index['id'])
      ->set('pages', $pages)
      ->set('created', [])
      ->set('modified', [])
      ->set('installed_modules', [])
      ->save();
  }

  /**
   * Moves the record to another stage.
   */
  public function setStage(string $stage): void {
    $config = $this->configFactory->getEditable(self::CONFIG)->set('stage', $stage);
    if ($stage === self::STAGE_CUTOVER) {
      $config->set('cutover', $this->time->getRequestTime());
    }
    $config->save();
  }

  /**
   * Records configuration the switch just created.
   */
  public function recordCreated(ConfigEntityInterface $entity, string $kind, string $source = ''): void {
    $name = $entity->getConfigDependencyName();
    $created = $this->created();
    $created[$name] = [
      'name' => $name,
      'kind' => $kind,
      'uuid' => (string) $entity->uuid(),
      'hash' => $this->hash($name),
      'source' => $source,
    ];
    $this->saveList('created', $created);
  }

  /**
   * Updates the stored hash after the switch itself changed its own config.
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The configuration the switch just saved.
   * @param bool $was_owned
   *   Whether it was unchanged before the switch wrote it. If someone else
   *   had edited it, it must stay "changed", so a later rollback still asks
   *   before deleting their edits.
   */
  public function refresh(ConfigEntityInterface $entity, bool $was_owned = TRUE): void {
    $name = $entity->getConfigDependencyName();
    $created = $this->created();
    if (isset($created[$name])) {
      $created[$name]['hash'] = $was_owned ? $this->hash($name) : '';
      $this->saveList('created', $created);
    }
  }

  /**
   * Records a status change the switch made to configuration it did not make.
   */
  public function recordModified(ConfigEntityInterface $entity, bool $before, bool $after): void {
    $name = $entity->getConfigDependencyName();
    $modified = $this->modified();
    // Keep the first "before": that is the state a rollback must restore.
    $modified[$name] = [
      'name' => $name,
      'uuid' => (string) $entity->uuid(),
      'status_before' => $modified[$name]['status_before'] ?? $before,
      'status_after' => $after,
    ];
    $this->saveList('modified', $modified);
  }

  /**
   * Forgets the status changes; used when the changed config no longer exists.
   */
  public function clearModified(): void {
    $this->saveList('modified', []);
  }

  /**
   * Records a module the switch installed.
   */
  public function recordInstalledModule(string $module): void {
    $modules = $this->installedModules();
    if (!in_array($module, $modules, TRUE)) {
      $modules[] = $module;
    }
    $this->configFactory->getEditable(self::CONFIG)->set('installed_modules', $modules)->save();
  }

  /**
   * Returns created configuration records keyed by config name.
   *
   * @return array<string, array{name: string, kind: string, uuid: string, hash: string, source: string}>
   *   The records.
   */
  public function created(): array {
    $records = [];
    foreach ($this->keyed('created') as $name => $record) {
      $records[$name] = [
        'name' => $name,
        'kind' => (string) ($record['kind'] ?? ''),
        'uuid' => (string) ($record['uuid'] ?? ''),
        'hash' => (string) ($record['hash'] ?? ''),
        'source' => (string) ($record['source'] ?? ''),
      ];
    }
    return $records;
  }

  /**
   * Returns status change records keyed by config name.
   *
   * @return array<string, array{name: string, uuid: string, status_before: bool, status_after: bool}>
   *   The records.
   */
  public function modified(): array {
    $records = [];
    foreach ($this->keyed('modified') as $name => $record) {
      $records[$name] = [
        'name' => $name,
        'uuid' => (string) ($record['uuid'] ?? ''),
        'status_before' => (bool) ($record['status_before'] ?? FALSE),
        'status_after' => (bool) ($record['status_after'] ?? FALSE),
      ];
    }
    return $records;
  }

  /**
   * Returns the modules the switch installed.
   *
   * @return list<string>
   *   Module names.
   */
  public function installedModules(): array {
    return array_values(array_map('strval', (array) $this->get('installed_modules')));
  }

  /**
   * Returns the migrated pages.
   *
   * @return list<array{page: string, plugin: string, view: string, path: string, search_root: bool, default: bool}>
   *   The pages.
   */
  public function pages(): array {
    $pages = [];
    foreach ((array) $this->get('pages') as $page) {
      if (is_array($page)) {
        $pages[] = [
          'page' => (string) ($page['page'] ?? ''),
          'plugin' => (string) ($page['plugin'] ?? 'node_search'),
          'view' => (string) ($page['view'] ?? ''),
          'path' => (string) ($page['path'] ?? ''),
          'search_root' => (bool) ($page['search_root'] ?? FALSE),
          'default' => (bool) ($page['default'] ?? FALSE),
        ];
      }
    }
    return $pages;
  }

  /**
   * Whether an apply run still owns the record.
   */
  public function isRun(string $run): bool {
    return $this->stage() === self::STAGE_APPLYING && hash_equals((string) $this->get('run'), $run);
  }

  /**
   * Returns the first switched page core can be compared with, if any.
   *
   * Google-backed pages are never queried: that would call Google.
   *
   * @return array{page: string, plugin: string, view: string, path: string, search_root: bool, default: bool}|null
   *   The page.
   */
  public function comparablePage(): ?array {
    foreach ($this->pages() as $page) {
      if ($page['plugin'] === PlanBuilder::NODE_PLUGIN) {
        return $page;
      }
    }
    return NULL;
  }

  /**
   * Says whether created configuration is still the switch's own.
   *
   * @return string
   *   OWNED, MISSING (deleted), REPLACED (same name, another UUID) or CHANGED
   *   (edited since the switch last wrote it).
   */
  public function ownership(string $name): string {
    $record = $this->created()[$name] ?? NULL;
    $data = $this->configFactory->getEditable($name)->getRawData();
    if ($record === NULL || $data === []) {
      return self::MISSING;
    }
    if (($data['uuid'] ?? NULL) !== $record['uuid']) {
      return self::REPLACED;
    }
    return $this->hash($name) === $record['hash'] ? self::OWNED : self::CHANGED;
  }

  /**
   * Says whether a loaded entity is the very object the switch created.
   *
   * Matching names are not enough: a site builder may have deleted the
   * switch's view and built their own under the same machine name.
   */
  public function isOwn(ConfigEntityInterface $entity): bool {
    $record = $this->created()[$entity->getConfigDependencyName()] ?? NULL;
    return $record !== NULL && $record['uuid'] !== '' && $record['uuid'] === (string) $entity->uuid();
  }

  /**
   * Clears the record after a rollback.
   */
  public function reset(): void {
    $this->configFactory->getEditable(self::CONFIG)
      ->set('stage', self::STAGE_IDLE)
      ->set('fingerprint', '')
      ->set('run', '')
      ->set('applied', 0)
      ->set('cutover', 0)
      ->set('options', ['server' => '', 'pages' => NULL, 'language' => 'all', 'search_root' => TRUE])
      ->set('server', '')
      ->set('index', '')
      ->set('pages', [])
      ->set('created', [])
      ->set('modified', [])
      ->set('installed_modules', [])
      ->save();
  }

  /**
   * Hashes stored configuration and its translations.
   *
   * Keys that change on their own are ignored. Translations (the language
   * override collections) are included, because deleting configuration
   * deletes its translations too: an edited translation is an edit.
   */
  public function hash(string $name): string {
    $hash = self::hashData($this->configFactory->getEditable($name)->getRawData());
    $translations = $this->translations($name);
    return $translations === [] ? $hash : hash('sha256', $hash . json_encode(Plan::normalize($translations), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
  }

  /**
   * Returns the stored translations of a configuration object.
   *
   * @return array<string, array<mixed>>
   *   Override data keyed by collection ("language.de"); none when nothing
   *   is translated or the storage is unknown.
   */
  public function translations(string $name): array {
    $translations = [];
    if ($this->configStorage === NULL) {
      return $translations;
    }
    foreach ($this->configStorage->getAllCollectionNames() as $collection) {
      if (str_starts_with($collection, 'language.')) {
        $data = $this->configStorage->createCollection($collection)->read($name);
        if (is_array($data) && $data !== []) {
          $translations[$collection] = $data;
        }
      }
    }
    ksort($translations);
    return $translations;
  }

  /**
   * Compares the stage recorded here with the one a sync directory holds.
   *
   * A site that applies or cuts over on production and then deploys a sync
   * directory exported before that would have the import undo the switch.
   *
   * @return string|null
   *   The stage in the sync directory ('' when it holds no ledger, or an
   *   idle one) when it differs from the active stage; NULL when they agree
   *   or the directory holds no export at all.
   */
  public function syncStage(StorageInterface $sync): ?string {
    if (!$sync->exists('core.extension')) {
      return NULL;
    }
    $ledger = $sync->read(self::CONFIG);
    $stage = is_array($ledger) ? (string) ($ledger['stage'] ?? '') : '';
    return $stage === $this->stage() ? NULL : $stage;
  }

  /**
   * Hashes configuration data, ignoring keys that change on their own.
   *
   * @param array<string, mixed> $data
   *   Raw configuration data.
   */
  public static function hashData(array $data): string {
    foreach (self::VOLATILE_KEYS as $key) {
      unset($data[$key]);
    }
    if (isset($data['display']) && is_array($data['display'])) {
      foreach ($data['display'] as $id => $display) {
        if (is_array($display)) {
          unset($data['display'][$id]['cache_metadata']);
        }
      }
    }
    return hash('sha256', json_encode(Plan::normalize($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
  }

  /**
   * Reads a stored list as an array keyed by config name.
   *
   * @return array<string, array<string, mixed>>
   *   The records.
   */
  protected function keyed(string $key): array {
    $keyed = [];
    foreach ((array) $this->get($key) as $record) {
      if (is_array($record) && isset($record['name'])) {
        $keyed[(string) $record['name']] = $record;
      }
    }
    return $keyed;
  }

  /**
   * Saves a keyed list as the sequence the schema describes.
   *
   * @param string $key
   *   The ledger key.
   * @param array<string, array<string, mixed>> $records
   *   The records.
   */
  protected function saveList(string $key, array $records): void {
    $this->configFactory->getEditable(self::CONFIG)->set($key, array_values($records))->save();
  }

}
