<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Routing;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\search_api_switch\Controller\SearchRootController;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Keeps /search pointing at the switched default search page after cutover.
 *
 * Core redirects /search to its default search page. When the switch took
 * that page over without answering on /search itself (the operator opted
 * out, or something else holds /search), cutover disables the core page and
 * core would redirect to whichever page is enabled next, often user search,
 * which most visitors may not use, and when no page is left enabled, or
 * Search is uninstalled, core drops /search altogether. This keeps the
 * redirect where it was: the same path, now answered by the new view.
 * Rolling back restores core's own route, since this only acts once the
 * switch is cut over.
 */
class SearchRootRouteSubscriber extends RouteSubscriberBase {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected SwitchLedger $ledger,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After Views (-175), so a view that took /search over is respected.
    $events[RoutingEvents::ALTER] = ['onAlterRoutes', -200];
    return $events;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if (!in_array($this->ledger->stage(), [SwitchLedger::STAGE_CUTOVER, SwitchLedger::STAGE_FINALIZED], TRUE)) {
      return;
    }
    $path = NULL;
    foreach ($this->ledger->pages() as $page) {
      if ($page['default'] && !$page['search_root'] && $page['path'] !== '') {
        $path = $page['path'];
        break;
      }
    }
    if ($path === NULL) {
      return;
    }
    $route = $collection->get('search.view');
    if ($route === NULL) {
      // Core builds its route only while a search page is enabled, and not
      // at all once Search is uninstalled. Add it back, unless something
      // else answers on /search: the plan left /search to that.
      foreach ($collection as $other) {
        if ($other->getPath() === '/search') {
          return;
        }
      }
      $route = new Route('/search');
      $collection->add('search.view', $route);
    }
    elseif ($route->getDefault('view_id') !== NULL) {
      // A view's own, when one answers on /search.
      return;
    }
    $route->setDefaults([
      '_controller' => SearchRootController::class . '::redirectToPath',
      '_title' => 'Search',
      'search_api_switch_path' => $path,
    ]);
    // Core's own requirement for /search while Search is installed; the view
    // checks its own access. Once Search is gone the permission is too, and
    // the redirect itself reveals nothing, so it is open like the path it
    // points to.
    $route->setRequirements($this->moduleHandler->moduleExists('search')
      ? ['_permission' => 'search content']
      : ['_access' => 'TRUE']);
    $options = $route->getOptions();
    unset($options['parameters']);
    $route->setOptions($options);
  }

}
