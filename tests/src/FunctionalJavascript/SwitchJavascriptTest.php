<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\block\Entity\Block;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\search\Entity\SearchPage;
use Drupal\search\Plugin\SearchIndexingInterface;
use Drupal\Tests\search_api_switch\Traits\RequiresSearchTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use WebDriver\Key;

/**
 * Tests the switch in a real browser: batches, the header form, keyboard.
 *
 * The module ships no JavaScript of its own; what runs in the browser is
 * core's batch progress (applying and indexing), the views exposed form that
 * replaces the search block, and the default theme's own header search.
 * The default front-end theme of each core major is used: Olivero on Drupal
 * 11, with its collapsible header search in the primary and secondary menu,
 * and Default Admin on Drupal 12, where Olivero left core. Waits are on
 * conditions only.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class SwitchJavascriptTest extends WebDriverTestBase {

  use RequiresSearchTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    // As on a standard site: signed-in pages stream placeholders.
    'big_pipe',
    'block',
    'link',
    'menu_link_content',
    'node',
    'search',
    'search_api',
    'search_api_switch',
    'search_api_switch_backend_test',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Whether the front-end theme is Olivero.
   */
  protected bool $olivero;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->requireSearch();
    static::$modules = array_values(array_unique(array_merge(static::$modules, static::searchPluginModules())));
    $this->olivero = version_compare(\Drupal::VERSION, '12.0.0-dev', '<');
    $this->defaultTheme = $this->olivero ? 'olivero' : 'default_admin';
    parent::setUp();
    if ($this->olivero) {
      $this->container->get('theme_installer')->install(['claro']);
      $this->config('system.theme')->set('admin', 'claro')->save();
    }
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $id) {
      $role = Role::load($id);
      $this->assertNotNull($role);
      $role->grantPermission('access content')->grantPermission('search content')->save();
    }
    $page = SearchPage::load('node_search') ?? SearchPage::create(['id' => 'node_search', 'plugin' => 'node_search']);
    $page->set('label', 'Content')->set('path', 'node')->enable()->save();
    // Enough content for the indexing batch to take several passes.
    for ($i = 1; $i <= 60; $i++) {
      $this->drupalCreateNode(['type' => 'article', 'title' => sprintf('Acme catalogue item %02d', $i)]);
    }
    $this->drupalCreateNode(['type' => 'article', 'title' => 'Northwind tea imports']);
    $plugin = $this->container->get('plugin.manager.search')->createInstance('node_search');
    $this->assertInstanceOf(SearchIndexingInterface::class, $plugin);
    $plugin->updateIndex();
    if ($this->olivero) {
      // Olivero brings its two header search blocks along, as on a site
      // installed with the standard profile.
      $this->assertNotNull(Block::load('olivero_search_form_narrow'));
      $this->assertNotNull(Block::load('olivero_search_form_wide'));
      // A main navigation link, as on any real site. Olivero's header search
      // script closes the navigation's submenus when it opens, and throws
      // while the main menu is empty, with core's search block as with this
      // one.
      $this->assertNotNull(Block::load('olivero_main_menu'));
      MenuLinkContent::create([
        'title' => 'Acme catalogue',
        'link' => ['uri' => 'internal:/node'],
        'menu_name' => 'main',
      ])->save();
    }
    else {
      $this->drupalPlaceBlock('search_form_block', ['id' => 'site_search', 'region' => 'header', 'label' => 'Search']);
    }
  }

  /**
   * Applies, indexes and cuts over through the UI, then searches by keyboard.
   */
  public function testSwitchInTheBrowser(): void {
    $assert = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->getSession()->resizeWindow(1280, 1024);
    $this->drupalLogin($this->drupalCreateUser([
      'administer search_api_switch',
      'access administration pages',
      'view the administration theme',
    ]));

    $this->drupalGet('admin/config/search/search-api-switch');
    $this->screenshot('plan');
    $page->pressButton('Apply this plan');
    // The apply batch, then Search API's indexing batch, run over AJAX.
    $this->assertTrue($assert->waitForText('The plan was applied.', 60000));
    // The indexing batch can still be finishing when the message appears.
    $this->assertTrue($assert->waitForText('61 of 61 items indexed', 60000));
    $this->screenshot('applied');

    $this->drupalGet('admin/config/search/search-api-switch/verify');
    $page->fillField('Queries', "acme\nnorthwind");
    $page->pressButton('Compare');
    $this->assertTrue($assert->waitForText('Compared 2 queries.'));
    $this->screenshot('verify');

    $this->drupalGet('admin/config/search/search-api-switch/cutover');
    $this->screenshot('cutover');
    $page->pressButton('Cut over');
    $this->assertTrue($assert->waitForText('The site now searches with Search API.'));

    $this->drupalGet('admin/config/search/search-api-switch/rollback');
    $this->screenshot('rollback');

    // Signed in, with BigPipe, the theme's header search still works: the
    // replacement block is in the page when the theme's script looks for it.
    if ($this->olivero) {
      $this->drupalGet('<front>');
      $this->assertNotNull($this->openOliveroWideSearch());
    }
    $this->drupalLogout();

    // A visitor searches from the header, by keyboard.
    $this->drupalGet('<front>');
    $field = $this->olivero ? $this->openOliveroWideSearch() : $assert->waitForElementVisible('css', '#block-site-search-search-api input[name="keys"]');
    $this->assertNotNull($field);
    $this->assertLooksLikeCoreSearchField($field);
    $this->screenshot('header-desktop');
    // A native Enter keystroke, as a keyboard user submits the form.
    $field->setValue('northwind' . Key::ENTER);
    // The front page lists content too, so wait for the results list: core's
    // item list, which Olivero marks "search-results" and Stark leaves bare.
    $this->assertNotNull($assert->waitForElement('css', 'ol.search-results, ol > li > h3 > a'));
    $assert->pageTextContains('Northwind tea imports');
    $this->assertStringContainsString('/search/node?keys=northwind', $this->getUrl());
    $assert->pageTextNotContains('Acme catalogue item 01');

    // As in core: the form, then the "Search results" heading, then the
    // results.
    $order = $this->getSession()->evaluateScript(<<<'JS'
      (function () {
        const form = document.getElementById('views-exposed-form-site-search-node-search-page');
        const heading = Array.from(document.querySelectorAll('h2')).find((h) => h.textContent.trim() === 'Search results');
        const list = document.querySelector('ol.search-results') || (document.querySelector('ol > li > h3 > a') || {closest: () => null}).closest('ol');
        if (!form || !heading || !list) {
          return 'missing';
        }
        const after = (a, b) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
        return after(form, heading) && after(heading, list) ? 'form-heading-list' : 'wrong';
      })()
    JS);
    $this->assertSame('form-heading-list', $order);

    // Paging links keep core's ?page= form.
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $assert->elementsCount('css', $this->olivero ? 'ol.search-results > li' : 'ol > li > h3 > a', 10);
    $next = $assert->waitForElementVisible('css', '.pager__item--next a');
    $this->assertNotNull($next);
    $this->assertStringContainsString('page=1', (string) $next->getAttribute('href'));
    $this->screenshot('results');

    // On a phone the header search is in the mobile navigation (Olivero) or
    // the header; it is reachable and labelled the same way.
    $this->getSession()->resizeWindow(390, 844);
    $this->drupalGet('<front>');
    if ($this->olivero) {
      $toggle = $assert->waitForElementVisible('css', 'button.mobile-nav-button');
      $this->assertNotNull($toggle);
      $toggle->click();
      $field = $assert->waitForElementVisible('css', '#block-olivero-search-form-narrow-search-api.block-search-narrow input[type="search"]');
    }
    else {
      $field = $assert->waitForElementVisible('css', '#block-site-search-search-api input[name="keys"]');
    }
    $this->assertNotNull($field);
    $this->assertLooksLikeCoreSearchField($field);
    $this->assertTrue($this->getSession()->evaluateScript(sprintf(<<<'JS'
      (function () {
        const field = document.getElementById(%s);
        field.focus();
        const box = field.getBoundingClientRect();
        return document.activeElement === field && field.tabIndex >= 0 && box.width > 0 && box.right <= window.innerWidth + 1;
      })()
    JS, json_encode($field->getAttribute('id')))), 'The phone header search can be focused and fits the screen.');
    $this->screenshot('header-phone');
    $field->setValue('northwind' . Key::ENTER);
    $this->assertNotNull($assert->waitForElement('css', 'ol.search-results, ol > li > h3 > a'));
    $assert->pageTextContains('Northwind tea imports');
    $this->screenshot('results-phone');
  }

  /**
   * Opens Olivero's wide header search and returns its field.
   */
  protected function openOliveroWideSearch(): NodeElement {
    $assert = $this->assertSession();
    // The replacement renders through Olivero's own header search template:
    // a toggle button, with the form hidden until it is pressed.
    $block = $assert->elementExists('css', '#block-olivero-search-form-wide-search-api.block-search-wide');
    $button = $block->find('css', 'button.block-search-wide__button');
    $this->assertNotNull($button);
    $this->assertTrue($button->isVisible());
    $field = $block->find('css', 'input[type="search"][name="keys"]');
    $this->assertNotNull($field);
    $this->assertFalse($field->isVisible(), 'The wide search stays collapsed until opened.');
    $button->click();
    $field = $assert->waitForElementVisible('css', '#block-olivero-search-form-wide-search-api input[type="search"]');
    $this->assertNotNull($field);
    // Olivero's own treatment of the core search form.
    $this->assertSame('Search by keyword or phrase.', $field->getAttribute('placeholder'));
    $assert->elementExists('css', '#block-olivero-search-form-wide-search-api button.search-form__submit .icon--search');
    return $field;
  }

  /**
   * Asserts a field is labelled and typed like core's search block field.
   */
  protected function assertLooksLikeCoreSearchField(NodeElement $field): void {
    $this->assertSame('search', $field->getAttribute('type'));
    $label = $this->getSession()->getPage()->find('css', sprintf('label[for="%s"]', $field->getAttribute('id')));
    $this->assertNotNull($label);
    $this->assertSame('Search', trim($label->getText() ?: (string) $label->getHtml()));
    $this->assertStringContainsString('visually-hidden', (string) $label->getAttribute('class'));
  }

  /**
   * Saves a screenshot when browser output is being kept, for design review.
   */
  protected function screenshot(string $name): void {
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (is_string($directory) && $directory !== '' && is_dir($directory) && is_writable($directory)) {
      $this->createScreenshot($directory . '/search_api_switch-' . $name . '.png');
    }
  }

}
