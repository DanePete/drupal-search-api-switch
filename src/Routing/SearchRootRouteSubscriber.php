<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\search_api_switch\Controller\SearchRootController;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Symfony\Component\Routing\RouteCollection;

/**
 * Keeps /search pointing at the switched default search page after cutover.
 *
 * Core redirects /search to its default search page. When the switch took
 * that page over without answering on /search itself (the operator opted
 * out, or something else holds /search), cutover disables the core page and
 * core would redirect to whichever page is enabled next, often user search,
 * which most visitors may not use. This keeps the redirect where it was: the
 * same path, now answered by the new view. Rolling back restores core's own
 * route, since this only acts while the switch is cut over.
 */
class SearchRootRouteSubscriber extends RouteSubscriberBase {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected SwitchLedger $ledger,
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
    if ($this->ledger->stage() !== SwitchLedger::STAGE_CUTOVER) {
      return;
    }
    $route = $collection->get('search.view');
    // Absent once no core page is enabled; a view's own when one answers on
    // /search.
    if ($route === NULL || $route->getDefault('view_id') !== NULL) {
      return;
    }
    foreach ($this->ledger->pages() as $page) {
      if ($page['default'] && !$page['search_root'] && $page['path'] !== '') {
        $route->setDefaults([
          '_controller' => SearchRootController::class . '::redirectToPath',
          '_title' => 'Search',
          'search_api_switch_path' => $page['path'],
        ]);
        // Core's own requirement for /search; the view checks its access.
        $route->setRequirements(['_permission' => 'search content']);
        $options = $route->getOptions();
        unset($options['parameters']);
        $route->setOptions($options);
        return;
      }
    }
  }

}
