<?php

declare(strict_types=1);

namespace Drupal\search_api_switch\Drush\Commands;

use Drupal\Core\Session\AccountInterface;
use Drupal\search_api_switch\Exception\SwitchException;
use Drupal\search_api_switch\Plan\Notice;
use Drupal\search_api_switch\Plan\Plan;
use Drupal\search_api_switch\Plan\PlanOptions;
use Drupal\search_api_switch\Plan\PlanStep;
use Drupal\search_api_switch\Plan\Severity;
use Drupal\search_api_switch\Switch\SwitchApplier;
use Drupal\search_api_switch\Switch\SwitchCutover;
use Drupal\search_api_switch\Switch\SwitchIndexer;
use Drupal\search_api_switch\Switch\SwitchLedger;
use Drupal\search_api_switch\Switch\SwitchPlanner;
use Drupal\search_api_switch\Switch\SwitchRollback;
use Drupal\search_api_switch\Verify\QuerySampler;
use Drupal\search_api_switch\Verify\SwitchVerifier;
use Drupal\user\Entity\User;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Exceptions\UserAbortException;
use Symfony\Component\Yaml\Yaml;

/**
 * Drush commands for every step of the switch, for operators and deploys.
 *
 * Option descriptions avoid the word "Default:" followed by text: Drush
 * reads that as the option's default value.
 *
 * Each command that changes the site prints what it will do and asks first;
 * --yes answers for scripts. A refused or failed step exits non-zero.
 */
final class SearchApiSwitchCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * The shortest fingerprint prefix --fingerprint accepts.
   */
  public const FINGERPRINT_PREFIX = 12;

  /**
   * Constructs the commands.
   */
  public function __construct(
    protected SwitchPlanner $planner,
    protected SwitchApplier $applier,
    protected SwitchLedger $ledger,
    protected SwitchIndexer $indexer,
    protected SwitchVerifier $verifier,
    protected SwitchCutover $cutover,
    protected SwitchRollback $rollback,
  ) {
    parent::__construct();
  }

  /**
   * Prints the plan for switching core Search to Search API.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:plan', aliases: ['sas-plan'])]
  #[CLI\Option(name: 'server', description: 'An existing Search API server ID; leave out to create a database server.')]
  #[CLI\Option(name: 'pages', description: 'Comma-separated content search page IDs; leave out for every enabled one.')]
  #[CLI\Option(name: 'language', description: 'Results in "all" languages (as core) or the "current" one.')]
  #[CLI\Option(name: 'no-search-root', description: 'Do not answer on /search.')]
  #[CLI\Option(name: 'format', description: 'human (default), json or yaml.')]
  #[CLI\Usage(name: 'drush search-api-switch:plan', description: 'Review the plan with the defaults.')]
  #[CLI\Usage(name: 'drush sas-plan --server=solr --format=json', description: 'Plan onto an existing server, as JSON for review in CI.')]
  public function plan(
    array $options = [
      'server' => '',
      'pages' => '',
      'language' => 'all',
      'no-search-root' => FALSE,
      'format' => 'human',
    ],
  ): int {
    $plan = $this->planner->plan($this->planOptions($options));
    $this->printPlan($plan, (string) $options['format']);
    return $plan->isBlocked() ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Applies the plan: creates the server, index, views and blocks, disabled.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:apply', aliases: ['sas-apply'])]
  #[CLI\Option(name: 'server', description: 'An existing Search API server ID; leave out to create a database server.')]
  #[CLI\Option(name: 'pages', description: 'Comma-separated content search page IDs; leave out for every enabled one.')]
  #[CLI\Option(name: 'language', description: 'Results in "all" languages (as core) or the "current" one.')]
  #[CLI\Option(name: 'no-search-root', description: 'Do not answer on /search.')]
  #[CLI\Option(name: 'fingerprint', description: 'Refuse unless the plan has this fingerprint (or its first 12 characters or more), as printed by the plan command.')]
  #[CLI\Option(name: 'no-index', description: 'Do not index content afterwards.')]
  #[CLI\Usage(name: 'drush sas-plan && drush sas-apply', description: 'Review, then apply after confirming.')]
  #[CLI\Usage(name: 'drush sas-apply --fingerprint=3fa2c91b07de -y', description: 'Apply in a script, only if the site still matches the reviewed plan.')]
  public function apply(
    array $options = [
      'server' => '',
      'pages' => '',
      'language' => 'all',
      'no-search-root' => FALSE,
      'fingerprint' => '',
      'no-index' => FALSE,
    ],
  ): int {
    $plan_options = $this->planOptions($options);
    $plan = $this->planner->plan($plan_options);
    $this->printPlan($plan, 'human');
    if ($plan->isBlocked()) {
      throw new \RuntimeException(dt('The plan has errors; nothing was changed. !errors', ['!errors' => $this->errors($plan->notices())]));
    }
    $fingerprint = (string) $options['fingerprint'];
    if ($fingerprint !== '' && strlen($fingerprint) < self::FINGERPRINT_PREFIX) {
      throw new \RuntimeException(dt('Give at least the first !length characters of the fingerprint, as the plan command prints them. Nothing was changed.', ['!length' => self::FINGERPRINT_PREFIX]));
    }
    if ($fingerprint !== '' && !str_starts_with($plan->fingerprint(), $fingerprint)) {
      throw new \RuntimeException(dt('The plan fingerprint is !actual, not !expected: the site changed since the plan was reviewed. Nothing was changed.', [
        '!actual' => substr($plan->fingerprint(), 0, 12),
        '!expected' => $fingerprint,
      ]));
    }
    if (!$this->io()->confirm(dt('Apply this plan? Visitors keep using core Search until you cut over.'))) {
      throw new UserAbortException();
    }
    $this->run(fn () => $this->applier->applyAll($plan_options, $plan->fingerprint()));
    // Applying may have installed the database backend, which rebuilds the
    // container: services injected into this command now hold stale
    // configuration, so the rest of the command uses fresh ones.
    $ledger = self::fresh('search_api_switch.ledger');
    assert($ledger instanceof SwitchLedger);
    $this->io()->success(dt('Applied. Created: !names', ['!names' => implode(', ', array_keys($ledger->created()))]));
    if (empty($options['no-index'])) {
      $indexer = self::fresh('search_api_switch.indexer');
      assert($indexer instanceof SwitchIndexer);
      $this->indexWith($indexer, 50);
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Indexes the switch index's remaining items in batches.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:index', aliases: ['sas-index'])]
  #[CLI\Option(name: 'batch-size', description: 'Items per batch.')]
  #[CLI\Usage(name: 'drush sas-index --batch-size=100', description: 'Index everything still waiting, 100 items at a time.')]
  public function index(array $options = ['batch-size' => 50]): int {
    $this->indexWith($this->indexer, (int) $options['batch-size']);
    return self::EXIT_SUCCESS;
  }

  /**
   * Compares core Search and Search API on sample queries.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:verify', aliases: ['sas-verify'])]
  #[CLI\Option(name: 'queries', description: 'Comma-separated queries; leave out to use common words from recent titles.')]
  #[CLI\Option(name: 'sample', description: 'How many queries to sample when none are given.')]
  #[CLI\Option(name: 'uid', description: 'Search as this user ID; 0, the default, is an anonymous visitor.')]
  #[CLI\Option(name: 'min-found', description: "Exit non-zero when Search API finds less than this percentage of core's top results on average.")]
  #[CLI\Option(name: 'format', description: 'human (default), json or yaml.')]
  #[CLI\Usage(name: 'drush sas-verify --queries="acme,northwind tea"', description: 'Compare two queries as an anonymous visitor.')]
  #[CLI\Usage(name: 'drush sas-verify --min-found=80', description: "Fail a deploy step when Search API finds less than 80% of core's top results.")]
  public function verify(
    array $options = [
      'queries' => '',
      'sample' => 10,
      'uid' => 0,
      'min-found' => 0,
      'format' => 'human',
    ],
  ): int {
    $queries = QuerySampler::parse((string) $options['queries'], SwitchVerifier::MAX_QUERIES);
    if ($queries === []) {
      $queries = $this->verifier->sampleQueries(max(1, min(SwitchVerifier::MAX_QUERIES, (int) $options['sample'])));
    }
    $account = NULL;
    if ((int) $options['uid'] > 0) {
      $account = User::load((int) $options['uid']);
      if (!$account instanceof AccountInterface) {
        throw new \RuntimeException(dt('There is no user !uid.', ['!uid' => $options['uid']]));
      }
    }
    try {
      $report = $this->verifier->verify($queries, $account);
    }
    catch (SwitchException $e) {
      throw new \RuntimeException($this->plain($e->reason()), 0, $e);
    }
    if ($options['format'] !== 'human') {
      $this->output()->writeln($this->encode($report, (string) $options['format']));
    }
    else {
      $rows = [];
      foreach ($report['rows'] as $row) {
        $rows[] = [
          $row['query'],
          $row['core_total'],
          $row['search_api_total'],
          $row['coverage'] === NULL ? '-' : $row['found'] . '/' . count($row['core']),
          $row['coverage'] === NULL ? '-' : $row['common'] . '/' . count($row['core']),
        ];
      }
      $this->io()->table([
        dt('Query'),
        dt('Core'),
        dt('Search API'),
        dt("Core's top matched"),
        dt("Also in Search API's top !top", ['!top' => SwitchVerifier::TOP]),
      ], $rows);
      if (!$report['access']['core'] || !$report['access']['search_api']) {
        $this->io()->warning(dt('This account may not use !engines, so those results are empty because of access rules, not relevance.', [
          '!engines' => !$report['access']['core'] && !$report['access']['search_api'] ? dt('either search') : (!$report['access']['core'] ? dt('core Search') : dt('the new search')),
        ]));
      }
      $summary = $report['summary'];
      $this->io()->text(dt("Search API also matched !found of core's top results and ranked !same in its own top !top. Found only by core: !regressions. Found only by Search API: !gains.", [
        '!found' => $summary['mean_recall'] === NULL ? '-' : round($summary['mean_recall'] * 100) . '%',
        '!same' => $summary['mean_coverage'] === NULL ? '-' : round($summary['mean_coverage'] * 100) . '%',
        '!top' => SwitchVerifier::TOP,
        '!regressions' => $summary['regressions'],
        '!gains' => $summary['gains'],
      ]));
    }
    $minimum = (int) $options['min-found'];
    $found = $report['summary']['mean_recall'];
    if ($minimum > 0 && ($found === NULL || $found * 100 < $minimum)) {
      $this->io()->error(dt("Search API found less than !min% of core's top results.", ['!min' => $minimum]));
      return self::EXIT_FAILURE;
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Cuts over to Search API, and optionally uninstalls Search afterwards.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:cutover', aliases: ['sas-cutover'])]
  #[CLI\Option(name: 'uninstall-search', description: 'Then uninstall the Search module. Permanent: the switch can no longer be rolled back.')]
  #[CLI\Usage(name: 'drush sas-cutover', description: 'Cut over after reviewing the checks.')]
  #[CLI\Usage(name: 'drush sas-cutover --uninstall-search', description: 'Cut over (if not yet) and uninstall core Search.')]
  public function cutover(array $options = ['uninstall-search' => FALSE]): int {
    $uninstall = !empty($options['uninstall-search']);
    $checks = $this->cutover->checks($uninstall);
    $this->printNotices($checks, dt('Checks'));
    if ($errors = $this->errors($checks)) {
      throw new \RuntimeException(dt('Cutover refused; nothing was changed. !errors', ['!errors' => $errors]));
    }
    $question = $uninstall ? dt('Cut over and permanently uninstall the Search module?') : dt('Cut over? Visitors will search with Search API.');
    if (!$this->io()->confirm($question)) {
      throw new UserAbortException();
    }
    $this->run(fn () => $this->cutover->execute($uninstall));
    $this->io()->success($uninstall ? dt('Cut over, and Search is uninstalled.') : dt('Cut over. Roll back with drush search-api-switch:rollback.'));
    return self::EXIT_SUCCESS;
  }

  /**
   * Rolls the switch back: deletes what it created, restores what it disabled.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:rollback', aliases: ['sas-rollback'])]
  #[CLI\Option(name: 'force', description: 'Also delete views and indexes edited since the switch created them.')]
  #[CLI\Usage(name: 'drush sas-rollback', description: 'Roll back after reviewing what will happen.')]
  public function rollback(array $options = ['force' => FALSE]): int {
    $force = !empty($options['force']);
    $checks = $this->rollback->checks($force);
    $this->printNotices($checks, dt('What rolling back will do'));
    if ($errors = $this->errors($checks)) {
      throw new \RuntimeException(dt('Rollback refused; nothing was changed. !errors', ['!errors' => $errors]));
    }
    if (!$this->io()->confirm(dt('Roll back the switch?'))) {
      throw new UserAbortException();
    }
    $after = [];
    $this->run(function () use ($force, &$after): void {
      $after = $this->rollback->execute($force);
    });
    $this->io()->success(dt('Rolled back. Core Search serves visitors again.'));
    foreach ($after as $notice) {
      $this->io()->warning($this->plain($notice->message));
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Shows the stage of the switch and what it created.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-switch:status', aliases: ['sas-status'])]
  #[CLI\Option(name: 'format', description: 'human (default), json or yaml.')]
  public function status(array $options = ['format' => 'human']): int {
    $created = [];
    foreach ($this->ledger->created() as $name => $record) {
      $created[] = ['name' => $name, 'kind' => $record['kind'], 'state' => $this->ledger->ownership($name)];
    }
    $status = [
      'stage' => $this->ledger->stage(),
      'fingerprint' => (string) $this->ledger->get('fingerprint'),
      'created' => $created,
      'modified' => array_values($this->ledger->modified()),
      'installed_modules' => $this->ledger->installedModules(),
    ];
    try {
      $tracker = $this->indexer->index()->getTrackerInstance();
      $status['index'] = ['total' => $tracker->getTotalItemsCount(), 'remaining' => $tracker->getRemainingItemsCount()];
    }
    catch (SwitchException) {
      $status['index'] = NULL;
    }
    if ($options['format'] !== 'human') {
      $this->output()->writeln($this->encode($status, (string) $options['format']));
      return self::EXIT_SUCCESS;
    }
    $this->io()->text(dt('Stage: !stage', ['!stage' => $status['stage'] === '' ? dt('not started') : $status['stage']]));
    if ($created !== []) {
      $this->io()->table([dt('Configuration'), dt('Kind'), dt('State')], array_map('array_values', $created));
    }
    if ($status['index'] !== NULL) {
      $this->io()->text(dt('Index: !done of !total items indexed.', [
        '!done' => $status['index']['total'] - $status['index']['remaining'],
        '!total' => $status['index']['total'],
      ]));
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Indexes what is left, printing progress.
   */
  protected function indexWith(SwitchIndexer $indexer, int $batch_size): void {
    $count = 0;
    $this->run(function () use ($indexer, $batch_size, &$count): void {
      $count = $indexer->indexAll($batch_size, function (int $done, int $total): void {
        $this->io()->text(dt('Indexed !done of !total items.', ['!done' => $done, '!total' => $total]));
      });
    });
    $this->io()->success(dt('Indexed !count items.', ['!count' => $count]));
  }

  /**
   * Returns a service from the current container.
   */
  protected static function fresh(string $id): object {
    return \Drupal::service($id);
  }

  /**
   * Turns command options into plan options.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  protected function planOptions(array $options): PlanOptions {
    try {
      return PlanOptions::fromValues([
        'server' => (string) ($options['server'] ?? ''),
        'pages' => ($options['pages'] ?? '') === '' ? NULL : (string) $options['pages'],
        'language' => (string) ($options['language'] ?? 'all'),
        'search_root' => empty($options['no-search-root']),
      ]);
    }
    catch (\InvalidArgumentException $e) {
      throw new \RuntimeException($e->getMessage(), 0, $e);
    }
  }

  /**
   * Prints a plan.
   */
  protected function printPlan(Plan $plan, string $format): void {
    if ($format !== 'human') {
      $this->output()->writeln($this->encode($plan->values(), $format));
      return;
    }
    $io = $this->io();
    $io->title(dt('Plan !fingerprint', ['!fingerprint' => substr($plan->fingerprint(), 0, 12)]));
    $this->printNotices($plan->notices(), dt('Findings'));
    $io->section(dt('Search pages'));
    $io->table([dt('Page'), dt('Path'), dt('Plugin'), dt('Decision')], array_map(static fn (array $page): array => [
      $page['id'],
      '/search/' . $page['path'],
      $page['plugin'],
      $page['decision'] === Plan::DECISION_MIGRATE ? dt('switch to view !view', ['!view' => $page['view']]) : dt('keep: !reason', ['!reason' => $page['reason']]),
    ], array_values($plan->pages)));
    if ($plan->blocks !== []) {
      $io->section(dt('Search form blocks'));
      $io->table([dt('Block'), dt('Theme'), dt('Region'), dt('Weight'), dt('Decision')], array_map(static fn (array $block): array => [
        $block['id'],
        $block['theme'],
        $block['region'],
        $block['weight'],
        $block['decision'] === Plan::DECISION_REPLACE ? dt('replace with !block', ['!block' => $block['replacement']]) : dt('keep'),
      ], array_values($plan->blocks)));
    }
    $io->section(dt('Applying will'));
    $io->listing(array_map(fn (PlanStep $step): string => $this->plain($step->summary), $plan->steps));
    $io->section(dt('Cutting over will later'));
    $io->listing(array_map(fn (PlanStep $step): string => $this->plain($step->summary), $plan->cutoverSteps));
    $io->text(dt('Fingerprint: !fingerprint', ['!fingerprint' => $plan->fingerprint()]));
  }

  /**
   * Prints findings, errors first.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   * @param string $title
   *   The section title.
   */
  protected function printNotices(array $notices, string $title): void {
    $this->io()->section($title);
    $rows = [];
    foreach ([Severity::Error, Severity::Warning, Severity::Info] as $severity) {
      foreach ($notices as $notice) {
        if ($notice->severity === $severity) {
          $rows[] = [(string) $severity->label(), $this->plain($notice->message)];
        }
      }
    }
    $this->io()->table([dt('Severity'), dt('Finding')], $rows);
  }

  /**
   * Returns the error findings as one plain line, or '' when there are none.
   *
   * @param list<\Drupal\search_api_switch\Plan\Notice> $notices
   *   The findings.
   */
  protected function errors(array $notices): string {
    $errors = array_filter($notices, static fn (Notice $notice): bool => $notice->severity === Severity::Error);
    return implode(' ', array_map(fn (Notice $notice): string => $this->plain($notice->message), $errors));
  }

  /**
   * Runs a step and turns a refusal into a clean command error.
   */
  protected function run(callable $step): void {
    try {
      $step();
    }
    catch (SwitchException $e) {
      throw new \RuntimeException($this->plain($e->reason()), 0, $e);
    }
  }

  /**
   * Strips the markup that translated placeholders carry.
   */
  protected function plain(\Stringable|string $text): string {
    return html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  }

  /**
   * Encodes structured output.
   *
   * @param array<string, mixed> $data
   *   The data.
   * @param string $format
   *   The format: json or yaml.
   */
  protected function encode(array $data, string $format): string {
    return match ($format) {
      'json' => (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'yaml' => Yaml::dump($data, 6, 2),
      default => throw new \RuntimeException(dt('Unknown format !format; use human, json or yaml.', ['!format' => $format])),
    };
  }

}
