<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_test;

use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\State\StateInterface;

/**
 * Refuses uninstalls that state flags say a site module objects to.
 *
 * "search_api_switch_test.keep_search" refuses Search, as a site module that
 * still needs core Search would. "search_api_switch_test.keep_module" names
 * any other module to refuse.
 */
class TestUninstallValidator implements ModuleUninstallValidatorInterface {

  /**
   * Constructs the validator.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    if ($module === 'search' && $this->state->get('search_api_switch_test.keep_search')) {
      return ['Acme reports still read the core search index'];
    }
    if ($module === $this->state->get('search_api_switch_test.keep_module')) {
      return ['Acme archive still uses it'];
    }
    return [];
  }

}
