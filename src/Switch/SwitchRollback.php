<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\block\BlockInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\Severity;
use Drupal\search_api_switch\Verify\SwitchVerifier;
use Psr\Log\LoggerInterface;

/**
 * Undoes a switch: removes what it created and restores what it disabled.
 *
 * The rules that keep a rollback from destroying anyone else's work:
 * - only configuration in the ledger is deleted, and only while it still has
 *   the UUID the switch gave it;
 * - configuration edited since the switch wrote it is kept unless forced,
 *   except replacement blocks, which only work with the view being removed;
 * - nothing is deleted while configuration the switch did not create depends
 *   on it (a view someone built on the index, an index on the server), and
 *   this one cannot be forced. "Did not create" is decided by UUID, not by
 *   name: a site builder's view rebuilt under the switch's machine name is
 *   theirs;
 * - a core page or block is only re-enabled if it is still in the state the
 *   switch left it in;
 * - what replaced a core page or block that has since been deleted is kept
 *   unless forced, since nothing would take its place.
 */
class SwitchRollback {

  use StringTranslationTrait;

  /**
   * Deletion order: dependents before what they depend on.
   */
  protected const ORDER = ['block' => 0, 'view' => 1, 'index' => 2, 'server' => 3];

  /**
   * Constructs the rollback service.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected SwitchVerifier $verifier,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigManagerInterface $configManager,
    protected ModuleInstallerInterface $moduleInstaller,
    protected ModuleHandlerInterface $moduleHandler,
    protected RouteBuilderInterface $routeBuilder,
    protected LockBackendInterface $lock,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Checks what a rollback would do and whether it can.
   *
   * @param bool $force
   *   Whether to also delete configuration edited since the switch made it.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   Findings; any error stops the rollback.
   */
  public function checks(bool $force): array {
    $stage = $this->ledger->stage();
    if ($stage === SwitchLedger::STAGE_IDLE) {
      return [new Notice(Severity::Error, 'nothing_to_roll_back', $this->t('No switch has been applied.'))];
    }
    if ($stage === SwitchLedger::STAGE_FINALIZED) {
      return [new Notice(Severity::Error, 'finalized', $this->t('Core Search has been uninstalled, which deleted its pages, blocks and index, so the switch cannot be rolled back. Reinstall Search and recreate its pages by hand if you need it again.'))];
    }

    $checks = [];
    $delete = [];
    foreach ($this->sortedCreated() as $name => $record) {
      switch ($this->ledger->ownership($name)) {
        case SwitchLedger::MISSING:
          $checks[] = new Notice(Severity::Info, 'already_deleted', $this->t('%name was already deleted.', ['%name' => $name]), $name);
          break;

        case SwitchLedger::REPLACED:
          $checks[] = new Notice(Severity::Warning, 'replaced', $this->t('%name has been replaced by different configuration with the same name, which is kept.', ['%name' => $name]), $name);
          break;

        case SwitchLedger::CHANGED:
          // A replacement block is useless without the switch's view, and
          // deleting the view deletes the blocks of its form anyway: moving
          // or relabelling one is not work worth keeping.
          if ($record['kind'] === 'block') {
            $checks[] = new Notice(Severity::Warning, 'changed_block', $this->t('Block %name was edited since the switch placed it; it is deleted anyway because it only works with the view being removed.', ['%name' => $name]), $name);
            $delete[] = $name;
          }
          elseif ($force) {
            $checks[] = new Notice(Severity::Warning, 'changed_deleted', $this->t('%name was edited since the switch created it; it is deleted with those edits.', ['%name' => $name]), $name);
            $delete[] = $name;
          }
          else {
            $checks[] = new Notice(Severity::Error, 'changed', $this->t('%name was edited since the switch created it. Roll back with the option to delete edited configuration, or undo the edits first.', ['%name' => $name]), $name);
          }
          break;

        default:
          $checks[] = new Notice(Severity::Info, 'delete', $this->t('%name will be deleted.', ['%name' => $name]), $name);
          $delete[] = $name;
      }
    }

    // Deleting config cascades to whatever depends on it. Anything in that
    // cascade that is not the very object the switch created (same UUID)
    // belongs to someone else, even when it has the name of something the
    // switch made. The switch's own objects in the cascade are either being
    // deleted anyway or already stop the rollback as edited.
    $affected = $delete === [] ? ['update' => [], 'delete' => []] : $this->configManager->getConfigEntitiesToChangeOnDependencyRemoval('config', $delete, FALSE);
    foreach (['delete', 'update'] as $operation) {
      foreach ($affected[$operation] as $entity) {
        if ($this->ledger->isOwn($entity)) {
          continue;
        }
        $name = $entity->getConfigDependencyName();
        $replaced = isset($this->ledger->created()[$name]);
        $checks[] = new Notice(Severity::Error, 'dependent', match (TRUE) {
          $replaced && $operation === 'delete' => $this->t('%name is not the configuration the switch created: it was replaced by configuration with the same name, which depends on what the switch created and would be deleted with it. Remove that dependency (or %name) first.', ['%name' => $name]),
          $operation === 'delete' => $this->t('%name depends on configuration the switch created and would be deleted with it. Remove that dependency (or %name) first.', ['%name' => $name]),
          default => $this->t('%name depends on configuration the switch created and would be changed. Remove that dependency first.', ['%name' => $name]),
        }, $name);
      }
    }

    foreach ($this->ledger->modified() as $name => $record) {
      $entity = $this->loadByConfigName($name);
      if ($entity === NULL) {
        $checks[] = $this->goneNotice($name, $delete, $force);
      }
      elseif ($entity->uuid() !== $record['uuid'] || $entity->status() !== $record['status_after']) {
        $checks[] = new Notice(Severity::Info, 'restore_skipped', $this->t('%name has been changed since the switch disabled it, so it is left as it is.', ['%name' => $name]), $name);
      }
      else {
        $checks[] = new Notice(Severity::Info, 'restore', $this->t('%name will be re-enabled.', ['%name' => $name]), $name);
      }
    }

    foreach ($this->ledger->installedModules() as $module) {
      $checks[] = $this->moduleIsUnused($module, $delete)
        ? new Notice(Severity::Info, 'uninstall_module', $this->t('The %module module, which the switch installed, will be uninstalled.', ['%module' => $module]), $module)
        : new Notice(Severity::Info, 'keep_module', $this->t('The %module module, which the switch installed, is now used by other configuration and is kept.', ['%module' => $module]), $module);
    }
    return $checks;
  }

  /**
   * Rolls back.
   *
   * @return list<\Drupal\search_api_switch\Plan\Notice>
   *   What could not be finished after the rollback itself succeeded, such
   *   as a module the switch installed that could not be uninstalled.
   *
   * @throws \Drupal\search_api_switch\Exception\SwitchException
   *   When a check fails; nothing has been changed then.
   */
  public function execute(bool $force): array {
    if (!$this->lock->acquire('search_api_switch')) {
      throw SwitchException::because($this->t('Another switch operation is running. Try again in a moment.'));
    }
    try {
      $errors = array_filter($this->checks($force), static fn (Notice $notice): bool => $notice->severity === Severity::Error);
      if ($errors !== []) {
        throw SwitchException::because($this->t('Rollback refused: @errors', ['@errors' => implode(' ', array_map(static fn (Notice $notice): string => (string) $notice->message, $errors))]));
      }

      // Restore core first, so the site has search again before the new
      // pages go away.
      foreach ($this->ledger->modified() as $name => $record) {
        $entity = $this->loadByConfigName($name);
        if ($entity !== NULL && $entity->uuid() === $record['uuid'] && $entity->status() === $record['status_after']) {
          $entity->setStatus($record['status_before'])->save();
        }
      }

      $deleted = [];
      foreach ($this->sortedCreated() as $name => $record) {
        $state = $this->ledger->ownership($name);
        if ($state === SwitchLedger::OWNED || ($state === SwitchLedger::CHANGED && ($force || $record['kind'] === 'block'))) {
          $entity = $this->loadByConfigName($name);
          $entity?->delete();
          $deleted[] = $name;
        }
      }

      $modules = array_values(array_filter(
        $this->ledger->installedModules(),
        fn (string $module): bool => $this->moduleHandler->moduleExists($module) && $this->moduleIsUnused($module, []),
      ));
      $this->ledger->reset();
      $this->verifier->clear();
      $this->routeBuilder->rebuildIfNeeded();
      $this->logger->notice('Rolled back the search switch: @count configuration items deleted.', ['@count' => count($deleted)]);
      // Last: uninstalling rebuilds the container, after which this
      // service's dependencies are stale. The rollback itself is done by
      // now, so a module that cannot go is reported, not thrown.
      // One at a time, so one module that cannot go keeps no other.
      $after = [];
      foreach ($modules as $module) {
        try {
          $uninstalled = $this->moduleInstaller->uninstall([$module], FALSE);
          $reason = $uninstalled ? '' : (string) $this->t('other installed modules depend on it');
        }
        catch (\Throwable $e) {
          $uninstalled = FALSE;
          $reason = $e->getMessage();
        }
        if (!$uninstalled) {
          $this->logger->warning('After rolling back, @module could not be uninstalled: @reason', [
            '@module' => $module,
            '@reason' => $reason,
          ]);
          $after[] = new Notice(Severity::Warning, 'module_kept', $this->t('The switch was rolled back, but the %module module, which it installed, could not be uninstalled: @reason. Uninstall it yourself if it is not needed.', [
            '%module' => $module,
            '@reason' => $reason,
          ]), $module);
        }
      }
      return $after;
    }
    finally {
      $this->lock->release('search_api_switch');
    }
  }

  /**
   * Explains what rolling back means for a core page or block that is gone.
   *
   * Deleting a core block or page the switch disabled is ordinary clean-up
   * after cutover. Rolling back cannot bring it back, so deleting what
   * replaced it would leave that place in the theme without a search form,
   * or the page's path without a search: that needs the operator's word.
   *
   * @param string $name
   *   The configuration name of the core block or page.
   * @param list<string> $delete
   *   What the rollback would delete.
   * @param bool $force
   *   Whether the operator asked to delete anyway.
   */
  protected function goneNotice(string $name, array $delete, bool $force): Notice {
    $severity = $force ? Severity::Warning : Severity::Error;
    foreach ($this->ledger->created() as $created => $record) {
      if ($record['kind'] !== 'block' || $record['source'] !== $name || !in_array($created, $delete, TRUE)) {
        continue;
      }
      $replacement = $this->loadByConfigName($created);
      $args = [
        '%name' => $name,
        '%replacement' => $created,
        '%theme' => $replacement instanceof BlockInterface ? $replacement->getTheme() : '',
      ];
      return new Notice($severity, 'restore_gone_replacement', $force
        ? $this->t('Core search block %name was deleted after the switch disabled it, so rolling back deletes its replacement %replacement and leaves no search form in its place in the %theme theme. Place a core search form block there afterwards if you want one.', $args)
        : $this->t('Core search block %name was deleted after the switch disabled it. Rolling back would delete its replacement %replacement and leave no search form in its place in the %theme theme. Place a core search form block where you want one and delete %replacement yourself, then roll back; or roll back with the option to delete edited configuration (--force in Drush) to remove it anyway.', $args), $name);
    }
    foreach ($this->ledger->pages() as $page) {
      if ('search.page.' . $page['page'] !== $name || !in_array('views.view.' . $page['view'], $delete, TRUE)) {
        continue;
      }
      $args = ['%name' => $name, '%view' => 'views.view.' . $page['view'], '@path' => $page['path']];
      return new Notice($severity, 'restore_gone_replacement', $force
        ? $this->t('Core search page %name was deleted after the switch disabled it, so rolling back deletes view %view and nothing answers on /@path any more. Create a search page there afterwards if you want one.', $args)
        : $this->t('Core search page %name was deleted after the switch disabled it. Rolling back would delete view %view, and nothing would answer on /@path any more. Create the search page again, then roll back; or roll back with the option to delete edited configuration (--force in Drush) to remove the view anyway.', $args), $name);
    }
    return new Notice(Severity::Info, 'restore_gone', $this->t('%name, which the switch disabled, no longer exists.', ['%name' => $name]), $name);
  }

  /**
   * Returns the created records in deletion order.
   *
   * @return array<string, array{name: string, kind: string, uuid: string, hash: string, source: string}>
   *   The records.
   */
  protected function sortedCreated(): array {
    $created = $this->ledger->created();
    uasort($created, static fn (array $a, array $b): int => self::sortKey($a) <=> self::sortKey($b));
    return $created;
  }

  /**
   * Returns the deletion sort key of a created record.
   *
   * @param array{name: string, kind: string} $record
   *   The record.
   *
   * @return array{0: int, 1: string}
   *   The key.
   */
  protected static function sortKey(array $record): array {
    return [self::ORDER[$record['kind']] ?? 9, $record['name']];
  }

  /**
   * Whether nothing but configuration about to be deleted depends on a module.
   *
   * @param string $module
   *   The module.
   * @param list<string> $deleting
   *   Config names the rollback is about to delete (or already deleted).
   */
  protected function moduleIsUnused(string $module, array $deleting): bool {
    if (!$this->moduleHandler->moduleExists($module)) {
      return TRUE;
    }
    $affected = $this->configManager->getConfigEntitiesToChangeOnDependencyRemoval('module', [$module], FALSE);
    foreach (array_merge($affected['delete'], $affected['update']) as $entity) {
      if (!in_array($entity->getConfigDependencyName(), $deleting, TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Loads a config entity by its full configuration name.
   */
  protected function loadByConfigName(string $name): ?ConfigEntityInterface {
    $entity_type_id = $this->configManager->getEntityTypeIdByName($name);
    if ($entity_type_id === NULL || !$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return NULL;
    }
    $definition = $this->entityTypeManager->getDefinition($entity_type_id);
    if (!$definition instanceof ConfigEntityTypeInterface) {
      return NULL;
    }
    $prefix = $definition->getConfigPrefix() . '.';
    $entity = $this->entityTypeManager->getStorage($entity_type_id)->load(substr($name, strlen($prefix)));
    return $entity instanceof ConfigEntityInterface ? $entity : NULL;
  }

}
