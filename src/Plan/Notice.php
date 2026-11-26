<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Plan;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One finding in a plan or a preflight check.
 *
 * The code is a stable identifier for tests, scripts and the JSON output; the
 * message is for people.
 */
final class Notice {

  /**
   * Constructs a notice.
   *
   * @param \Drupal\search_api_switch\Plan\Severity $severity
   *   How much it matters.
   * @param string $code
   *   A stable machine-readable code, such as "path_conflict".
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $message
   *   The explanation.
   * @param string $subject
   *   What the notice is about (a page, block or config name), or ''.
   * @param bool $volatile
   *   Whether the finding changes with content rather than configuration,
   *   such as indexing progress. Volatile findings are shown but left out of
   *   the plan fingerprint, so an editor saving a node between review and
   *   apply does not invalidate the reviewed plan.
   */
  public function __construct(
    public readonly Severity $severity,
    public readonly string $code,
    public readonly TranslatableMarkup|string $message,
    public readonly string $subject = '',
    public readonly bool $volatile = FALSE,
  ) {}

  /**
   * Returns the notice as plain values for JSON and YAML output.
   *
   * @return array{severity: string, code: string, subject: string, message: string}
   *   The values.
   */
  public function values(): array {
    return [
      'severity' => $this->severity->value,
      'code' => $this->code,
      'subject' => $this->subject,
      'message' => (string) $this->message,
    ];
  }

}
