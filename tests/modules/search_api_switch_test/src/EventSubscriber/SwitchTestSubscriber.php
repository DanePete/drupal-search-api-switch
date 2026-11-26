<?php

declare(strict_types=1);

namespace Drupal\search_api_switch_test\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Drupal\search_api_switch\Event\DefinitionAlterEvent;
use Drupal\search_api_switch\Event\PlanAlterEvent;
use Drupal\search_api_switch\Event\SearchApiSwitchEvents;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\Severity;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reacts to the switch events as a site-specific module would.
 *
 * State keys steer it: "search_api_switch_test.block" adds an error notice,
 * "search_api_switch_test.fail" names a definition kind to throw on.
 */
class SwitchTestSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      SearchApiSwitchEvents::PLAN_ALTER => 'onPlanAlter',
      SearchApiSwitchEvents::DEFINITION_ALTER => 'onDefinitionAlter',
    ];
  }

  /**
   * Adds a site-specific finding.
   */
  public function onPlanAlter(PlanAlterEvent $event): void {
    $event->plan->addNotice(new Notice(Severity::Info, 'acme_checked', 'Acme checked the plan.'));
    if ($this->state->get('search_api_switch_test.block')) {
      $event->plan->addNotice(new Notice(Severity::Error, 'acme_freeze', 'Acme is in a change freeze.'));
    }
  }

  /**
   * Adjusts or sabotages what the switch creates.
   */
  public function onDefinitionAlter(DefinitionAlterEvent $event): void {
    if ($this->state->get('search_api_switch_test.fail') === $event->kind) {
      throw new \RuntimeException('Simulated failure while creating a ' . $event->kind . '.');
    }
    if ($event->kind === DefinitionAlterEvent::VIEW) {
      $values = $event->getValues();
      $values['description'] = 'Acme search results, adjusted by a subscriber.';
      $event->setValues($values);
    }
  }

}
