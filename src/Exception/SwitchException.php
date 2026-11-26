<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Exception;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Thrown when a switch operation refuses to go ahead or fails.
 *
 * The exception message stays in English for logs and stack traces; the
 * reason, in the operator's language, is kept alongside for the UI and Drush.
 */
class SwitchException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $reason
   *   Why the operation stopped.
   */
  final public function __construct(protected TranslatableMarkup|string $reason) {
    $message = $reason instanceof TranslatableMarkup
      ? (string) new FormattableMarkup($reason->getUntranslatedString(), $reason->getArguments())
      : $reason;
    parent::__construct(strip_tags($message));
  }

  /**
   * Creates the exception from a reason for the operator.
   */
  public static function because(TranslatableMarkup|string $reason): static {
    return new static($reason);
  }

  /**
   * Returns the reason, translated for the operator.
   */
  public function reason(): TranslatableMarkup|string {
    return $this->reason;
  }

}
