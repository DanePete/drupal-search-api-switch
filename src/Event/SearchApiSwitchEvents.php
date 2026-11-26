<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Event;

/**
 * Names of the events Search API Switch dispatches.
 */
final class SearchApiSwitchEvents {

  /**
   * Dispatched after a plan is built, before anyone sees or applies it.
   *
   * Subscribers add notices for site-specific concerns; an error notice
   * stops the plan from being applied. Plans are rebuilt immediately before
   * applying, so a subscriber runs again then and must be deterministic.
   *
   * @see \Drupal\search_api_switch\Event\PlanAlterEvent
   */
  public const PLAN_ALTER = 'search_api_switch.plan_alter';

  /**
   * Dispatched before each server, index, view or block is created.
   *
   * Subscribers may adjust the entity values: add index fields, change the
   * view's markup, and so on. Whatever is created is recorded in the ledger
   * and removed again by a rollback.
   *
   * @see \Drupal\search_api_switch\Event\DefinitionAlterEvent
   */
  public const DEFINITION_ALTER = 'search_api_switch.definition_alter';

}
