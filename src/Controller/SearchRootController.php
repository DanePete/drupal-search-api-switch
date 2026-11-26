<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Controller;

use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Redirects /search to the path of the switched default search page.
 *
 * @see \Drupal\search_api_switch\Routing\SearchRootRouteSubscriber
 */
class SearchRootController {

  /**
   * Redirects as core's /search did: to the page, without the query string.
   *
   * @param string $search_api_switch_path
   *   The path of the switched default search page, without a leading
   *   slash.
   */
  public function redirectToPath(string $search_api_switch_path): RedirectResponse {
    return new RedirectResponse(Url::fromUserInput('/' . $search_api_switch_path)->setAbsolute()->toString());
  }

}
