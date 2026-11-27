<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_theme\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\views\ViewEntityInterface;
use Drupal\views\ViewExecutable;

/**
 * Presents Search API Switch's views to themes as core Search.
 *
 * Themes style core's search block by its plugin ID (block templates and
 * preprocess, such as Olivero's collapsible header search) and by its form
 * ID (form templates and alters). A Views exposed form block matches none
 * of that. For views marked by the switch, this module:
 * - gives the form block the plugin ID "search_form_block" in its render
 *   array, so block template suggestions and preprocess treat it as core's
 *   (the block itself and its content are untouched);
 * - gives the form core's search block treatment: a search input with a
 *   visually hidden "Search" label, the "form__search_block_form" template
 *   suggestion, and the theme's own alterations for "search_block_form";
 * - gives the form above the results core's search page treatment: the
 *   classes and the "form__search_form" template suggestion of core's
 *   "search_form", and the theme's own alterations for it;
 * - prints the "Search results" heading after the form, as core does.
 *
 * ResultsPageHooks renders the results and the title of the page.
 *
 * It does not depend on Search API Switch, so it keeps working after that
 * module is uninstalled. Uninstalling this module removes its marker from
 * the views first, and they render as ordinary views again.
 */
class ThemeCompatHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ThemeManagerInterface $themeManager,
  ) {}

  /**
   * Implements hook_block_view_BASE_BLOCK_ID_alter() for exposed form blocks.
   *
   * @param array<string, mixed> $build
   *   The block render array.
   * @param \Drupal\Core\Block\BlockPluginInterface $block
   *   The block plugin.
   */
  #[Hook('block_view_views_exposed_filter_block_alter')]
  public function blockViewAlter(array &$build, BlockPluginInterface $block): void {
    [$view_id] = explode('-', (string) $block->getDerivativeId(), 2) + [''];
    $view = $view_id === '' ? NULL : $this->entityTypeManager->getStorage('view')->load($view_id);
    if (!$view instanceof ViewEntityInterface || !self::isMarked($view)) {
      return;
    }
    $build['#plugin_id'] = 'search_form_block';
    $build['#base_plugin_id'] = 'search_form_block';
    $build['#derivative_plugin_id'] = NULL;
    $build['#cache']['tags'][] = 'config:views.view.' . $view_id;
  }

  /**
   * Implements hook_block_build_BASE_BLOCK_ID_alter() for exposed form blocks.
   *
   * Every Views block is a placeholder, which BigPipe streams after the page
   * for signed-in visitors; core's search block never is. A theme script that
   * looks for its search block once, when it loads (Olivero's header search
   * does), finds nothing and fails on every page. The replacement renders in
   * the page, as core's block did; the form is cacheable and cheap.
   *
   * @param array<string, mixed> $build
   *   The block render array, before it is built.
   * @param \Drupal\Core\Block\BlockPluginInterface $block
   *   The block plugin.
   */
  #[Hook('block_build_views_exposed_filter_block_alter')]
  public function blockBuildAlter(array &$build, BlockPluginInterface $block): void {
    [$view_id] = explode('-', (string) $block->getDerivativeId(), 2) + [''];
    $view = $view_id === '' ? NULL : $this->entityTypeManager->getStorage('view')->load($view_id);
    if ($view instanceof ViewEntityInterface && self::isMarked($view)) {
      $build['#create_placeholder'] = FALSE;
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for views_exposed_form.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_views_exposed_form_alter')]
  public function exposedFormAlter(array &$form, FormStateInterface $form_state): void {
    $view = $form_state->get('view');
    if (!$view instanceof ViewExecutable || !self::isMarked($view->storage) || !isset($form['keys'])) {
      return;
    }
    // Core's search forms use a search input, which themes style.
    $form['keys']['#type'] = 'search';
    if ($view->display_handler->getOption('exposed_block')) {
      // The block form, as core builds its search block form.
      $form['keys']['#title_display'] = 'invisible';
      $form['keys']['#size'] = 15;
      $form['keys']['#attributes']['title'] = $this->t('Enter the terms you wish to search for.');
      $form['#search_api_switch_theme'] = TRUE;
      // Views gives every copy of an exposed form the same id, where core
      // numbers its search block forms; a block placed twice keeps unique ids.
      $form['#id'] = Html::getUniqueId(is_string($form['#id'] ?? NULL) ? $form['#id'] : 'views-exposed-form');
      // Let the theme alter it as it alters core's search block form
      // (Olivero adds its placeholder and button class there).
      $this->alterAsCoreForm($form, $form_state, 'search_block_form');
    }
    elseif ($view->display_handler->getPluginId() === 'page') {
      // The form above the results, as core builds its search page form: the
      // class "search-form", the inline label and field (the "container-inline"
      // class core puts on the wrapper of keywords and button), core's field
      // size, the "form__search_form" template suggestion, and the theme's own
      // alterations for "search_form".
      $form['#attributes']['class'][] = 'search-form';
      $form['#attributes']['class'][] = 'container-inline';
      $form['keys']['#size'] = 30;
      $form['#search_api_switch_theme_page'] = TRUE;
      $this->alterAsCoreForm($form, $form_state, 'search_form');
    }
  }

  /**
   * Lets the active theme alter a form as it alters core's form of that ID.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The ID of the core form this one stands in for.
   */
  protected function alterAsCoreForm(array &$form, FormStateInterface $form_state, string $form_id): void {
    $this->themeManager->alter(['form', 'form_' . $form_id], $form, $form_state, $form_id);
    // The theme's general form alter has now run twice on this form; once
    // is enough for the classes it adds.
    foreach ([['keys'], ['actions', 'submit'], []] as $parents) {
      $parents = array_merge($parents, ['#attributes', 'class']);
      $classes = NestedArray::getValue($form, $parents);
      if (is_array($classes)) {
        NestedArray::setValue($form, $parents, array_values(array_unique($classes)));
      }
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for form.
   *
   * @param list<string> $suggestions
   *   The suggestions.
   * @param array<string, mixed> $variables
   *   The variables.
   */
  #[Hook('theme_suggestions_form_alter')]
  public function themeSuggestionsFormAlter(array &$suggestions, array $variables): void {
    if (!empty($variables['element']['#search_api_switch_theme'])) {
      $suggestions[] = 'form__search_block_form';
    }
    if (!empty($variables['element']['#search_api_switch_theme_page'])) {
      $suggestions[] = 'form__search_form';
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for views_view.
   *
   * Views prints the header above the exposed form; core prints the form,
   * then "Search results", then the results. Moving the header to just
   * after the form keeps the heading order screen reader users had.
   *
   * @param array<string, mixed> $variables
   *   The variables.
   */
  #[Hook('preprocess_views_view')]
  public function preprocessViewsView(array &$variables): void {
    $view = $variables['view'] ?? NULL;
    if (!$view instanceof ViewExecutable || !self::isMarked($view->storage) || empty($variables['header']) || empty($variables['exposed'])) {
      return;
    }
    $attachments = $variables['attachment_before'] ?? [];
    $variables['attachment_before'] = ['search_api_switch_theme_header' => $variables['header']] + (is_array($attachments) ? $attachments : ['attachments' => $attachments]);
    $variables['header'] = [];
  }

  /**
   * Implements hook_module_preuninstall().
   *
   * Removes this module's marker from the views before the module goes.
   * Left to core, the dependency removal would strip it too, but Views then
   * disables every view it had to change: the site's search would vanish.
   * A configuration import brings its own views, so it is left alone.
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall(string $module, bool $is_syncing): void {
    if ($module !== 'search_api_switch_theme' || $is_syncing) {
      return;
    }
    foreach ($this->entityTypeManager->getStorage('view')->loadMultiple() as $view) {
      if ($view instanceof ViewEntityInterface && $view->getThirdPartySetting('search_api_switch_theme', 'core_search') !== NULL) {
        $view->unsetThirdPartySetting('search_api_switch_theme', 'core_search')->save();
      }
    }
  }

  /**
   * Whether Search API Switch marked a view as standing in for core Search.
   */
  public static function isMarked(mixed $view): bool {
    return $view instanceof ViewEntityInterface && (bool) $view->getThirdPartySetting('search_api_switch_theme', 'core_search', FALSE);
  }

}
