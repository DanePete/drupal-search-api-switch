<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_backend_test\Hook;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Adjusts what Search API Database Search says it is compatible with.
 *
 * Search API 1.43, the newest release, runs on Drupal 12 (its main module
 * declares "^10.3 || ^11 || ^12"), but its Database Search submodule still
 * declares "^10.2 || ^11", so Drupal 12 refuses to install it. Search API's
 * development branch already declares "^12" for it. On Drupal 12 the tests
 * make it installable, as that branch does, so the switch can be tested end
 * to end on the database backend there. The state flag
 * "search_api_switch_backend_test.incompatible" does the opposite on any
 * version, to test what the switch does when the backend cannot be used.
 */
class BackendTestHooks {

  /**
   * Constructs the hooks.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_system_info_alter().
   *
   * @param array<string, mixed> $info
   *   The extension's info.
   * @param \Drupal\Core\Extension\Extension $file
   *   The extension.
   * @param string $type
   *   The extension type.
   */
  #[Hook('system_info_alter')]
  public function systemInfoAlter(array &$info, Extension $file, string $type): void {
    if ($type !== 'module' || $file->getName() !== 'search_api_db') {
      return;
    }
    if ($this->state->get('search_api_switch_backend_test.incompatible')) {
      $info['core_incompatible'] = TRUE;
    }
    elseif (!empty($info['core_incompatible']) && (int) \Drupal::VERSION >= 12) {
      $info['core_version_requirement'] .= ' || ^12';
      $info['core_incompatible'] = FALSE;
    }
  }

}
