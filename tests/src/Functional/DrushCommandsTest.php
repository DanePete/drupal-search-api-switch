<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests every step through Drush, as a deploy script would run it.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class DrushCommandsTest extends SwitchFunctionalTestBase {

  use DrushTestTrait;

  /**
   * Plan as JSON, apply with a fingerprint, verify, cut over, roll back.
   */
  public function testDeployScript(): void {
    $this->drush('search-api-switch:plan', [], ['format' => 'json']);
    $plan = json_decode($this->getOutput(), TRUE);
    $this->assertIsArray($plan);
    $this->assertFalse($plan['blocked']);
    $this->assertSame('migrate', $plan['pages']['node_search']['decision']);
    $this->assertSame(64, strlen($plan['fingerprint']));

    // Malformed options are refused with a message, not a stack trace.
    $this->drush('search-api-switch:plan', [], ['language' => 'klingon'], NULL, NULL, 1);
    $this->assertErrorContains('Unknown language mode');
    $this->drush('search-api-switch:plan', [], ['format' => 'xml'], NULL, NULL, 1);
    $this->assertErrorContains('Unknown format');

    // The human format shows the same fingerprint.
    $this->drush('search-api-switch:plan');
    $this->assertStringContainsString($plan['fingerprint'], $this->getOutput());

    // A fingerprint prefix too short to mean anything is refused.
    $this->drush('search-api-switch:apply', [], ['fingerprint' => substr($plan['fingerprint'], 0, 1), 'yes' => NULL], NULL, NULL, 1);
    $this->assertErrorContains('Give at least the first 12 characters of the fingerprint');
    // A stale fingerprint is refused and changes nothing.
    $this->drush('search-api-switch:apply', [], ['fingerprint' => str_repeat('0', 12), 'yes' => NULL], NULL, NULL, 1);
    $this->assertErrorContains('the site changed since the plan was reviewed');
    $this->drush('search-api-switch:status', [], ['format' => 'json']);
    $this->assertSame('', json_decode($this->getOutput(), TRUE)['stage']);

    $this->drush('search-api-switch:apply', [], ['fingerprint' => substr($plan['fingerprint'], 0, 12), 'yes' => NULL]);
    // Reported from the rebuilt container, so the list is complete. Drush
    // writes its success blocks to the error stream.
    $applied = (string) preg_replace('/\s+/', '', $this->getOutput() . $this->getErrorOutput());
    $this->assertStringContainsString('views.view.site_search_node_search', $applied);
    $this->assertStringContainsString('Indexed5items', $applied);
    $this->drush('search-api-switch:status', [], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE);
    $this->assertSame('applied', $status['stage']);
    $this->assertSame(['total' => 5, 'remaining' => 0], $status['index']);
    $this->assertCount(4, $status['created']);
    $this->assertSame(['search_api_db', 'search_api_switch_theme'], $status['installed_modules']);

    $this->drush('search-api-switch:verify', [], ['queries' => 'acme,northwind', 'format' => 'json']);
    $report = json_decode($this->getOutput(), TRUE);
    $this->assertSame(1.0, (float) $report['summary']['mean_recall']);
    // A deploy step can demand more than it gets.
    $this->drush('search-api-switch:verify', [], ['queries' => 'zeppelin', 'min-found' => 50], NULL, NULL, 1);

    $this->drush('search-api-switch:cutover', [], ['yes' => NULL]);
    $this->drush('search-api-switch:status', [], ['format' => 'json']);
    $this->assertSame('cutover', json_decode($this->getOutput(), TRUE)['stage']);
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $this->assertSession()->elementExists('css', 'form#views-exposed-form-site-search-node-search-page');
    $this->assertSession()->pageTextContains('Acme rocket skates review');

    $this->drush('search-api-switch:rollback', [], ['yes' => NULL]);
    $this->drush('search-api-switch:status', [], ['format' => 'json']);
    $this->assertSame('', json_decode($this->getOutput(), TRUE)['stage']);
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $this->assertSession()->elementExists('css', 'form#search-block-form');
  }

  /**
   * Cutting over can uninstall Search in the same step.
   */
  public function testCutoverUninstallsSearch(): void {
    $this->drush('search-api-switch:apply', [], ['yes' => NULL]);
    // Refused without --yes: nothing changes.
    $this->drush('search-api-switch:cutover', [], ['uninstall-search' => NULL, 'no' => NULL], NULL, NULL, 1);
    $this->drush('search-api-switch:cutover', [], ['uninstall-search' => NULL, 'yes' => NULL]);
    $this->drush('search-api-switch:status', [], ['format' => 'json']);
    $this->assertSame('finalized', json_decode($this->getOutput(), TRUE)['stage']);
    $this->drush('pm:list', [], ['status' => 'enabled', 'format' => 'json']);
    $this->assertArrayNotHasKey('search', json_decode($this->getOutput(), TRUE));
    $this->drupalGet('search/node', ['query' => ['keys' => 'acme']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Acme anvils for every workshop');
    // Rolling back is no longer possible, and says why.
    $this->drush('search-api-switch:rollback', [], ['yes' => NULL], NULL, NULL, 1);
    $this->assertErrorContains('cannot be rolled back');
  }

  /**
   * Asserts the error output contains text, ignoring all whitespace.
   *
   * Symfony Console wraps error blocks at the terminal width, even inside
   * words, so whitespace cannot be compared.
   */
  protected function assertErrorContains(string $text): void {
    $strip = static fn (string $value): string => (string) preg_replace('/\s+/', '', $value);
    $this->assertStringContainsString($strip($text), $strip($this->getErrorOutput()));
  }

}
