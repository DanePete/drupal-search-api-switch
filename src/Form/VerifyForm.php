<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Verify\QuerySampler;
use Drupal\search_api_switch\Verify\SwitchVerifier;

/**
 * Compares core Search and the new view on the same queries.
 */
class VerifyForm extends FormBase {

  use AutowireTrait;
  use SwitchRenderTrait;

  /**
   * Constructs the form.
   */
  public function __construct(
    protected SwitchVerifier $verifier,
    protected SwitchLedger $ledger,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_switch_verify';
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
    $stage = $this->ledger->stage();
    $search_installed = $this->moduleHandler->moduleExists('search');
    if (!in_array($stage, [SwitchLedger::STAGE_APPLIED, SwitchLedger::STAGE_CUTOVER], TRUE) || !$search_installed) {
      $form['message'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $search_installed
          ? $this->t('Apply a plan first: there is nothing to compare yet. <a href=":url">Review the plan</a>.', [':url' => Url::fromRoute('search_api_switch.overview')->toString()])
          : $this->t('Core Search is not installed, so there is nothing to compare against.'),
      ];
      return $form;
    }

    if ($this->ledger->comparablePage() === NULL) {
      $form['message'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("Only Google-backed search pages were switched. Their old results came from Google, which this module never calls, so there is nothing to compare: try the new pages by hand before cutting over."),
      ];
      return $form;
    }
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("Each query runs through core Search and the new view as the same user, so access rules apply equally. The comparison shows how many of core's top @top results Search API also returns. Relevance legitimately differs; look for queries where Search API finds nothing.", ['@top' => SwitchVerifier::TOP]),
    ];
    // A re-run starts from the queries and account last compared, so a list
    // being refined is not replaced by the suggestions.
    $report = $this->verifier->lastReport();
    $last = array_map(static fn (array $row): string => (string) $row['query'], $report['rows'] ?? []);
    $form['queries'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Queries'),
      '#description' => $last === []
        ? $this->t('One query per line, up to @max. The suggestions are the most common words in recently changed titles.', ['@max' => SwitchVerifier::MAX_QUERIES])
        : $this->t('One query per line, up to @max. These are the queries last compared.', ['@max' => SwitchVerifier::MAX_QUERIES]),
      '#default_value' => implode("\n", $last !== [] ? $last : $this->verifier->sampleQueries()),
      '#rows' => 8,
      '#required' => TRUE,
    ];
    $form['account'] = [
      '#type' => 'radios',
      '#title' => $this->t('Search as'),
      '#options' => [
        'anonymous' => $this->t('An anonymous visitor'),
        'current' => $this->t('Me (your own access rules)'),
      ],
      '#default_value' => ($report['account'] ?? 'anonymous') === 'user' ? 'current' : 'anonymous',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Compare'),
      '#button_type' => 'primary',
    ];

    if ($report !== NULL) {
      $form['report'] = $this->reportElement($report);
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (QuerySampler::parse((string) $form_state->getValue('queries'), SwitchVerifier::MAX_QUERIES) === []) {
      $form_state->setErrorByName('queries', $this->t('Enter at least one query.'));
    }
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
    $queries = QuerySampler::parse((string) $form_state->getValue('queries'), SwitchVerifier::MAX_QUERIES);
    $account = $form_state->getValue('account') === 'current' ? $this->currentUser() : NULL;
    try {
      $report = $this->verifier->verify($queries, $account);
      $this->messenger()->addStatus($this->t('Compared @count queries.', ['@count' => count($report['rows'])]));
    }
    catch (SwitchException $e) {
      $this->messenger()->addError($e->reason());
    }
  }

  /**
   * Renders a stored report.
   *
   * @param array<string, mixed> $report
   *   The report.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function reportElement(array $report): array {
    $summary = $report['summary'];
    $titles = $this->titles($report['rows']);
    $element = [
      '#type' => 'details',
      '#title' => $this->t('Last comparison: @date', ['@date' => $this->dateFormatter->format((int) $report['ran'], 'short')]),
      '#open' => TRUE,
    ];
    $element['summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("@queries queries as @who. On average Search API also matched @found of core's top results, and ranked @same in its own top @top. @regressions queries found results only in core, @gains only in Search API.", [
        '@queries' => $summary['queries'],
        '@who' => $report['account'] === 'anonymous' ? $this->t('an anonymous visitor') : $this->t('a signed-in user'),
        '@found' => $this->percent($summary['mean_recall'] ?? $summary['mean_coverage']),
        '@same' => $this->percent($summary['mean_coverage']),
        '@top' => SwitchVerifier::TOP,
        '@regressions' => $summary['regressions'],
        '@gains' => $summary['gains'],
      ]),
    ];
    $access = $report['access'] ?? ['core' => TRUE, 'search_api' => TRUE];
    if (!$access['core'] || !$access['search_api']) {
      $element['access'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['color-warning']],
        '#value' => $this->t('<strong>Warning:</strong> this account may not use @engines, so those results are empty because of access rules, not relevance.', [
          '@engines' => !$access['core'] && !$access['search_api'] ? $this->t('either search') : (!$access['core'] ? $this->t('core Search') : $this->t('the new search')),
        ]),
      ];
    }
    $rows = [];
    foreach ($report['rows'] as $row) {
      $note = '';
      if ($row['core_total'] > 0 && $row['search_api_total'] === 0) {
        $note = $this->t('Found only by core');
      }
      elseif ($row['core_total'] === 0 && $row['search_api_total'] > 0) {
        $note = $this->t('Found only by Search API');
      }
      elseif ($row['core_total'] === 0) {
        $note = $this->t('Neither found anything');
      }
      $rows[] = [
        ['data' => ['#plain_text' => $row['query']], 'class' => ['search-api-switch-query']],
        (string) $row['core_total'],
        (string) $row['search_api_total'],
        $row['coverage'] === NULL ? '-' : $this->t('@found of @top (@percent)', [
          '@found' => $row['found'] ?? $row['common'],
          '@top' => count($row['core']),
          '@percent' => $this->percent($row['recall'] ?? $row['coverage']),
        ]),
        $row['coverage'] === NULL ? '-' : $this->t('@common of @top (@percent)', [
          '@common' => $row['common'],
          '@top' => count($row['core']),
          '@percent' => $this->percent($row['coverage']),
        ]),
        $note,
      ];
    }
    $element['table'] = [
      '#type' => 'table',
      '#caption' => $this->t('Results per query'),
      '#header' => [
        $this->t('Query'),
        $this->t('Core results'),
        $this->t('Search API results'),
        $this->t("Core's top results Search API also matches"),
        $this->t("Core's top results in Search API's top @top", ['@top' => SwitchVerifier::TOP]),
        $this->t('Note'),
      ],
      '#rows' => $rows,
      '#attached' => ['library' => ['search_api_switch/verify']],
    ];
    foreach ($report['rows'] as $i => $row) {
      // Compare like with like: core's first page with Search API's.
      $search_api_top = array_slice($row['search_api'], 0, SwitchVerifier::TOP);
      $only_core = array_diff($row['core'], $row['search_api']);
      $only_new = array_diff($search_api_top, $row['core']);
      if ($only_core === [] && $only_new === []) {
        continue;
      }
      $element['differences'][$i] = [
        '#type' => 'details',
        '#title' => $this->t('Differences for "@query"', ['@query' => $row['query']]),
        'core' => [
          '#theme' => 'item_list',
          '#title' => $this->t("In core's top @top, not found by Search API", ['@top' => SwitchVerifier::TOP]),
          '#items' => array_values(array_map(static fn (string $id): string => $titles[$id] ?? $id, $only_core)),
          '#empty' => $this->t('None'),
        ],
        'search_api' => [
          '#theme' => 'item_list',
          '#title' => $this->t("In Search API's top @top, not in core's", ['@top' => SwitchVerifier::TOP]),
          '#items' => array_values(array_map(static fn (string $id): string => $titles[$id] ?? $id, $only_new)),
          '#empty' => $this->t('None'),
        ],
      ];
    }
    return $element;
  }

  /**
   * Formats a share as a whole percentage, or a dash when undefined.
   */
  protected function percent(?float $share): string {
    return $share === NULL ? '-' : (int) round($share * 100) . '%';
  }

  /**
   * Loads the titles of every result in a report, in their language.
   *
   * @param list<array<string, mixed>> $rows
   *   Report rows.
   *
   * @return array<string, string>
   *   Titles keyed by "nid:langcode"; item lists escape them.
   */
  protected function titles(array $rows): array {
    $ids = [];
    foreach ($rows as $row) {
      foreach (array_merge($row['core'], $row['search_api']) as $id) {
        [$nid] = explode(':', (string) $id, 2);
        $ids[(int) $nid] = (int) $nid;
      }
    }
    $titles = [];
    $storage = $this->entityTypeManager->getStorage('node');
    // At most MAX_QUERIES * 2 * TOP nodes, loaded a chunk at a time.
    foreach (array_chunk($ids, 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $nid => $node) {
        if (!$node instanceof NodeInterface) {
          continue;
        }
        $original = $node->getUntranslated()->language()->getId();
        foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
          $suffix = $langcode !== $original ? ' (' . $langcode . ')' : '';
          $titles[$nid . ':' . $langcode] = (string) $node->getTranslation($langcode)->label() . $suffix;
        }
      }
      $storage->resetCache($chunk);
    }
    return $titles;
  }

}
