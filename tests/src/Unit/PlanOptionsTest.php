<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Unit;

use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests option parsing and the ledger's content hash.
 */
#[CoversClass(PlanOptions::class)]
#[CoversClass(SwitchLedger::class)]
#[Group('search_api_switch')]
class PlanOptionsTest extends UnitTestCase {

  /**
   * Loose input (forms, Drush) becomes canonical options.
   */
  public function testFromValues(): void {
    $options = PlanOptions::fromValues([
      'server' => ' acme_solr ',
      'pages' => 'node_search, acme_catalogue,node_search',
      'language' => 'current',
      'search_root' => '0',
    ]);
    $this->assertSame('acme_solr', $options->server);
    $this->assertSame(['acme_catalogue', 'node_search'], $options->pages);
    $this->assertSame('current', $options->language);
    $this->assertFalse($options->searchRoot);

    $defaults = PlanOptions::fromValues([]);
    $this->assertSame(['server' => '', 'pages' => NULL, 'language' => 'all', 'search_root' => TRUE], $defaults->values());
    // An empty string means "the default", an empty list means "none".
    $this->assertNull(PlanOptions::fromValues(['pages' => ''])->pages);
    $this->assertSame([], PlanOptions::fromValues(['pages' => []])->pages);
    $this->assertSame(['node_search'], PlanOptions::fromValues(['pages' => ['node_search', '', 'node_search']])->pages);
  }

  /**
   * An unknown language mode is refused.
   */
  public function testUnknownLanguage(): void {
    $this->expectException(\InvalidArgumentException::class);
    PlanOptions::fromValues(['language' => 'klingon']);
  }

  /**
   * The hash ignores what changes by itself and nothing else.
   */
  public function testHashData(): void {
    $view = [
      'uuid' => 'a',
      'langcode' => 'en',
      'dependencies' => ['module' => ['search_api']],
      'label' => 'Search: Content',
      'display' => [
        'default' => ['display_options' => ['title' => 'Search'], 'cache_metadata' => ['max-age' => -1]],
      ],
    ];
    $same = $view;
    $same['uuid'] = 'b';
    $same['dependencies'] = ['module' => ['search_api', 'node']];
    $same['display']['default']['cache_metadata'] = ['max-age' => 0];
    $same['_core'] = ['default_config_hash' => 'x'];
    $this->assertSame(SwitchLedger::hashData($view), SwitchLedger::hashData($same));

    // Key order does not matter, list order does.
    $reordered = ['display' => $view['display'], 'label' => 'Search: Content', 'langcode' => 'en'];
    $this->assertSame(SwitchLedger::hashData($view), SwitchLedger::hashData($reordered));
    $edited = $view;
    $edited['display']['default']['display_options']['title'] = 'Find Acme products';
    $this->assertNotSame(SwitchLedger::hashData($view), SwitchLedger::hashData($edited));
    $this->assertNotSame(SwitchLedger::hashData(['l' => [1, 2]]), SwitchLedger::hashData(['l' => [2, 1]]));
  }

}
