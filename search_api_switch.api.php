<?php

/**
 * @file
 * Documents the events Search API Switch dispatches.
 *
 * Search API Switch defines no hooks. It dispatches two events, so a site or
 * a module can add its own findings to a plan and adjust what gets created.
 * Subscribe to them like any Symfony event:
 *
 * @code
 * # my_module.services.yml
 * services:
 *   my_module.switch_subscriber:
 *     class: Drupal\my_module\EventSubscriber\SwitchSubscriber
 *     tags:
 *       - { name: event_subscriber }
 * @endcode
 *
 * @code
 * namespace Drupal\my_module\EventSubscriber;
 *
 * use Drupal\Core\StringTranslation\TranslatableMarkup;
 * use Drupal\search_api_switch\Event\DefinitionAlterEvent;
 * use Drupal\search_api_switch\Event\PlanAlterEvent;
 * use Drupal\search_api_switch\Event\SearchApiSwitchEvents;
 * use Drupal\search_api_switch\Plan\Notice;
 * use Drupal\search_api_switch\Plan\Severity;
 * use Symfony\Component\EventDispatcher\EventSubscriberInterface;
 *
 * class SwitchSubscriber implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [
 *       SearchApiSwitchEvents::PLAN_ALTER => 'onPlan',
 *       SearchApiSwitchEvents::DEFINITION_ALTER => 'onDefinition',
 *     ];
 *   }
 *
 *   // Stop the switch while a custom search page still needs rebuilding.
 *   // Plans are rebuilt right before they are applied, so this must give
 *   // the same answer every time for the same site.
 *   public function onPlan(PlanAlterEvent $event): void {
 *     if (isset($event->analysis->pages['acme_parts'])) {
 *       $event->plan->addNotice(new Notice(
 *         Severity::Error,
 *         'acme_parts_search',
 *         new TranslatableMarkup('Rebuild the parts search as a view before switching.'),
 *         'acme_parts',
 *       ));
 *     }
 *   }
 *
 *   // Index the "field_part_number" field too, and show 20 results a page.
 *   public function onDefinition(DefinitionAlterEvent $event): void {
 *     $values = $event->getValues();
 *     if ($event->kind === DefinitionAlterEvent::INDEX) {
 *       $values['field_settings']['field_part_number'] = [
 *         'label' => 'Part number',
 *         'type' => 'string',
 *         'datasource_id' => 'entity:node',
 *         'property_path' => 'field_part_number',
 *       ];
 *     }
 *     if ($event->kind === DefinitionAlterEvent::VIEW) {
 *       $values['display']['default']['display_options']['pager']['options']['items_per_page'] = 20;
 *     }
 *     $event->setValues($values);
 *   }
 *
 * }
 * @endcode
 *
 * What a DEFINITION_ALTER subscriber adds is part of the created
 * configuration: it is recorded in the ledger and removed by a rollback. The
 * ID of an entity cannot be changed, because the plan and the ledger refer to
 * it. Blocks placed late are created at cutover, so the event fires then
 * too.
 *
 * A finding added in PLAN_ALTER is part of the plan's fingerprint unless it
 * is volatile: one that changes with content rather than configuration
 * (counts, progress) should be created with its last argument, $volatile,
 * set to TRUE, so it does not invalidate a plan someone has reviewed.
 *
 * @see \Drupal\search_api_switch\Event\SearchApiSwitchEvents
 * @see \Drupal\search_api_switch\Event\PlanAlterEvent
 * @see \Drupal\search_api_switch\Event\DefinitionAlterEvent
 */
