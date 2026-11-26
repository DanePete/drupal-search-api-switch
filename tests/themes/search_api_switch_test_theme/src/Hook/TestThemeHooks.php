<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_test_theme\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Styles core's search block form by its form ID, as front-end themes do.
 */
class TestThemeHooks {

  /**
   * Implements hook_form_alter().
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if ($form_id === 'search_block_form') {
      $form['keys']['#attributes']['placeholder'] = 'Search Acme';
      $form['actions']['submit']['#attributes']['class'][] = 'acme-search-submit';
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for form.
   *
   * As Olivero does: core gives forms no suggestion by form ID.
   *
   * @param list<string> $suggestions
   *   The suggestions.
   * @param array<string, mixed> $variables
   *   The variables.
   */
  #[Hook('theme_suggestions_form_alter')]
  public function themeSuggestionsFormAlter(array &$suggestions, array $variables): void {
    if (($variables['element']['#form_id'] ?? NULL) === 'search_block_form') {
      $suggestions[] = 'form__search_block_form';
    }
  }

}
