<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Switch\SwitchCutover;
use Drupal\search_api_switch\Switch\SwitchLedger;

/**
 * Confirms uninstalling core Search, which finishes the switch for good.
 *
 * Core's own pattern for irreversible steps: a page of its own that lists
 * what goes, and a confirmation.
 */
class UninstallSearchForm extends ConfirmFormBase {

  use AutowireTrait;
  use SwitchRenderTrait;

  /**
   * Constructs the form.
   */
  public function __construct(
    protected SwitchCutover $cutover,
    protected SwitchLedger $ledger,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_switch_uninstall_search';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Uninstall core Search and finish the switch?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t("This deletes the core search pages, their blocks and core's search index, and cannot be undone: the switch can no longer be rolled back. What the switch built stays.");
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Uninstall core Search');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('search_api_switch.overview');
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
    if ($this->ledger->stage() !== SwitchLedger::STAGE_CUTOVER || !$this->moduleHandler->moduleExists('search')) {
      $form['stage'] = [
        '#type' => 'item',
        '#title' => $this->t('Status'),
        '#markup' => '<p role="status">' . $this->t('Core Search can be uninstalled here once the site has been cut over. Current status: @stage', ['@stage' => $this->stageLabel($this->ledger->stage())]) . '</p>',
      ];
      return $form;
    }
    $checks = $this->cutover->checks(TRUE);
    $form['checks'] = $this->noticeTable($checks, $this->t('What uninstalling Search will do'));
    $form = parent::buildForm($form, $form_state);
    if ($this->hasErrors($checks)) {
      $form['blocked'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Resolve the errors above to uninstall Search.'),
        '#weight' => 90,
      ];
      $form['actions']['submit']['#disabled'] = TRUE;
    }
    return $form;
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
    foreach ($this->cutover->checks(TRUE) as $notice) {
      if ($notice->severity->value === 'error') {
        $form_state->setErrorByName('', $notice->message);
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
      $this->cutover->execute(TRUE);
      $this->messenger()->addStatus($this->t('The Search module has been uninstalled. The switch is complete.'));
    }
    catch (SwitchException $e) {
      $this->messenger()->addError($e->reason());
    }
    catch (\Throwable $e) {
      $this->logger('search_api_switch')->error('Uninstalling Search failed: @type: @message', [
        '@type' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Uninstalling Search failed: @message See the site log.', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('search_api_switch.overview');
  }

}
