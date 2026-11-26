<?php

declare(strict_types=1);

namespace Drupal\search_api_switch;

use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Extension\ConfigImportModuleUninstallValidatorInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\search_api_switch\Switch\SwitchLedger;

/**
 * Stops uninstalls that would strand a half-finished switch.
 *
 * Between apply and cutover the new views and blocks are disabled while core
 * Search still serves visitors. Uninstalling Search then would leave the site
 * without search; uninstalling this module would lose the record a rollback
 * needs. After cutover Search may go (that finishes the switch), but this
 * module may not while Search is still installed: the core pages are only
 * disabled, and the record is what restores them.
 */
class SwitchUninstallValidator implements ConfigImportModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  /**
   * Constructs the validator.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    TranslationInterface $string_translation,
    protected ?ModuleHandlerInterface $moduleHandler = NULL,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    $stage = $this->ledger->stage();
    if ($module === 'search_api_switch' && $stage === SwitchLedger::STAGE_CUTOVER && $this->moduleHandler?->moduleExists('search')) {
      return [
        (string) $this->t('The site is cut over to Search API, but core Search is still installed with its switched pages disabled. Uninstalling Search API Switch now would lose the record that restores them. Finish the switch by uninstalling Search, or roll it back first'),
      ];
    }
    return array_map('strval', $this->reasons((string) $module, $stage));
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigImport(string $module, StorageInterface $source_storage): array {
    // A deployment carries the ledger with the configuration it describes,
    // so the stage being imported is the one that counts.
    if ($module !== 'search') {
      return [];
    }
    $ledger = $source_storage->read(SwitchLedger::CONFIG);
    return array_map('strval', $this->reasons($module, is_array($ledger) ? (string) ($ledger['stage'] ?? '') : ''));
  }

  /**
   * Returns the reasons a module cannot be uninstalled at a stage.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Reasons, without trailing punctuation as core expects.
   */
  protected function reasons(string $module, string $stage): array {
    if (!in_array($stage, [SwitchLedger::STAGE_APPLYING, SwitchLedger::STAGE_APPLIED], TRUE)) {
      return [];
    }
    return match ($module) {
      'search' => [
        $this->t('Search API Switch has applied a plan that is not cut over yet, so core Search still serves visitors. Cut over first (it can uninstall Search for you) or roll the switch back'),
      ],
      'search_api_switch' => [
        $this->t('A switch to Search API is in progress. Cut over or roll it back first, so nothing it created is left behind unrecorded'),
      ],
      default => [],
    };
  }

}
