<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Switch;

use Drupal\search_api_switch\Analysis\SiteAnalysis;
use Drupal\search_api_switch\Analysis\SiteAnalyzer;
use Drupal\search_api_switch\Event\PlanAlterEvent;
use Drupal\search_api_switch\Event\SearchApiSwitchEvents;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Builds plans the same way everywhere: the UI, Drush and the applier.
 */
class SwitchPlanner {

  /**
   * Constructs the planner.
   */
  public function __construct(
    protected SiteAnalyzer $analyzer,
    protected PlanBuilder $builder,
    protected SwitchLedger $ledger,
    protected EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Analyzes the site for the given options.
   */
  public function analyze(PlanOptions $options): SiteAnalysis {
    $own_views = array_map(static fn (array $page): string => (string) $page['view'], $this->ledger->pages());
    return $this->analyzer->analyze($options, $own_views);
  }

  /**
   * Builds the plan for an analysis and lets modules add findings.
   */
  public function build(SiteAnalysis $analysis, PlanOptions $options): Plan {
    $plan = $this->builder->build($analysis, $options);
    $this->eventDispatcher->dispatch(new PlanAlterEvent($analysis, $plan), SearchApiSwitchEvents::PLAN_ALTER);
    return $plan;
  }

  /**
   * Analyzes the site and builds the plan.
   */
  public function plan(PlanOptions $options): Plan {
    return $this->build($this->analyze($options), $options);
  }

}
