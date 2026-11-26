<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\PlanStep;
use Drupal\search_api_switch\Plan\Severity;
use Drupal\search_api_switch\Switch\SwitchLedger;

/**
 * Render helpers shared by the switch's admin forms.
 *
 * Tables carry captions and text severity labels, so nothing is conveyed by
 * color alone; the classes only add Claro's color on top.
 */
trait SwitchRenderTrait {

  /**
   * Renders findings as a table, errors first.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $caption
   *   The table caption.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function noticeTable(array $notices, TranslatableMarkup $caption): array {
    $order = [Severity::Error->value => 0, Severity::Warning->value => 1, Severity::Info->value => 2];
    usort($notices, static fn (Notice $a, Notice $b): int => $order[$a->severity->value] <=> $order[$b->severity->value]);
    $rows = [];
    foreach ($notices as $notice) {
      $rows[] = [
        'class' => [
          'search-api-switch-notice',
          'search-api-switch-notice--' . $notice->severity->value,
          $this->severityClass($notice->severity),
        ],
        'data' => [
          ['data' => ['#markup' => '<strong>' . $notice->severity->label() . '</strong>']],
          ['data' => ['#markup' => (string) $notice->message]],
        ],
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $caption,
      '#header' => [$this->t('Severity'), $this->t('Finding')],
      '#rows' => $rows,
      '#empty' => $this->t('Nothing to report.'),
      '#attributes' => ['class' => ['search-api-switch-notices']],
    ];
  }

  /**
   * Renders steps as an ordered list.
   *
   * @param list<\Drupal\search_api_switch\Plan\PlanStep> $steps
   *   The steps.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The list heading.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function stepList(array $steps, TranslatableMarkup $title): array {
    return [
      '#theme' => 'item_list',
      '#list_type' => 'ol',
      '#title' => $title,
      '#items' => array_map(static fn (PlanStep $step): array => ['#markup' => (string) $step->summary], $steps),
      '#empty' => $this->t('Nothing.'),
    ];
  }

  /**
   * Returns a human label for an ownership state from the ledger.
   */
  protected function ownershipLabel(string $state): TranslatableMarkup {
    return match ($state) {
      SwitchLedger::OWNED => $this->t('Unchanged since the switch wrote it'),
      SwitchLedger::CHANGED => $this->t('Edited since the switch wrote it'),
      SwitchLedger::REPLACED => $this->t('Replaced by other configuration'),
      default => $this->t('Deleted'),
    };
  }

  /**
   * Returns a human label for a ledger stage.
   */
  protected function stageLabel(string $stage): TranslatableMarkup {
    return match ($stage) {
      SwitchLedger::STAGE_APPLYING => $this->t('Applying did not finish'),
      SwitchLedger::STAGE_APPLIED => $this->t('Applied: core Search still serves visitors'),
      SwitchLedger::STAGE_CUTOVER => $this->t('Cut over: Search API serves visitors'),
      SwitchLedger::STAGE_FINALIZED => $this->t('Finished: core Search is uninstalled'),
      default => $this->t('Not started'),
    };
  }

  /**
   * Returns Claro's message color class for a severity.
   */
  protected function severityClass(Severity $severity): string {
    return match ($severity) {
      Severity::Error => 'color-error',
      Severity::Warning => 'color-warning',
      Severity::Info => 'color-status',
    };
  }

  /**
   * Whether any finding is an error.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   */
  protected function hasErrors(array $notices): bool {
    foreach ($notices as $notice) {
      if ($notice->severity === Severity::Error) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
