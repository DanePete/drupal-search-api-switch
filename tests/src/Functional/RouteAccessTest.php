<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_switch\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that every route of the module is limited to its permission.
 */
#[Group('search_api_switch')]
#[RunTestsInSeparateProcesses]
class RouteAccessTest extends SwitchFunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'help', 'node', 'search', 'search_api', 'search_api_switch', 'views'];

  /**
   * Anonymous and unprivileged users are denied; operators are allowed.
   */
  public function testRouteAccess(): void {
    $paths = [
      'admin/config/search/search-api-switch',
      'admin/config/search/search-api-switch/verify',
      'admin/config/search/search-api-switch/cutover',
      'admin/config/search/search-api-switch/rollback',
    ];
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Administering search or site configuration is not enough.
    $this->drupalLogin($this->drupalCreateUser([
      'administer search',
      'administer site configuration',
      'access administration pages',
    ]));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->operator);
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
    // The switch is listed under Search and metadata.
    $this->drupalGet('admin/config/search');
    $this->assertSession()->linkExists('Switch to Search API');
  }

  /**
   * The help page explains every step.
   */
  public function testHelpPage(): void {
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('admin/help/search_api_switch');
    $this->assertSession()->statusCodeEquals(200);
    foreach (['Plan', 'Apply', 'Verify', 'Cut over', 'Roll back', 'search-api-switch:plan'] as $text) {
      $this->assertSession()->pageTextContains($text);
    }
  }

  /**
   * The permission is flagged as restricted.
   */
  public function testPermissionIsRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer search_api_switch']['restrict access']);
  }

}
