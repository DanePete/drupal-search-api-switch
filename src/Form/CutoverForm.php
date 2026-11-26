<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Switch\SwitchCutover;
use Drupal\search_api_switch\Switch\SwitchLedger;

/**
 * Cuts the site over to Search API.
 *
 * @see \Drupal\search_api_switch\Form\UninstallSearchForm
 */
class CutoverForm extends FormBase {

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
    return 'search_api_switch_cutover';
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
    if ($stage === SwitchLedger::STAGE_CUTOVER && $this->moduleHandler->moduleExists('search')) {
      // Uninstalling Search cannot be undone, so it has a confirmation page
      // of its own and is never combined with cutting over in the UI: the
      // operator sees the site on Search API first.
      $form['next'] = [
        '#type' => 'item',
        '#title' => $this->t('Next'),
        '#markup' => '<p>' . $this->t('Check the site with Search API. When it is right, <a href=":url">uninstall core Search</a> to finish the switch; until then it can be rolled back.', [
          ':url' => Url::fromRoute('search_api_switch.uninstall_search')->toString(),
        ]) . '</p>',
      ];
      return $form;
    }
    if ($stage !== SwitchLedger::STAGE_APPLIED) {
      return $form;
    }

    $checks = $this->cutover->checks(FALSE);
    $form['checks'] = $this->noticeTable($checks, $this->t('Checks before cutover'));
    $form['what'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Cutting over will'),
      '#items' => [
        $this->t('Enable the pages of the new views, so they answer on the core search paths.'),
        $this->t('Enable the new search form blocks and disable the core blocks they replace, including any core search block placed since the plan was applied.'),
        $this->t('Disable the switched core search pages.'),
      ],
    ];
    $uninstall_checks = array_values(array_filter($this->cutover->checks(TRUE), static fn ($notice): bool => str_starts_with($notice->code, 'uninstall') || $notice->code === 'search_dependents'));
    $form['uninstall_checks'] = [
      '#type' => 'details',
      '#title' => $this->t('What uninstalling Search would do later'),
      '#open' => FALSE,
      'table' => $this->noticeTable($uninstall_checks, $this->t('Checks before uninstalling Search')),
    ];
    $blocked = $this->hasErrors($checks);
    if ($blocked) {
      // Before the button, where keyboard and screen reader users reach it:
      // a disabled button cannot be focused to read a description.
      $form['blocked'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Resolve the errors in the checks above to cut over.'),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Cut over'),
      '#button_type' => 'primary',
      '#disabled' => $blocked,
    ];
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
    foreach ($this->cutover->checks(FALSE) as $notice) {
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
      $this->cutover->execute(FALSE);
      $this->messenger()->addStatus($this->t('The site now searches with Search API. Core Search pages and blocks are disabled and can be restored by rolling back.'));
    }
    catch (SwitchException $e) {
      $this->messenger()->addError($e->reason());
    }
    catch (\Throwable $e) {
      $this->logger('search_api_switch')->error('Cutover failed: @type: @message', [
        '@type' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Cutover failed: @message See the site log. Roll back if the site is left half switched.', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('search_api_switch.overview');
  }

}
