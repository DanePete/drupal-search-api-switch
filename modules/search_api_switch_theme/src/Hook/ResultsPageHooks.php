<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_theme\Hook;

use Drupal\Component\Utility\Unicode;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\views\Plugin\views\cache\CachePluginBase;
use Drupal\views\ViewExecutable;

/**
 * Renders the results page of Search API Switch's views as core Search did.
 *
 * For a marked view's page display this module:
 * - renders the results through the theme hooks core's search page uses,
 *   built as core's content search builds them: an "item_list" with the
 *   suggestions "item_list__search_results__node_search" and
 *   "item_list__search_results", holding one "search_result__node_search"
 *   per result, so themes' overrides of both apply;
 * - titles the page "Search for @keywords" once keywords are entered;
 * - provides the "search_result" theme hook and its template when core
 *   Search is not installed, as the hook disappears with it.
 *
 * Nothing is stored in the views: they stay ordinary views, which print
 * their own list where this module is not installed.
 */
class ResultsPageHooks {

  use StringTranslationTrait;

  /**
   * The search plugin ID core's content search results carry.
   */
  public const PLUGIN_ID = 'node_search';

  /**
   * Constructs the hooks.
   */
  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected RendererInterface $renderer,
    protected LanguageManagerInterface $languageManager,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_theme().
   *
   * Core's Search module registers "search_result", and its template, only
   * while it is installed. Once Search is gone, a theme that styles search
   * results (or the item list that holds them) would find nothing to
   * override, so this module registers an equivalent.
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    if ($this->moduleHandler->moduleExists('search')) {
      return [];
    }
    return [
      'search_result' => [
        'variables' => [
          'result' => NULL,
          'plugin_id' => NULL,
        ],
        'template' => 'search-result',
        'initial preprocess' => static::class . ':preprocessSearchResult',
      ],
    ];
  }

  /**
   * Implements hook_theme_suggestions_HOOK() for search_result.
   *
   * Core's Search module suggests "search_result__node_search" and so on;
   * this does the same where that module is gone.
   *
   * @param array<string, mixed> $variables
   *   The variables.
   *
   * @return list<string>
   *   The suggestions.
   */
  #[Hook('theme_suggestions_search_result')]
  public function themeSuggestionsSearchResult(array $variables): array {
    if ($this->moduleHandler->moduleExists('search') || empty($variables['plugin_id'])) {
      return [];
    }
    return ['search_result__' . $variables['plugin_id']];
  }

  /**
   * Prepares variables for the stand-in search-result.html.twig.
   *
   * The same variables core's Search module prepares.
   *
   * @param array<string, mixed> $variables
   *   The variables.
   */
  public function preprocessSearchResult(array &$variables): void {
    $language_interface = $this->languageManager->getCurrentLanguage();

    $result = $variables['result'];
    $variables['url'] = UrlHelper::stripDangerousProtocols($result['link']);
    $variables['title'] = $result['title'];
    if (isset($result['langcode']) && $result['langcode'] != $language_interface->getId() && $result['langcode'] != LanguageInterface::LANGCODE_NOT_SPECIFIED) {
      $variables['title_attributes']['lang'] = $result['langcode'];
      $variables['content_attributes']['lang'] = $result['langcode'];
    }

    $info = [];
    if (!empty($result['plugin_id'])) {
      $info['plugin_id'] = $result['plugin_id'];
    }
    if (!empty($result['user'])) {
      $info['user'] = $result['user'];
    }
    if (!empty($result['date'])) {
      $info['date'] = $this->dateFormatter->format($result['date'], 'short');
    }
    if (isset($result['extra']) && is_array($result['extra'])) {
      $info = array_merge($info, $result['extra']);
    }
    // Check for existence. User search does not include snippets.
    $variables['snippet'] = $result['snippet'] ?? '';
    // Provide separated and grouped meta information.
    $variables['info_split'] = $info;
    $variables['info'] = [
      '#type' => 'inline_template',
      '#template' => '{{ info|safe_join(" - ") }}',
      '#context' => ['info' => $info],
    ];
  }

  /**
   * Implements hook_views_pre_render().
   *
   * Titles the page "Search for @keywords", as core's search page does.
   */
  #[Hook('views_pre_render')]
  public function viewsPreRender(ViewExecutable $view): void {
    if (!self::isResultsPage($view)) {
      return;
    }
    $keys = $view->getExposedInput()['keys'] ?? '';
    $keys = is_string($keys) ? trim($keys) : '';
    if ($keys === '') {
      return;
    }
    $title = (string) $this->t('Search for @keywords', ['@keywords' => Unicode::truncate($keys, 60, TRUE, TRUE)]);
    // Views reads Twig tokens in a title, and visitors type the keywords:
    // keep their braces from being read as one.
    $view->setTitle(str_replace('{', '&#123;', $title));
  }

  /**
   * Implements hook_views_post_render().
   *
   * Replaces the view's own list with the results as core's content search
   * builds them, see \Drupal\search_node\Plugin\Search\SearchNode.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view.
   * @param array<string, mixed> $output
   *   The rendered view.
   * @param \Drupal\views\Plugin\views\cache\CachePluginBase $cache
   *   The view's cache plugin.
   */
  #[Hook('views_post_render')]
  public function viewsPostRender(ViewExecutable $view, array &$output, CachePluginBase $cache): void {
    if (!self::isResultsPage($view) || empty($view->result) || !isset($output['#rows'])) {
      return;
    }
    $items = [];
    $metadata = new CacheableMetadata();
    foreach ($view->result as $row) {
      // Search API's rows carry the entity as a dynamic property.
      $node = get_object_vars($row)['_entity'] ?? NULL;
      // Only content results are core's content search results; a view that
      // lists anything else keeps its own list.
      if (!$node instanceof NodeInterface) {
        return;
      }
      $items[] = $this->buildResult($node, $row->search_api_excerpt ?? NULL, $metadata);
    }

    $rows = is_array($output['#rows']) ? $output['#rows'] : [];
    $list = [
      '#theme' => ['item_list__search_results__' . self::PLUGIN_ID, 'item_list__search_results'],
      '#items' => $items,
      '#empty' => [
        '#type' => 'html_tag',
        '#tag' => 'em',
        '#value' => $this->t('Your search yielded no results.'),
      ],
      '#list_type' => 'ol',
      '#context' => [
        'plugin' => self::PLUGIN_ID,
      ],
    ];
    $metadata->addCacheableDependency(CacheableMetadata::createFromRenderArray($rows));
    $metadata->applyTo($list);
    BubbleableMetadata::createFromRenderArray($rows)->applyTo($list);
    $output['#rows'] = ['search_results' => $list];
  }

  /**
   * Builds one result as core's content search does.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The content, in the language it was found in.
   * @param string|null $excerpt
   *   The excerpt Search API built, if any.
   * @param \Drupal\Core\Cache\CacheableMetadata $metadata
   *   Collects what the result depends on.
   *
   * @return array<string, mixed>
   *   The result's render array.
   */
  protected function buildResult(NodeInterface $node, ?string $excerpt, CacheableMetadata $metadata): array {
    $type = $node->type->entity;
    $type = $type instanceof NodeTypeInterface ? $type : NULL;
    $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString(TRUE);
    $owner = $node->getOwner();

    $result = [
      'link' => $url->getGeneratedUrl(),
      'type' => $type ? $type->label() : $node->bundle(),
      'title' => $node->label(),
      'node' => $node,
      // Modules add to the line under the title, such as Comment's count.
      'extra' => $this->moduleHandler->invokeAll('node_search_result', [$node]),
      // Search API's excerpt marks the keywords with <strong>, as core's.
      'snippet' => $excerpt === NULL ? '' : Markup::create(Xss::filterAdmin($excerpt)),
      'langcode' => $node->language()->getId(),
    ];
    $metadata->addCacheableDependency($url);
    $metadata->addCacheableDependency($node);
    $metadata->addCacheableDependency($owner);
    if ($type) {
      $metadata->addCacheableDependency($type);
    }

    if ($type && $type->displaySubmitted()) {
      $username = [
        '#theme' => 'username',
        '#account' => $owner,
      ];
      $result += [
        'user' => $this->renderer->renderInIsolation($username),
        'date' => $node->getChangedTime(),
      ];
      $metadata->addCacheableDependency(CacheableMetadata::createFromRenderArray($username));
    }

    return [
      '#theme' => 'search_result__' . self::PLUGIN_ID,
      '#result' => $result,
      '#plugin_id' => self::PLUGIN_ID,
    ];
  }

  /**
   * Whether this is the results page of a view the switch marked.
   */
  protected static function isResultsPage(ViewExecutable $view): bool {
    return ThemeCompatHooks::isMarked($view->storage) && $view->display_handler->getPluginId() === 'page';
  }

}
