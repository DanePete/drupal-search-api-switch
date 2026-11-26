<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;

/**
 * Builds the values of the views and blocks a switch creates.
 *
 * The view mirrors core's search page as closely as Views allows: the same
 * path and "keys" parameter, ten results per page with a full pager (so
 * "&page=2" links keep working), an ordered list of linked titles with
 * highlighted excerpts, and the form shown above the results.
 *
 * Every text is written in the site's default language. Config values are
 * plain text, so labels are substituted into translated patterns with
 * strtr() rather than t() placeholders, which would store escaped or
 * marked-up text.
 */
class DefinitionBuilder {

  use StringTranslationTrait;

  /**
   * The display that answers on the core search path.
   */
  public const PAGE_DISPLAY = 'page';

  /**
   * The display that answers on /search, when the default page is switched.
   */
  public const ROOT_DISPLAY = 'page_root';

  /**
   * The display whose exposed form replaces the core search block.
   *
   * A page display cannot both show its form above its results and provide
   * the form as a block, so a block display linked to the page provides it.
   */
  public const FORM_DISPLAY = 'search_form';

  /**
   * Constructs the builder.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the plugin ID of the exposed form block of a switch view.
   */
  public static function formBlockPluginId(string $view_id): string {
    return 'views_exposed_filter_block:' . $view_id . '-' . self::FORM_DISPLAY;
  }

  /**
   * Builds the values of the view for one switched search page.
   *
   * @param array{id: string, label: string, view: string, paths: list<string>} $page
   *   The page plan.
   * @param string $index_id
   *   The index the view searches.
   * @param array{type: string, perm: string, roles: list<string>} $access
   *   The access plan.
   * @param string $language
   *   The language mode, one of the PlanOptions::LANGUAGE_* constants.
   * @param int $min_length
   *   Core's minimum word length, enforced by the keyword filter too.
   * @param string $langcode
   *   The language the view's texts are written in.
   * @param bool $theme_compat
   *   Whether to mark the view for the theme compatibility module, which
   *   must then be installed.
   *
   * @return array<string, mixed>
   *   View entity values.
   */
  public function view(array $page, string $index_id, array $access, string $language, int $min_length, string $langcode, bool $theme_compat = FALSE): array {
    $table = 'search_api_index_' . $index_id;
    $in = ['langcode' => $langcode];
    $filters = $this->filters($table, $language, $min_length, (string) $this->t('Enter your keywords', [], $in));

    $displays = [
      'default' => [
        'id' => 'default',
        'display_title' => (string) $this->t('Default', [], $in),
        'display_plugin' => 'default',
        'position' => 0,
        'display_options' => [
          'title' => (string) $this->t('Search', [], $in),
          'access' => $access['type'] === 'perm'
            ? ['type' => 'perm', 'options' => ['perm' => $access['perm']]]
            : ['type' => 'role', 'options' => ['role' => array_combine($access['roles'], $access['roles'])]],
          // Results are tagged with the index's list tag, which Search API
          // invalidates whenever the index changes.
          'cache' => ['type' => 'search_api_tag', 'options' => []],
          'query' => [
            'type' => 'search_api_query',
            'options' => ['bypass_access' => FALSE, 'skip_access' => FALSE, 'preserve_facet_query_args' => FALSE],
          ],
          'exposed_form' => [
            'type' => 'input_required',
            'options' => [
              'submit_button' => (string) $this->t('Search', [], $in),
              'reset_button' => FALSE,
              'reset_button_label' => (string) $this->t('Reset', [], $in),
              'exposed_sorts_label' => (string) $this->t('Sort by', [], $in),
              'expose_sort_order' => TRUE,
              'sort_asc_label' => (string) $this->t('Asc', [], $in),
              'sort_desc_label' => (string) $this->t('Desc', [], $in),
              // Core shows only the form until keywords are entered.
              'text_input_required' => '',
              'text_input_required_format' => (string) ($this->configFactory->get('filter.settings')->get('fallback_format') ?: 'plain_text'),
            ],
          ],
          'pager' => [
            'type' => 'full',
            'options' => [
              'items_per_page' => 10,
              'offset' => 0,
              'id' => 0,
              'total_pages' => NULL,
              'quantity' => 9,
              'tags' => [
                'previous' => (string) $this->t('‹ Previous', [], $in),
                'next' => (string) $this->t('Next ›', [], $in),
                'first' => (string) $this->t('« First', [], $in),
                'last' => (string) $this->t('Last »', [], $in),
              ],
              'expose' => [
                'items_per_page' => FALSE,
                'items_per_page_label' => (string) $this->t('Items per page', [], $in),
                'items_per_page_options' => '5, 10, 25, 50',
                'items_per_page_options_all' => FALSE,
                'items_per_page_options_all_label' => (string) $this->t('- All -', [], $in),
                'offset' => FALSE,
                'offset_label' => (string) $this->t('Offset', [], $in),
              ],
            ],
          ],
          'style' => [
            'type' => 'html_list',
            'options' => [
              'grouping' => [],
              'row_class' => 'search-result',
              'default_row_class' => FALSE,
              'type' => 'ol',
              'wrapper_class' => '',
              'class' => 'search-results',
            ],
          ],
          'row' => [
            'type' => 'fields',
            'options' => ['default_field_elements' => TRUE, 'inline' => [], 'separator' => '', 'hide_empty' => FALSE],
          ],
          'fields' => $this->fields($table, $in),
          'filters' => $filters,
          'sorts' => [
            'search_api_relevance' => [
              'id' => 'search_api_relevance',
              'table' => $table,
              'field' => 'search_api_relevance',
              'plugin_id' => 'search_api',
              'order' => 'DESC',
              'exposed' => FALSE,
            ],
          ],
          'header' => [
            'area_text_custom' => [
              'id' => 'area_text_custom',
              'table' => 'views',
              'field' => 'area_text_custom',
              'plugin_id' => 'text_custom',
              'empty' => FALSE,
              'tokenize' => FALSE,
              'content' => '<h2>' . (string) $this->t('Search results', [], $in) . '</h2>',
            ],
          ],
          'empty' => [
            'area_text_custom' => [
              'id' => 'area_text_custom',
              'table' => 'views',
              'field' => 'area_text_custom',
              'plugin_id' => 'text_custom',
              'empty' => TRUE,
              'tokenize' => FALSE,
              'content' => '<em>' . (string) $this->t('Your search yielded no results.', [], $in) . '</em>',
            ],
          ],
          'footer' => [],
          'arguments' => [],
          'relationships' => [],
          'link_display' => self::PAGE_DISPLAY,
          'link_url' => '',
          'display_extenders' => [],
        ],
      ],
    ];

    $position = 1;
    foreach ($page['paths'] as $i => $path) {
      $display_id = $i === 0 ? self::PAGE_DISPLAY : self::ROOT_DISPLAY;
      $displays[$display_id] = [
        'id' => $display_id,
        'display_title' => $i === 0 ? (string) $this->t('Page', [], $in) : (string) $this->t('Page at /search', [], $in),
        'display_plugin' => 'page',
        'position' => $position++,
        'display_options' => [
          'path' => $path,
          // Stays off until cutover, so the core page keeps answering.
          'enabled' => FALSE,
          'display_description' => strtr((string) $this->t('Answers on /@path, where core search page "@label" answered.', [], $in), [
            '@path' => $path,
            '@label' => $page['label'],
          ]),
          'display_extenders' => [],
        ],
      ];
    }
    $displays[self::FORM_DISPLAY] = [
      'id' => self::FORM_DISPLAY,
      'display_title' => (string) $this->t('Search form', [], $in),
      'display_plugin' => 'block',
      'position' => $position,
      'display_options' => [
        'exposed_block' => TRUE,
        // The block form is labelled "Search", like core's search block, while
        // the form above the results keeps core's "Enter your keywords".
        'defaults' => ['filters' => FALSE, 'filter_groups' => FALSE],
        'filters' => $this->relabel($filters, (string) $this->t('Search', [], $in)),
        'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
        'block_description' => strtr((string) $this->t('Search form: @label', [], $in), ['@label' => $page['label']]),
        'block_category' => (string) $this->t('Forms', [], $in),
        'block_hide_empty' => FALSE,
        'display_description' => (string) $this->t('Provides the "Exposed form" block that replaces the core search block. Place that block, not this display.', [], $in),
        'display_extenders' => [],
      ],
    ];

    $values = [
      'id' => $page['view'],
      'label' => strtr((string) $this->t('Search: @label', [], $in), ['@label' => $page['label']]),
      'module' => 'views',
      'description' => strtr((string) $this->t('Created by Search API Switch to replace the core "@label" search page.', [], $in), [
        '@label' => $page['label'],
      ]),
      'tag' => 'search',
      'base_table' => $table,
      'base_field' => 'search_api_id',
      'langcode' => $langcode,
      'status' => TRUE,
      'display' => $displays,
    ];
    if ($theme_compat) {
      $values['third_party_settings'][PlanBuilder::THEME_MODULE] = ['core_search' => TRUE];
    }
    return $values;
  }

  /**
   * Returns the texts of a view in another language, as a config override.
   *
   * The view is built a second time in that language and only the strings
   * that differ are kept, so the override holds exactly the visitor and
   * administrator texts the switch wrote, translated from the site's
   * interface translations just as core translated its search page.
   *
   * @param array{id: string, label: string, view: string, paths: list<string>} $page
   *   The page plan.
   * @param string $index_id
   *   The index the view searches.
   * @param array{type: string, perm: string, roles: list<string>} $access
   *   The access plan.
   * @param string $language
   *   The language mode.
   * @param int $min_length
   *   The minimum keyword length.
   * @param string $source
   *   The language the view is written in.
   * @param string $langcode
   *   The language to translate into.
   * @param array<mixed> $saved
   *   The view as saved. A text an event subscriber changed is the
   *   subscriber's, and is not translated over.
   *
   * @return array<string, mixed>
   *   Override data; empty when nothing is translated.
   */
  public function viewTranslation(array $page, string $index_id, array $access, string $language, int $min_length, string $source, string $langcode, array $saved): array {
    $original = $this->view($page, $index_id, $access, $language, $min_length, $source);
    $translated = $this->view($page, $index_id, $access, $language, $min_length, $langcode);
    unset($original['langcode'], $translated['langcode']);
    return self::unaltered(self::changedStrings($original, $translated), $original, $saved);
  }

  /**
   * Keeps only the translations of values that were saved as built.
   *
   * @param array<mixed> $translation
   *   Translated values.
   * @param array<mixed> $original
   *   The values as built.
   * @param array<mixed> $saved
   *   The values as saved.
   *
   * @return array<mixed>
   *   The translations whose source value was saved unchanged.
   */
  public static function unaltered(array $translation, array $original, array $saved): array {
    $kept = [];
    foreach ($translation as $key => $value) {
      if (is_array($value)) {
        $nested = self::unaltered($value, (array) ($original[$key] ?? []), (array) ($saved[$key] ?? []));
        if ($nested !== []) {
          $kept[$key] = $nested;
        }
      }
      elseif (array_key_exists($key, $saved) && ($original[$key] ?? NULL) === $saved[$key]) {
        $kept[$key] = $value;
      }
    }
    return $kept;
  }

  /**
   * Returns the strings of $translated that differ from $original.
   *
   * @param array<mixed> $original
   *   The original values.
   * @param array<mixed> $translated
   *   The same structure in another language.
   *
   * @return array<mixed>
   *   The differing strings, in the same structure.
   */
  public static function changedStrings(array $original, array $translated): array {
    $changed = [];
    foreach ($translated as $key => $value) {
      if (is_array($value) && is_array($original[$key] ?? NULL)) {
        $nested = self::changedStrings($original[$key], $value);
        if ($nested !== []) {
          $changed[$key] = $nested;
        }
      }
      elseif (is_string($value) && ($original[$key] ?? NULL) !== $value) {
        $changed[$key] = $value;
      }
    }
    return $changed;
  }

  /**
   * Builds the result fields: linked title, excerpt and a "type - date" line.
   *
   * @param string $table
   *   The index's Views table.
   * @param array{langcode: string} $in
   *   Translation options for the view's language.
   *
   * @return array<string, array<string, mixed>>
   *   Field handler options keyed by handler ID.
   */
  protected function fields(string $table, array $in): array {
    $base = [
      'relationship' => 'none',
      'group_type' => 'group',
      'admin_label' => '',
      'label' => '',
      'element_label_colon' => FALSE,
      'element_default_classes' => FALSE,
      'hide_empty' => FALSE,
      'empty_zero' => FALSE,
      'hide_alter_empty' => TRUE,
    ];
    $fallback = ['use_highlighting' => FALSE, 'multi_type' => 'separator', 'multi_separator' => ', '];
    return [
      'title' => $base + [
        'id' => 'title',
        'table' => $table,
        'field' => 'title',
        'plugin_id' => 'search_api_field',
        'exclude' => FALSE,
        'element_type' => 'h3',
        'element_class' => 'search-result__title',
        'type' => 'string',
        'settings' => ['link_to_entity' => TRUE],
        'field_rendering' => TRUE,
        'fallback_handler' => 'search_api',
        'fallback_options' => ['link_to_item' => TRUE] + $fallback,
      ],
      'search_api_excerpt' => $base + [
        'id' => 'search_api_excerpt',
        'table' => $table,
        'field' => 'search_api_excerpt',
        'plugin_id' => 'search_api_text',
        'exclude' => FALSE,
        'element_type' => 'p',
        'element_class' => 'search-result__snippet',
        // The excerpt is built from indexed text and only wraps keywords in
        // <strong>; filter it as admin-safe HTML rather than trusting it.
        'filter_type' => 'xss',
        'link_to_item' => FALSE,
        'use_highlighting' => FALSE,
        'multi_type' => 'separator',
        'multi_separator' => ', ',
      ],
      'type' => $base + [
        'id' => 'type',
        'table' => $table,
        'field' => 'type',
        'plugin_id' => 'search_api_field',
        'exclude' => TRUE,
        'type' => 'entity_reference_label',
        'settings' => ['link' => FALSE],
        'field_rendering' => TRUE,
        'fallback_handler' => 'search_api',
        'fallback_options' => ['link_to_item' => FALSE] + $fallback,
      ],
      'changed' => $base + [
        'id' => 'changed',
        'table' => $table,
        'field' => 'changed',
        'plugin_id' => 'search_api_field',
        'exclude' => TRUE,
        'type' => 'timestamp',
        'settings' => [
          'date_format' => 'short',
          'custom_date_format' => '',
          'timezone' => '',
          'tooltip' => ['date_format' => '', 'custom_date_format' => ''],
          'time_diff' => [
            'enabled' => FALSE,
            'future_format' => '@interval hence',
            'past_format' => '@interval ago',
            'granularity' => 2,
            'refresh' => 60,
          ],
        ],
        'field_rendering' => TRUE,
        'fallback_handler' => 'search_api',
        'fallback_options' => ['link_to_item' => FALSE] + $fallback,
      ],
      'nothing' => $base + [
        'id' => 'nothing',
        'table' => 'views',
        'field' => 'nothing',
        'plugin_id' => 'custom',
        'exclude' => FALSE,
        'element_type' => 'p',
        'element_class' => 'search-result__info',
        'alter' => [
          'alter_text' => TRUE,
          'text' => '{{ type }} - {{ changed }}',
        ],
      ],
    ];
  }

  /**
   * Builds the keyword filter and, if asked for, the language filter.
   *
   * @param string $table
   *   The index's Views table.
   * @param string $language
   *   The language mode.
   * @param int $min_length
   *   The minimum keyword length.
   * @param string $label
   *   The label of the keywords field.
   *
   * @return array<string, array<string, mixed>>
   *   Filter handler options keyed by handler ID.
   */
  protected function filters(string $table, string $language, int $min_length, string $label): array {
    $filters = [
      'search_api_fulltext' => [
        'id' => 'search_api_fulltext',
        'table' => $table,
        'field' => 'search_api_fulltext',
        'plugin_id' => 'search_api_fulltext',
        'relationship' => 'none',
        'group_type' => 'group',
        'admin_label' => '',
        'operator' => 'and',
        'value' => '',
        'group' => 1,
        'exposed' => TRUE,
        'expose' => [
          'operator_id' => 'search_api_fulltext_op',
          'label' => $label,
          'description' => '',
          'use_operator' => FALSE,
          'operator' => 'search_api_fulltext_op',
          'operator_limit_selection' => FALSE,
          'operator_list' => [],
          // The same parameter core uses, so links and bookmarks keep working.
          'identifier' => 'keys',
          'required' => FALSE,
          'remember' => FALSE,
          'multiple' => FALSE,
          'remember_roles' => ['authenticated' => 'authenticated'],
          'placeholder' => '',
          'expose_fields' => FALSE,
          'searched_fields_id' => 'search_api_fulltext_searched_fields',
          'value_maxlength' => 128,
          'value_max_words' => 0,
        ],
        'is_grouped' => FALSE,
        'parse_mode' => 'terms',
        'min_length' => $min_length,
        'fields' => [],
      ],
    ];
    if ($language === PlanOptions::LANGUAGE_CURRENT) {
      $filters['search_api_language'] = [
        'id' => 'search_api_language',
        'table' => $table,
        'field' => 'search_api_language',
        'plugin_id' => 'search_api_language',
        'relationship' => 'none',
        'group_type' => 'group',
        'admin_label' => '',
        'operator' => 'in',
        'value' => ['***LANGUAGE_language_content***' => '***LANGUAGE_language_content***'],
        'group' => 1,
        'exposed' => FALSE,
        'is_grouped' => FALSE,
      ];
    }
    return $filters;
  }

  /**
   * Returns filters with another label on the keywords field.
   *
   * @param array<string, array<string, mixed>> $filters
   *   The filters.
   * @param string $label
   *   The label.
   *
   * @return array<string, array<string, mixed>>
   *   The filters.
   */
  protected function relabel(array $filters, string $label): array {
    $filters['search_api_fulltext']['expose']['label'] = $label;
    return $filters;
  }

  /**
   * Builds the values of a block that replaces a core search form block.
   *
   * Region, weight, visibility conditions and label are copied, so the new
   * form appears exactly where, when and how the old one did.
   *
   * @param array{replacement: string, theme: string, region: string, weight: int, view: string} $block
   *   The block plan.
   * @param array<string, mixed> $original
   *   The core block's settings and visibility: label, label_display and
   *   visibility.
   * @param string $langcode
   *   The block's language.
   *
   * @return array<string, mixed>
   *   Block entity values.
   */
  public function block(array $block, array $original, string $langcode): array {
    $plugin_id = self::formBlockPluginId($block['view']);
    return [
      'id' => $block['replacement'],
      'theme' => $block['theme'],
      'region' => $block['region'],
      'weight' => $block['weight'],
      // Enabled at cutover, so the core block keeps working until then.
      'status' => FALSE,
      'langcode' => $langcode,
      'plugin' => $plugin_id,
      'settings' => [
        'id' => $plugin_id,
        'label' => (string) ($original['label'] ?? ''),
        'label_display' => (string) ($original['label_display'] ?? '0'),
        'provider' => 'views',
        // The exposed form block titles itself after the view unless told
        // otherwise; keep the label the core block showed.
        'views_label' => (string) ($original['label'] ?? ''),
      ],
      'visibility' => is_array($original['visibility'] ?? NULL) ? $original['visibility'] : [],
    ];
  }

}
