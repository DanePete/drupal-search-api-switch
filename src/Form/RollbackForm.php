<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Switch\SwitchRollback;

/**
 * Rolls the switch back.
 */
class RollbackForm extends FormBase {

  use AutowireTrait;
  use SwitchRenderTrait;

  /**
   * Constructs the form.
   */
  public function __construct(
    protected SwitchRollback $rollback,
    protected SwitchLedger $ledger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_switch_rollback';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $stage = $this->ledger->stage();
    $form['stage'] = [
      '#type' => 'item',
      '#title' => $this->t('Status'),
      '#markup' => '<p role="status">' . $this->stageLabel($stage) . '</p>',
    ];
    if ($stage === SwitchLedger::STAGE_IDLE) {
      return $form;
    }
    $force = (bool) $form_state->getValue('force');
    $checks = $this->rollback->checks($force);
    $form['checks'] = $this->noticeTable($checks, $this->t('What rolling back will do'));
    if ($stage === SwitchLedger::STAGE_FINALIZED) {
      return $form;
    }
    $form['force'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also delete configuration that was edited after the switch created it'),
      '#description' => $this->t('Without this, rolling back refuses while a view or index the switch created has been edited, so those edits are never lost by accident, and while a core search block or page the switch replaced has been deleted, so its replacement is not removed with nothing in its place.'),
      '#default_value' => $force,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['review'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update the checks'),
      '#submit' => ['::review'],
      '#limit_validation_errors' => [['force']],
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Roll back'),
      '#button_type' => 'danger',
    ];
    return $form;
  }

  /**
   * Submit handler: shows the checks for the chosen option.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function review(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (($form_state->getTriggeringElement()['#parents'] ?? []) !== ['submit']) {
      return;
    }
    foreach ($this->rollback->checks((bool) $form_state->getValue('force')) as $notice) {
      if ($notice->severity->value === 'error') {
        $form_state->setErrorByName('force', $notice->message);
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $after = $this->rollback->execute((bool) $form_state->getValue('force'));
      $this->messenger()->addStatus($this->t('The switch was rolled back. Core Search serves visitors again.'));
      foreach ($after as $notice) {
        $this->messenger()->addWarning($notice->message);
      }
    }
    catch (SwitchException $e) {
      $this->messenger()->addError($e->reason());
    }
    catch (\Throwable $e) {
      $this->logger('search_api_switch')->error('Rollback failed: @type: @message', [
        '@type' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Rollback failed: @message See the site log; rolling back again finishes what is left.', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('search_api_switch.overview');
  }

}
