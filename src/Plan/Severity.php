<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How much a plan notice or a preflight check matters.
 */
enum Severity: string {

  // Stops the operation: nothing is changed until it is resolved.
  case Error = 'error';
  // The operation can go ahead, but the result differs from core Search.
  case Warning = 'warning';
  // For the record; nothing to decide.
  case Info = 'info';

  /**
   * Returns a label that does not rely on color to carry its meaning.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Error => new TranslatableMarkup('Error'),
      self::Warning => new TranslatableMarkup('Warning'),
      self::Info => new TranslatableMarkup('Note'),
    };
  }

}
