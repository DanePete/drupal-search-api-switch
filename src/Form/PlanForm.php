<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\IndexingBatchHelperInterface;
use Drupal\search_api_switch\Analysis\SiteAnalysis;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanBuilder;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Switch\SwitchApplier;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Switch\SwitchPlanner;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shows the plan and applies it; once applied, shows what was built.
 *
 * Nothing is written by viewing or updating the plan. "Apply" rebuilds the
 * plan from the submitted options and only proceeds when its fingerprint
 * matches the plan that was on screen.
 */
class PlanForm extends FormBase {

  use AutowireTrait;
  use SwitchRenderTrait;

  /**
   * Constructs the form.
   *
   * Services are protected, not private or readonly: forms are serialized
   * into the form cache when rebuilt.
   */
  public function __construct(
    protected SwitchPlanner $planner,
    protected SwitchApplier $applier,
    protected SwitchLedger $ledger,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'search_api.indexing_batch_helper')]
    protected IndexingBatchHelperInterface $indexingBatchHelper,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_switch_plan';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['class'][] = 'search-api-switch-form';
    if ($this->ledger->stage() !== SwitchLedger::STAGE_IDLE) {
      return $this->buildStatus($form);
    }

    $options = PlanOptions::fromValues((array) ($form_state->get('options') ?? []));
    $analysis = $this->planner->analyze($options);
    $plan = $this->planner->build($analysis, $options);

    $form['summary'] = $this->summary($analysis);
    $form['options'] = $this->optionsElement($analysis, $options);
    $form['notices'] = $this->noticeTable($plan->notices(), $this->t('Findings'));
    $form['pages'] = $this->pagesTable($plan);
    $form['blocks'] = $this->blocksTable($plan);
    $form['content'] = $this->bundlesTable($analysis);
    $form['steps'] = $this->stepList($plan->steps, $this->t('Applying this plan will'));
    $form['cutover_steps'] = $this->stepList($plan->cutoverSteps, $this->t('Cutting over will later'));
    $form['index'] = $this->indexDetails($plan);
    // A hidden field with a default, not a value element: Drupal rebuilds
    // the form when it is submitted, which would recompute a value element
    // from the site as it is then, and the check in applyPlan() would
    // compare the new plan with itself. The submitted field carries the
    // fingerprint of the plan that was on screen.
    $form['fingerprint'] = ['#type' => 'hidden', '#default_value' => $plan->fingerprint()];
    $form['fingerprint_display'] = [
      '#type' => 'item',
      '#title' => $this->t('Plan fingerprint'),
      '#markup' => '<code>' . substr($plan->fingerprint(), 0, 12) . '</code>',
      '#description' => $this->t('Drush prints the same fingerprint for the same plan: <code>drush search-api-switch:plan</code>.'),
    ];

    if ($plan->isBlocked()) {
      // Before the button, where keyboard and screen reader users reach it:
      // a disabled button cannot be focused to read a description.
      $form['blocked'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Resolve the errors in the findings above to apply the plan.'),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['apply'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply this plan'),
      '#button_type' => 'primary',
      '#submit' => ['::applyPlan'],
      '#disabled' => $plan->isBlocked(),
    ];
    return $form;
  }

  /**
   * Builds the status view shown once a plan has been applied.
   *
   * @param array<string, mixed> $form
   *   The form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  protected function buildStatus(array $form): array {
    $stage = $this->ledger->stage();
    $form['stage'] = [
      '#type' => 'item',
      '#title' => $this->t('Status'),
      '#markup' => '<p role="status">' . $this->stageLabel($stage) . '</p>',
    ];

    $rows = [];
    foreach ($this->ledger->created() as $name => $record) {
      $rows[] = [$name, $record['kind'], $this->ownershipLabel($this->ledger->ownership($name))];
    }
    $form['created'] = [
      '#type' => 'table',
      '#caption' => $this->t('Configuration created by the switch'),
      '#header' => [$this->t('Configuration'), $this->t('Kind'), $this->t('State')],
      '#rows' => $rows,
      '#empty' => $this->t('Nothing has been created.'),
    ];

    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $this->ledger->get('index'));
    if ($index instanceof IndexInterface && $index->status() && ($tracker = $index->getTrackerInstanceIfAvailable())) {
      $total = $tracker->getTotalItemsCount();
      $remaining = $tracker->getRemainingItemsCount();
      $form['progress'] = [
        '#type' => 'item',
        '#title' => $this->t('Index progress'),
        '#markup' => '<p>' . $this->t('@done of @total items indexed in %index.', [
          '@done' => $total - $remaining,
          '@total' => $total,
          '%index' => (string) $index->label(),
        ]) . '</p>',
      ];
      if ($remaining > 0) {
        $form['actions'] = ['#type' => 'actions'];
        $form['actions']['index'] = [
          '#type' => 'submit',
          '#value' => $this->t('Index the remaining @count items', ['@count' => $remaining]),
          '#submit' => ['::indexRemaining'],
        ];
      }
    }

    $links = [];
    if (in_array($stage, [SwitchLedger::STAGE_APPLIED, SwitchLedger::STAGE_CUTOVER], TRUE)) {
      $links[] = Link::createFromRoute($this->t('Compare both engines'), 'search_api_switch.verify')->toRenderable();
    }
    if ($stage === SwitchLedger::STAGE_APPLIED) {
      $links[] = Link::createFromRoute($this->t('Cut over'), 'search_api_switch.cutover')->toRenderable();
    }
    elseif ($stage === SwitchLedger::STAGE_CUTOVER && $this->moduleHandler->moduleExists('search')) {
      $links[] = Link::createFromRoute($this->t('Uninstall core Search to finish the switch'), 'search_api_switch.uninstall_search')->toRenderable();
    }
    if ($stage !== SwitchLedger::STAGE_FINALIZED) {
      $links[] = Link::createFromRoute($this->t('Roll back'), 'search_api_switch.rollback')->toRenderable();
    }
    $form['next'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Next steps'),
      '#items' => $links,
      '#empty' => $this->t('The switch is complete. Search API Switch can be uninstalled; what it built stays.'),
    ];
    return $form;
  }

  /**
   * Builds the options fieldset.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function optionsElement(SiteAnalysis $analysis, PlanOptions $options): array {
    $element = [
      '#type' => 'details',
      '#title' => $this->t('Options'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $servers = ['' => $this->t('Create a new database server')];
    foreach ($analysis->servers as $id => $server) {
      $servers[$id] = $this->t('@label (@backend)@disabled', [
        '@label' => $server['label'],
        '@backend' => $server['backend'],
        '@disabled' => $server['status'] ? '' : ' - ' . $this->t('disabled'),
      ]);
    }
    $element['server'] = [
      '#type' => 'select',
      '#title' => $this->t('Search API server'),
      '#options' => $servers,
      '#default_value' => $options->server,
      '#description' => $this->t('An existing server is used as it is and never deleted by a rollback. Choosing one contacts it to check it is reachable.'),
    ];
    $pages = [];
    $default_pages = [];
    foreach ($analysis->pages as $id => $page) {
      if (PlanBuilder::isSwitchable($page['plugin'])) {
        $google = in_array($page['plugin'], PlanBuilder::GOOGLE_PLUGINS, TRUE);
        $pages[$id] = $this->t('@label (/search/@path)@google@disabled', [
          '@label' => $page['label'],
          '@path' => $page['path'],
          '@google' => $google ? ' - ' . $this->t('Google results today') : '',
          '@disabled' => $page['status'] ? '' : ' - ' . $this->t('disabled in core'),
        ]);
        if ($options->pages === NULL ? $page['status'] && !$google : in_array($id, $options->pages, TRUE)) {
          $default_pages[] = $id;
        }
      }
    }
    if ($pages !== []) {
      $element['pages'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Search pages to switch'),
        '#description' => $this->t("Content search pages are selected by default. Pages that show Google's results are switched only if you select them: they will show this site's own content instead."),
        '#options' => $pages,
        '#default_value' => $default_pages,
      ];
    }
    $element['language'] = [
      '#type' => 'radios',
      '#title' => $this->t('Languages in results'),
      '#options' => [
        PlanOptions::LANGUAGE_ALL => $this->t('Every language, as core does'),
        PlanOptions::LANGUAGE_CURRENT => $this->t('Only the current content language'),
      ],
      '#default_value' => $options->language,
    ];
    $element['search_root'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also answer on /search'),
      '#description' => $this->t('Core redirects /search to the default search page. The new search can answer there directly; otherwise /search keeps redirecting to that page, now the new search.'),
      '#default_value' => $options->searchRoot,
    ];
    $element['update'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update the plan'),
      '#submit' => ['::updatePlan'],
    ];
    return $element;
  }

  /**
   * Builds the table of search pages.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function pagesTable(Plan $plan): array {
    $rows = [];
    foreach ($plan->pages as $page) {
      $migrate = $page['decision'] === Plan::DECISION_MIGRATE;
      $rows[] = [
        $page['label'] . ($page['default'] ? ' (' . $this->t('default') . ')' : ''),
        '/search/' . $page['path'],
        $page['plugin'],
        $migrate ? $this->t('Switched to view @view', ['@view' => $page['view']]) : $this->t('Left as it is'),
        $migrate ? implode(', ', array_map(static fn (string $path): string => '/' . $path, $page['paths'])) : $page['reason'],
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Search pages'),
      '#header' => [
        $this->t('Page'),
        $this->t('Path'),
        $this->t('Plugin'),
        $this->t('Decision'),
        $this->t('Answers on / reason'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There are no search pages.'),
    ];
  }

  /**
   * Builds the table of search blocks, across all themes.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function blocksTable(Plan $plan): array {
    $rows = [];
    foreach ($plan->blocks as $block) {
      $replace = $block['decision'] === Plan::DECISION_REPLACE;
      $rows[] = [
        $block['id'] . ($block['status'] ? '' : ' (' . $this->t('disabled') . ')'),
        $block['theme'],
        $block['region'],
        (string) $block['weight'],
        $replace ? $this->t('Replaced by @block', ['@block' => $block['replacement']]) : $this->t('Left as it is: @reason', ['@reason' => $block['reason']]),
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Search form blocks'),
      '#header' => [$this->t('Block'), $this->t('Theme'), $this->t('Region'), $this->t('Weight'), $this->t('Decision')],
      '#rows' => $rows,
      '#empty' => $this->t('No search form block is placed in any theme.'),
    ];
  }

  /**
   * Builds the table of content types and what gets indexed.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function bundlesTable(SiteAnalysis $analysis): array {
    $rows = [];
    foreach ($analysis->bundles as $bundle) {
      $rows[] = [
        $bundle['label'],
        (string) $bundle['published'],
        $bundle['display'] === 'search_index' ? $this->t('Search index') : $this->t('Default'),
        implode(', ', $bundle['fields']),
        $bundle['translatable'] ? $this->t('Yes') : $this->t('No'),
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Content types: what is indexed, rendered as core renders it'),
      '#header' => [
        $this->t('Content type'),
        $this->t('Published'),
        $this->t('Display'),
        $this->t('Indexed text'),
        $this->t('Translatable'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There are no content types.'),
    ];
  }

  /**
   * Builds the collapsed details of the index definition.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function indexDetails(Plan $plan): array {
    $fields = [];
    foreach ($plan->index['values']['field_settings'] as $id => $field) {
      $boost = isset($field['boost']) ? number_format((float) $field['boost'], 1) : '';
      $fields[] = [$id, $field['label'], $field['type'], $boost];
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Index @id: fields and processors', ['@id' => $plan->index['id']]),
      'fields' => [
        '#type' => 'table',
        '#caption' => $this->t('Fields'),
        '#header' => [$this->t('Machine name'), $this->t('Label'), $this->t('Type'), $this->t('Boost')],
        '#rows' => $fields,
      ],
      'processors' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Processors'),
        '#items' => array_keys($plan->index['values']['processor_settings']),
      ],
    ];
  }

  /**
   * Summarizes the site as a list of facts.
   *
   * One fact per item keeps each string a whole sentence for translators.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function summary(SiteAnalysis $analysis): array {
    return [
      '#theme' => 'item_list',
      '#title' => $this->t('This site'),
      '#items' => [
        $this->t('Core search pages: @count', ['@count' => count($analysis->pages)]),
        $this->t('Core search form blocks: @count', ['@count' => count($analysis->blocks)]),
        $this->t('Themes with a core search form block: @count', ['@count' => count(array_unique(array_column($analysis->blocks, 'theme')))]),
        $this->t('Published content items: @count', ['@count' => (int) array_sum(array_column($analysis->bundles, 'published'))]),
        $this->t('Languages: @count', ['@count' => count($analysis->languages)]),
      ],
    ];
  }

  /**
   * Submit handler: rebuilds the plan with the chosen options.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function updatePlan(array &$form, FormStateInterface $form_state): void {
    $form_state->set('options', $this->submittedOptions($form_state)->values());
    $this->showFreshPlan($form_state);
  }

  /**
   * Submit handler: applies the plan in a batch.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function applyPlan(array &$form, FormStateInterface $form_state): void {
    $options = $this->submittedOptions($form_state);
    $plan = $this->planner->plan($options);
    if ($plan->isBlocked() || !hash_equals($plan->fingerprint(), (string) $form_state->getValue('fingerprint'))) {
      $this->messenger()->addError($this->t('The plan changed since it was shown (the site or the options are different). Review the updated plan below and apply again.'));
      $form_state->set('options', $options->values());
      $this->showFreshPlan($form_state);
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Applying the search switch'))
      ->setInitMessage($this->t('Checking the plan'))
      ->setProgressMessage($this->t('Step @current of @total.'))
      ->setErrorMessage($this->t('Applying the plan stopped.'))
      ->setFinishCallback([SwitchApplier::class, 'batchFinished']);
    foreach ($this->applier->operations($plan, TRUE) as [$operation, $arguments, $run]) {
      $batch->addOperation([SwitchApplier::class, 'batchOperation'], [$operation, $arguments, $run]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('search_api_switch.overview');
  }

  /**
   * Submit handler: indexes what is left, in Search API's own batch.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function indexRemaining(array &$form, FormStateInterface $form_state): void {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $this->ledger->get('index'));
    if ($index instanceof IndexInterface && $index->status()) {
      $this->indexingBatchHelper->createBatch($index, max(1, (int) $index->getOption('cron_limit', 50)));
    }
    $form_state->setRedirect('search_api_switch.overview');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Every button has its own submit handler.
  }

  /**
   * Rebuilds the form so it shows, and will submit, the current plan.
   *
   * The submitted fingerprint would otherwise survive the rebuild as user
   * input and no longer match the plan on screen.
   */
  protected function showFreshPlan(FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    unset($input['fingerprint']);
    $form_state->setUserInput($input);
    $form_state->setRebuild();
  }

  /**
   * Reads the options from the submitted values.
   */
  protected function submittedOptions(FormStateInterface $form_state): PlanOptions {
    $values = (array) $form_state->getValue('options');
    // Checkboxes submit cleared boxes as 0; selecting nothing means no page.
    if (isset($values['pages']) && is_array($values['pages'])) {
      $values['pages'] = array_values(array_filter($values['pages']));
    }
    return PlanOptions::fromValues($values);
  }

}
