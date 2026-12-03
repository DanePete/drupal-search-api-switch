<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_test\Hook;

use Drupal\block\BlockInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Makes saving one block fail, to test a cutover that stops half-way.
 *
 * The state key "search_api_switch_test.fail_block_save" holds the block ID
 * and the status whose save fails, such as ['id' => 'acme', 'status' => TRUE]
 * for enabling block "acme".
 */
class SwitchTestHooks {

  /**
   * Constructs the hooks.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for block.
   */
  #[Hook('block_presave')]
  public function blockPresave(BlockInterface $block): void {
    $fail = $this->state->get('search_api_switch_test.fail_block_save');
    if (is_array($fail) && ($fail['id'] ?? NULL) === $block->id() && ($fail['status'] ?? NULL) === $block->status()) {
      throw new \RuntimeException('Simulated failure while saving block ' . $block->id() . '.');
    }
  }

}
