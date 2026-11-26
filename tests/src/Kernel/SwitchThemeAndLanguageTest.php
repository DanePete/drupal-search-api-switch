<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Kernel;

use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\search_api_switch\Switch\DefinitionBuilder;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch_theme\Hook\ThemeCompatHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what visitors see: the theme's search form, and their language.
 */
#[CoversClass(ThemeCompatHooks::class)]
#[CoversClass(DefinitionBuilder::class)]
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchThemeAndLanguageTest extends SwitchKernelTestBase {

  /**
   * The replacement looks to the theme like core's search block and form.
   *
   * The test theme styles core's search block by plugin and form ID and
   * alters the core form, as Olivero does, on every core version.
   */
  public function testThemeSeesCoreSearchBlock(): void {
    \Drupal::service('theme_installer')->install(['search_api_switch_test_theme']);
    $this->config('system.theme')->set('default', 'search_api_switch_test_theme')->save();
    \Drupal::theme()->setActiveTheme(\Drupal::service('theme.initialization')->initTheme('search_api_switch_test_theme'));
    $this->createContent();
    $this->updateCoreIndex();
    $core = $this->renderBlock('search_api_switch_test_theme_search');
    $this->assertCoreSearchBlock($core);

    $this->applyPlan();
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $new = $this->renderBlock('search_api_switch_test_theme_search_search_api');
    $this->assertCoreSearchBlock($new);
    $this->assertStringContainsString('views-exposed-form', $new);
    $this->assertStringContainsString('/search/node', $new);

    // The results page: the form, then "Search results", then the results.
    $page = $this->renderResults('acme');
    $form = strpos($page, '<form');
    $heading = strpos($page, '<h2>Search results</h2>');
    $list = strpos($page, '<ol');
    $this->assertNotFalse($form);
    $this->assertNotFalse($heading);
    $this->assertNotFalse($list);
    $this->assertTrue($form < $heading && $heading < $list, 'The heading follows the form and comes before the results.');
    // Above the results the label is visible and core's, as on core's page.
    $this->assertMatchesRegularExpression('#<label[^>]*>\s*Enter your keywords\s*</label>#', $page);
    $this->assertStringContainsString('type="search"', $page);

    // Unmarked, the views render as plain views: the theme module acts on
    // the switch's views only. (Uninstalling it removes the marker; the
    // browser tests cover pages after that.)
    $view = $this->loadView('site_search_node_search');
    $view->unsetThirdPartySetting('search_api_switch_theme', 'core_search')->save();
    $plain = $this->renderBlock('search_api_switch_test_theme_search_search_api');
    $this->assertStringNotContainsString('acme-search-block', $plain);
    $page = $this->renderResults('acme');
    $form = strpos($page, '<form');
    $heading = strpos($page, '<h2>Search results</h2>');
    $this->assertNotFalse($form, $page);
    $this->assertNotFalse($heading, $page);
    $this->assertLessThan($form, $heading);
  }

  /**
   * Visitors in every language get the search texts in their language.
   */
  public function testTextsAreTranslated(): void {
    $this->enableModules(['file', 'language', 'locale']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['language', 'locale']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $storage = \Drupal::service('locale.storage');
    foreach ([
      'Search' => 'Suche',
      'Search results' => 'Suchergebnisse',
      'Enter your keywords' => 'Geben Sie Ihre Suchbegriffe ein',
      'Your search yielded no results.' => 'Ihre Suche ergab keine Treffer.',
      'Next ›' => 'Weiter ›',
    ] as $source => $translation) {
      $string = $storage->createString(['source' => $source, 'context' => ''])->save();
      $storage->createTranslation(['lid' => $string->getId(), 'language' => 'de', 'translation' => $translation])->save();
    }
    \Drupal::service('string_translation')->reset();
    $this->createContent();
    $block = $this->placeSearchBlock('stark_search');
    // The core block's title is translated, as on a multilingual site.
    $this->languages()->getLanguageConfigOverride('de', $block->getConfigDependencyName())->set('settings.label', 'Website durchsuchen')->save();
    $this->updateCoreIndex();
    $this->applyPlan();

    $view = $this->languages()->getLanguageConfigOverride('de', 'views.view.site_search_node_search');
    $this->assertFalse($view->isNew());
    $default = 'display.default.display_options.';
    $this->assertSame('Suche', $view->get($default . 'title'));
    $this->assertSame('Suche', $view->get($default . 'exposed_form.options.submit_button'));
    $this->assertSame('<h2>Suchergebnisse</h2>', $view->get($default . 'header.area_text_custom.content'));
    $this->assertSame('<em>Ihre Suche ergab keine Treffer.</em>', $view->get($default . 'empty.area_text_custom.content'));
    $this->assertSame('Geben Sie Ihre Suchbegriffe ein', $view->get($default . 'filters.search_api_fulltext.expose.label'));
    $this->assertSame('Suche', $view->get('display.search_form.display_options.filters.search_api_fulltext.expose.label'));
    $this->assertSame('Weiter ›', $view->get($default . 'pager.options.tags.next'));
    // Untranslated strings are left to the default language.
    $this->assertNull($view->get($default . 'pager.options.tags.first'));
    $this->assertNull($view->get('base_table'));

    $replacement = $this->languages()->getLanguageConfigOverride('de', 'block.block.stark_search_search_api');
    $this->assertSame('Website durchsuchen', $replacement->get('settings.label'));
    $this->assertSame('Website durchsuchen', $replacement->get('settings.views_label'));

    // A German visitor's configuration is German; the English one is not.
    \Drupal::languageManager()->setConfigOverrideLanguage(ConfigurableLanguage::load('de'));
    $this->assertSame('Suchergebnisse', strip_tags((string) \Drupal::config('views.view.site_search_node_search')->get($default . 'header.area_text_custom.content')));
    \Drupal::languageManager()->setConfigOverrideLanguage(ConfigurableLanguage::load('en'));
    $this->assertSame('Search results', strip_tags((string) \Drupal::config('views.view.site_search_node_search')->get($default . 'header.area_text_custom.content')));

    // Translations are part of what the switch made: they survive cutover,
    // an edit to one counts as an edit, and they go with the view.
    $this->assertSame(SwitchLedger::OWNED, $this->ledger()->ownership('views.view.site_search_node_search'));
    \Drupal::service('search_api_switch.cutover')->execute(FALSE);
    $this->assertSame('Suche', $this->languages()->getLanguageConfigOverride('de', 'views.view.site_search_node_search')->get($default . 'title'));
    $this->assertSame(SwitchLedger::OWNED, $this->ledger()->ownership('views.view.site_search_node_search'));
    $this->languages()->getLanguageConfigOverride('de', 'views.view.site_search_node_search')->set($default . 'title', 'Suche bei Acme')->save();
    $this->assertSame(SwitchLedger::CHANGED, $this->ledger()->ownership('views.view.site_search_node_search'));
    $codes = array_map(static fn ($notice): string => $notice->code, \Drupal::service('search_api_switch.rollback')->checks(FALSE));
    $this->assertContains('changed', $codes);
    \Drupal::service('search_api_switch.rollback')->execute(TRUE);
    $this->assertTrue($this->languages()->getLanguageConfigOverride('de', 'views.view.site_search_node_search')->isNew());
    $this->assertTrue($this->languages()->getLanguageConfigOverride('de', 'block.block.stark_search_search_api')->isNew());
    $this->assertSame('Website durchsuchen', $this->languages()->getLanguageConfigOverride('de', 'block.block.stark_search')->get('settings.label'));
  }

  /**
   * Returns the configurable language manager of the Language module.
   */
  protected function languages(): ConfigurableLanguageManagerInterface {
    $manager = \Drupal::languageManager();
    $this->assertInstanceOf(ConfigurableLanguageManagerInterface::class, $manager);
    return $manager;
  }

  /**
   * Asserts the markup the test theme gives core's search block.
   */
  protected function assertCoreSearchBlock(string $html): void {
    // The theme's block and form templates, by plugin and form ID.
    $this->assertStringContainsString('acme-search-block', $html);
    $this->assertStringContainsString('acme-search-block-form', $html);
    $this->assertStringContainsString('role="search"', $html);
    // The theme's alteration of core's search form.
    $this->assertStringContainsString('placeholder="Search Acme"', $html);
    $this->assertStringContainsString('acme-search-submit', $html);
    // A search input with core's visually hidden "Search" label.
    $this->assertMatchesRegularExpression('#<input[^>]+type="search"#', $html);
    $this->assertMatchesRegularExpression('#<label[^>]*class="[^"]*visually-hidden[^"]*"[^>]*>\s*Search\s*</label>#', $html);
  }

  /**
   * Renders a block entity in the active theme.
   */
  protected function renderBlock(string $id): string {
    $build = \Drupal::entityTypeManager()->getViewBuilder('block')->view($this->loadBlock($id));
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * Renders the switched results page for keywords.
   */
  protected function renderResults(string $keys): string {
    $view = $this->loadView('site_search_node_search')->getExecutable();
    $view->setExposedInput(['keys' => $keys]);
    $build = $view->buildRenderable(DefinitionBuilder::PAGE_DISPLAY);
    $this->assertIsArray($build);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $view->destroy();
    return $html;
  }

}
