<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api_switch\Analysis\SiteAnalysis;
use Drupal\search_api_switch\Plan\Plan;

/**
 * Lets modules add findings to a plan.
 */
final class PlanAlterEvent extends Event {

  /**
   * Constructs the event.
   */
  public function __construct(
    public readonly SiteAnalysis $analysis,
    public readonly Plan $plan,
  ) {}

}
