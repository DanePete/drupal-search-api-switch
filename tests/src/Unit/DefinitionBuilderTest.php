<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Unit;

use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\DefinitionBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the values of the views the switch creates.
 */
#[CoversClass(DefinitionBuilder::class)]
#[Group('search_api_switch')]
class DefinitionBuilderTest extends UnitTestCase {

  /**
   * The builder under test.
   */
  protected DefinitionBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->builder = new DefinitionBuilder($this->getConfigFactoryStub(['filter.settings' => ['fallback_format' => 'plain_text']]));
    $this->builder->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Builds the view of a page with a label that needs escaping in HTML.
   *
   * @return array<string, mixed>
   *   The view values.
   */
  protected function view(string $label, bool $theme_compat = FALSE): array {
    $page = ['id' => 'acme_search', 'label' => $label, 'view' => 'site_search_acme_search', 'paths' => ['search/acme']];
    $access = ['type' => 'perm', 'perm' => 'access content', 'roles' => []];
    return $this->builder->view($page, 'site_search_content', $access, PlanOptions::LANGUAGE_ALL, 3, 'en', $theme_compat);
  }

  /**
   * Configuration holds plain text: no escaping, no placeholder markup.
   */
  public function testTextsArePlain(): void {
    $view = $this->view("Northwind & Acme's catalogue");
    $this->assertSame("Search: Northwind & Acme's catalogue", $view['label']);
    $this->assertSame("Created by Search API Switch to replace the core \"Northwind & Acme's catalogue\" search page.", $view['description']);
    $this->assertSame("Answers on /search/acme, where core search page \"Northwind & Acme's catalogue\" answered.", $view['display']['page']['display_options']['display_description']);
    $this->assertSame("Search form: Northwind & Acme's catalogue", $view['display'][DefinitionBuilder::FORM_DISPLAY]['display_options']['block_description']);
    $flat = json_encode($view, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('&amp;', $flat);
    $this->assertStringNotContainsString('&#039;', $flat);
    $this->assertStringNotContainsString('class=\\"placeholder', $flat);
  }

  /**
   * The block form is labelled like core's block form, the page like core's.
   */
  public function testLabels(): void {
    $view = $this->view('Content', TRUE);
    $this->assertSame('Enter your keywords', $view['display']['default']['display_options']['filters']['search_api_fulltext']['expose']['label']);
    $form = $view['display'][DefinitionBuilder::FORM_DISPLAY]['display_options'];
    $this->assertSame(['filters' => FALSE, 'filter_groups' => FALSE], $form['defaults']);
    $this->assertSame('Search', $form['filters']['search_api_fulltext']['expose']['label']);
    // Everything else about the filter is the same.
    $default = $view['display']['default']['display_options']['filters'];
    $default['search_api_fulltext']['expose']['label'] = 'Search';
    $this->assertSame($default, $form['filters']);
    $this->assertSame(['core_search' => TRUE], $view['third_party_settings']['search_api_switch_theme']);
    $this->assertArrayNotHasKey('third_party_settings', $this->view('Content'));
  }

  /**
   * Translations hold only the strings that differ, and never a changed one.
   */
  public function testChangedStrings(): void {
    $view = static fn (string $label, string $next): array => [
      'id' => 'x',
      'label' => $label,
      'display' => ['default' => ['title' => $label, 'pager' => ['next' => $next, 'items' => 10]]],
    ];
    $original = $view('Search', 'Next ›');
    $changed = DefinitionBuilder::changedStrings($original, $view('Suche', 'Weiter ›'));
    $expected = [
      'label' => 'Suche',
      'display' => ['default' => ['title' => 'Suche', 'pager' => ['next' => 'Weiter ›']]],
    ];
    $this->assertSame($expected, $changed);

    // A subscriber changed the title before it was saved: that title is
    // theirs and is not translated over.
    $saved = $original;
    $saved['display']['default']['title'] = 'Acme search';
    $expected = ['label' => 'Suche', 'display' => ['default' => ['pager' => ['next' => 'Weiter ›']]]];
    $this->assertSame($expected, DefinitionBuilder::unaltered($changed, $original, $saved));
    $this->assertSame([], DefinitionBuilder::changedStrings($original, $original));
  }

}
