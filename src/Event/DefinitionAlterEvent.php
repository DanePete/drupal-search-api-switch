<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Event;

use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules adjust an entity the switch is about to create.
 */
final class DefinitionAlterEvent extends Event {

  public const SERVER = 'server';
  public const INDEX = 'index';
  public const VIEW = 'view';
  public const BLOCK = 'block';

  /**
   * Constructs the event.
   *
   * @param string $kind
   *   One of the class constants.
   * @param array<string, mixed> $values
   *   The entity values.
   * @param array<string, mixed> $context
   *   What the values were built from: for a view the page plan ("page"),
   *   for a block the block plan ("block").
   */
  public function __construct(
    public readonly string $kind,
    protected array $values,
    public readonly array $context = [],
  ) {}

  /**
   * Returns the entity values.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function getValues(): array {
    return $this->values;
  }

  /**
   * Replaces the entity values. The ID must not change.
   *
   * @param array<string, mixed> $values
   *   The values.
   */
  public function setValues(array $values): void {
    if (($values['id'] ?? NULL) !== ($this->values['id'] ?? NULL)) {
      throw new \InvalidArgumentException('The ID of an entity the switch creates cannot be changed: the plan and the ledger refer to it.');
    }
    $this->values = $values;
  }

}
