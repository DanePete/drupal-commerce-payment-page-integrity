<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Authentication\ProbeAuthenticationProvider;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Utility\Error;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The scheduled change- and tamper-detection check (PCI DSS 11.6.1).
 *
 * Requests each payment page over HTTP the way a customer's browser does,
 * signed in as the probe account with a cart, through whatever proxy or CDN
 * the storefront base URL leads to. It then compares the security-impacting
 * headers received with the page's accepted baseline, confirms the payment
 * page policy is present, extracts every script, downloads each one and
 * hashes what was received, and records all of it in the inventory, which
 * alerts on new, changed and unauthorized scripts. Scripts that disappeared
 * since the previous check are recorded too, since a removed defensive
 * script is an indicator of compromise.
 *
 * It runs from cron at the configured interval (at least weekly, or what the
 * merchant's targeted risk analysis allows), from Drush, or from the admin UI
 * as a batch. A check that cannot run raises a critical alert: monitoring
 * that silently stops is a compliance failure.
 */
class IntegrityCheck {

  /**
   * State key holding the last run's summary.
   */
  public const string STATE_LAST = 'commerce_payment_page_integrity.last_check';

  /**
   * State key holding the time of the last run that checked a page.
   */
  public const string STATE_LAST_SUCCESS = 'commerce_payment_page_integrity.last_successful_check';

  /**
   * State key holding when the module was installed.
   */
  public const string STATE_INSTALLED = 'commerce_payment_page_integrity.installed';

  /**
   * Scripts downloaded per run, at most.
   */
  public const int FETCH_BUDGET = 200;

  /**
   * Seconds before a failed run is retried by cron.
   */
  private const int RETRY_AFTER = 3600;

  /**
   * Constructs an IntegrityCheck.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount $probeAccount
   *   The probe account.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\ProbeToken $probeToken
   *   The probe token service.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\RemoteFetcher $fetcher
   *   The HTTP fetcher.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor $extractor
   *   The script extractor.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher $hasher
   *   The local file hasher.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\PageRepository $pages
   *   The page repository.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy $policy
   *   The payment page policy.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator, to recognize local files served from a CDN.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected SensitivePageResolver $pageResolver,
    protected ProbeAccount $probeAccount,
    protected ProbeToken $probeToken,
    protected RemoteFetcher $fetcher,
    protected ScriptExtractor $extractor,
    protected ScriptInventory $inventory,
    protected LocalScriptHasher $hasher,
    protected PageRepository $pages,
    protected AlertManager $alertManager,
    protected EventLog $eventLog,
    protected PaymentPagePolicy $policy,
    protected StateInterface $state,
    protected TimeInterface $time,
    #[Autowire(service: 'lock')]
    protected LockBackendInterface $lock,
    protected RequestStack $requestStack,
    #[Autowire(service: 'logger.channel.commerce_payment_page_integrity')]
    protected LoggerInterface $logger,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Raises a critical alert when no check has succeeded for too long.
   *
   * Measured from the last successful run, or from installation when there
   * was none, with a day of grace for a cron schedule that drifts. Cron
   * itself is what runs this, so a stopped cron is reported by the first run
   * after it; an external scheduler or uptime monitor is what notices it
   * while it is stopped (see the README).
   *
   * @return bool
   *   Whether the check is overdue.
   */
  public function alertIfOverdue(): bool {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    if (!$settings->get('monitor.enabled')) {
      return FALSE;
    }
    $interval = max(3600, (int) $settings->get('monitor.interval'));
    $since = (int) $this->state->get(self::STATE_LAST_SUCCESS, 0) ?: (int) $this->state->get(self::STATE_INSTALLED, 0);
    if ($since === 0 || $this->time->getCurrentTime() - $since <= $interval + 86400) {
      return FALSE;
    }
    $this->alertManager->raise('check_overdue', 'scheduled_check', AlertSeverity::Critical,
      new TranslatableMarkup('No payment page check has succeeded since @date, although it should run at least every @interval. Cron may have stopped, or every run since has failed; PCI DSS 11.6.1 is not being met until it runs again.', [
        '@date' => gmdate('Y-m-d H:i', $since) . ' UTC',
        '@interval' => (string) new TranslatableMarkup('@count hours', ['@count' => intdiv($interval, 3600)]),
      ]),
      ['since' => $since, 'interval' => $interval]);
    return TRUE;
  }

  /**
   * Whether cron should run the check now.
   */
  public function isDue(): bool {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    if (!$settings->get('monitor.enabled')) {
      return FALSE;
    }
    $last = $this->state->get(self::STATE_LAST);
    if (!is_array($last) || empty($last['started'])) {
      return TRUE;
    }
    $interval = max(3600, (int) $settings->get('monitor.interval'));
    $wait = ($last['status'] ?? '') === 'failed' ? min($interval, self::RETRY_AFTER) : $interval;
    return $this->time->getCurrentTime() - (int) $last['started'] >= $wait;
  }

  /**
   * Runs the whole check.
   *
   * @param string $trigger
   *   One of "cron", "drush" or "manual".
   *
   * @return array<string, mixed>
   *   The run summary (see finish()).
   */
  public function run(string $trigger): array {
    if (!$this->lock->acquire('commerce_payment_page_integrity_check', 900)) {
      return [
        'status' => 'skipped',
        'message' => (string) new TranslatableMarkup('Another check is running.'),
        'findings' => 0,
        'pages' => 0,
        'checked' => 0,
        'failed' => 0,
      ];
    }
    try {
      $run = $this->start($trigger);
      foreach ($run['pending'] as $page_id) {
        $this->checkPage($run, $page_id);
      }
      return $this->finish($run);
    }
    finally {
      $this->lock->release('commerce_payment_page_integrity_check');
    }
  }

  /**
   * Prepares a run: the probe account, its cart and the page list.
   *
   * @param string $trigger
   *   What started the run.
   *
   * @return array<string, mixed>
   *   The run state, serializable so a batch can carry it between requests.
   */
  public function start(string $trigger): array {
    $now = $this->time->getCurrentTime();
    $trust_request = $this->trustsRequestAddress($trigger);
    $run = [
      'trigger' => $trigger,
      'started' => $now,
      'base_url' => $this->baseUrl($trust_request),
      'trust_request' => $trust_request,
      'uid' => NULL,
      'parameters' => [],
      'prepared' => [],
      'pending' => [],
      'skipped' => [],
      'results' => [],
      'fetches' => 0,
      'error' => NULL,
    ];
    if ($run['base_url'] === NULL) {
      $run['error'] = $trust_request
        ? new TranslatableMarkup('The storefront base URL is not configured, and the check is not running in a web request it could take it from. Set it in the settings, or give Drush the address with --uri.')
        : new TranslatableMarkup("The storefront base URL is not configured, and cron ran in a visitor's request, whose address is the visitor's to choose while the site has no trusted host patterns. Set the storefront base URL in the settings.");
      return $run;
    }
    $pages = $this->pageResolver->all();
    foreach ($pages as $page) {
      if ($page->probeable) {
        $run['pending'][] = $page->id;
      }
      else {
        $run['skipped'][$page->id] = $page->probeNote;
        // A page that was checked before and is skipped now has no later
        // success to clear its failure.
        $this->alertManager->resolveOpen('page_check_failed', $page->id, new TranslatableMarkup('The check no longer requests this page: @reason', [
          '@reason' => $page->probeNote,
        ]));
      }
    }
    if (!$run['pending']) {
      $run['error'] = new TranslatableMarkup('There is no payment page the check can request. Review the payment page settings.');
      return $run;
    }
    try {
      $account = $this->probeAccount->ensure();
      $run['uid'] = (int) $account->id();
      $pages_to_probe = array_map(fn (string $id): SensitivePage => $pages[$id], $run['pending']);
      foreach ($this->pageResolver->providers() as $provider) {
        // Providers hand back the route parameters their pages need, for
        // example the ID of a cart they created for the probe account.
        $parameters = $provider->prepareProbe($account, $pages_to_probe);
        $run['prepared'][$provider->id()] = $parameters;
        $run['parameters'] += $parameters;
      }
    }
    catch (\Throwable $e) {
      Error::logException($this->logger, $e);
      $run['error'] = new TranslatableMarkup('The check could not be prepared: @reason', [
        '@reason' => $e->getMessage(),
      ]);
    }
    return $run;
  }

  /**
   * Checks one page.
   *
   * @param array<string, mixed> $run
   *   The run state, updated in place.
   * @param string $page_id
   *   The page ID.
   */
  public function checkPage(array &$run, string $page_id): void {
    if ($run['error'] !== NULL) {
      return;
    }
    $page = $this->pageResolver->get($page_id);
    if ($page === NULL || !$page->probeable) {
      return;
    }
    $provider = $this->pageResolver->provider($page->provider);
    $prepared = $provider !== NULL ? (array) ($run['prepared'][$provider->id()] ?? []) : [];
    try {
      $plan = $provider !== NULL ? $provider->probePlan($page, $prepared) : [];
      $result = $this->probe($run, $page, $plan ?: [self::plainVariant()], $prepared);
    }
    catch (\Throwable $e) {
      Error::logException($this->logger, $e);
      $result = [
        'status' => 'failed',
        'http' => 0,
        'message' => new TranslatableMarkup('The check failed: @reason', ['@reason' => $e->getMessage()]),
        'findings' => 0,
        'incomplete' => [],
      ];
      $this->pages->saveCheck($page->id, $page->label, 'failed', 0, $result['message'], [], []);
    }
    if ($result['status'] === 'failed') {
      $this->alertManager->raise('page_check_failed', $page->id, AlertSeverity::Warning,
        new TranslatableMarkup('The scheduled check could not check @page: @reason', [
          '@page' => $page->label,
          '@reason' => StoredMessage::english($result['message']),
        ]), ['http' => $result['http']], $page->id);
    }
    else {
      $this->alertManager->resolveOpen('page_check_failed', $page->id, new TranslatableMarkup('A later check of this page succeeded.'));
    }
    if ($result['incomplete']) {
      // Never reported as OK: the merchant must know which part of the page
      // the check did not see.
      $this->alertManager->raise('page_check_incomplete', $page->id, AlertSeverity::Warning,
        new TranslatableMarkup('The scheduled check saw @page only in part: @reasons', [
          '@page' => $page->label,
          '@reasons' => StoredMessage::english($result['incomplete']),
        ]), [], $page->id);
    }
    elseif ($result['status'] !== 'failed') {
      $this->alertManager->resolveOpen('page_check_incomplete', $page->id, new TranslatableMarkup('A later check saw the whole page.'));
    }
    $run['results'][$page->id] = $result;
  }

  /**
   * Cleans up and records a run.
   *
   * @param array<string, mixed> $run
   *   The run state.
   *
   * @return array{status: string, message: string, message_template: string|null, pages: int, checked: int, failed: int, partial: int, findings: int, started: int, finished: int, trigger: string}
   *   The summary.
   */
  public function finish(array $run): array {
    $account = !empty($run['uid']) ? $this->probeAccount->load() : NULL;
    if ($account !== NULL) {
      foreach ($this->pageResolver->providers() as $provider) {
        try {
          $provider->finishProbe($account, (array) ($run['prepared'][$provider->id()] ?? []));
        }
        catch (\Throwable $e) {
          Error::logException($this->logger, $e);
        }
      }
    }
    $results = (array) $run['results'];
    $failed = count(array_filter($results, static fn (array $result): bool => $result['status'] === 'failed'));
    $checked = count($results) - $failed;
    $findings = array_sum(array_column($results, 'findings'));
    $partial = count(array_filter($results, static fn (array $result): bool => !empty($result['incomplete'])));
    $status = match (TRUE) {
      $run['error'] !== NULL || $checked === 0 => 'failed',
      $findings > 0 || $failed > 0 => 'findings',
      $partial > 0 => 'incomplete',
      default => 'ok',
    };
    $message = $run['error'] ?? new TranslatableMarkup('Payment pages checked: @checked. Could not be checked: @failed. Checked only in part: @partial. Findings: @findings.', [
      '@checked' => $checked,
      '@failed' => $failed,
      '@partial' => $partial,
      '@findings' => (int) $findings,
    ]);
    $summary = [
      'status' => $status,
      'message' => StoredMessage::english($message),
      'message_template' => StoredMessage::encode($message),
      'pages' => count((array) $run['pending']),
      'checked' => $checked,
      'failed' => $failed,
      'partial' => $partial,
      'findings' => (int) $findings,
      'started' => (int) $run['started'],
      'finished' => $this->time->getCurrentTime(),
      'trigger' => (string) $run['trigger'],
    ];
    $this->state->set(self::STATE_LAST, $summary);
    $this->eventLog->log('check_run', $message, ['data' => $summary + ['skipped' => $run['skipped']]]);
    if ($status === 'failed') {
      $this->alertManager->raise('check_failed', 'scheduled_check', AlertSeverity::Critical,
        new TranslatableMarkup('The payment page change and tamper check could not run: @reason', [
          '@reason' => StoredMessage::english($message),
        ]), [], NULL);
    }
    else {
      $this->state->set(self::STATE_LAST_SUCCESS, $summary['finished']);
      $this->alertManager->resolveOpen('check_failed', 'scheduled_check', new TranslatableMarkup('A later check ran.'));
      $this->alertManager->resolveOpen('check_overdue', 'scheduled_check', new TranslatableMarkup('A later check ran.'));
    }
    return $summary;
  }

  /**
   * Returns the storefront base URL the check requests, with trailing slash.
   *
   * @param bool $trust_request
   *   Whether the address of the current request may stand in for a base URL
   *   that is not configured (see trustsRequestAddress()).
   */
  public function baseUrl(bool $trust_request = TRUE): ?string {
    $configured = trim((string) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('monitor.base_url'));
    if ($configured !== '') {
      return rtrim($configured, '/') . '/';
    }
    if (!$trust_request) {
      return NULL;
    }
    $request = $this->requestStack->getMainRequest();
    // From the command line the request is Drush's: built from --uri, or for
    // the made-up host "default" when none was given.
    if ($request !== NULL && (PHP_SAPI !== 'cli' || !in_array($request->getHost(), ['', 'default'], TRUE))) {
      return $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';
    }
    return NULL;
  }

  /**
   * Whether the current request's address is the site's own.
   *
   * From Drush it is what the operator gave with --uri, and a run started
   * from the admin pages is an administrator's own request. Cron in a web
   * request is usually automated cron, at the end of any visitor's request:
   * its Host header is the visitor's choice unless trusted host patterns are
   * configured, and the check would send its probe credential, and requests
   * for any address, wherever that header pointed.
   *
   * @param string $trigger
   *   What started the run.
   */
  protected function trustsRequestAddress(string $trigger): bool {
    return PHP_SAPI === 'cli' || $trigger !== 'cron' || !empty(Settings::get('trusted_host_patterns'));
  }

  /**
   * Requests one page, once per variant, and evaluates what came back.
   *
   * @param array<string, mixed> $run
   *   The run state.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param list<array{variant: string, label: string, skip: \Stringable|string|null, parameters: array<string, int|string>}> $plan
   *   The variants to request, from the page's provider.
   * @param array<string, mixed> $prepared
   *   What the provider prepared.
   *
   * @return array{status: string, http: int, message: \Drupal\Core\StringTranslation\TranslatableMarkup|list<\Drupal\Core\StringTranslation\TranslatableMarkup|string>, findings: int, incomplete: list<\Drupal\Core\StringTranslation\TranslatableMarkup|string>}
   *   The result.
   */
  protected function probe(array &$run, SensitivePage $page, array $plan, array $prepared): array {
    $base = (string) $run['base_url'];
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $monitored = array_values(array_map('strtolower', (array) $settings->get('monitor.headers')));
    $provider = $this->pageResolver->provider($page->provider);
    $findings = 0;
    $notes = [];
    $incomplete = [];
    $observed = [];
    $snapshot = NULL;
    $http = 0;
    $handlers = 0;
    $unparsed = 0;
    $state = $this->pages->load($page->id);

    foreach ($plan as $entry) {
      if ($entry['skip'] !== NULL) {
        $incomplete[] = $entry['skip'] instanceof TranslatableMarkup ? $entry['skip'] : (string) $entry['skip'];
        continue;
      }
      $provider?->prepareVariant($page, $entry['variant'], $prepared);
      $url = $this->pageUrl($page, $run, $base, $entry['parameters']);
      $base_path = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
      $path = substr((string) parse_url($url, PHP_URL_PATH), strlen($base_path));
      $response = $this->fetcher->fetchSite($url, ['Cookie' => $this->probeToken->cookie($path)] + RemoteFetcher::documentHeaders());
      $http = $response->status;
      if ($response->status !== 200) {
        $message = $response->status >= 300 && $response->status < 400
          ? new TranslatableMarkup('The page redirected (HTTP @status) instead of rendering.', [
            '@status' => $response->status,
          ])
          : ($response->status === 403
            ? new TranslatableMarkup('The page answered HTTP 403: the probe account may not open it. If customers can, give the probe account the role they have (Probe account, in the settings); if no customer can, remove the page from the settings.')
            : new TranslatableMarkup('The page answered HTTP @status.', ['@status' => $response->status]));
        $this->pages->saveCheck($page->id, $page->label, 'failed', $response->status, $message, [], []);
        return [
          'status' => 'failed',
          'http' => $response->status,
          'message' => $message,
          'findings' => 0,
          'incomplete' => $incomplete,
        ];
      }

      // The module's own script directives follow the inventory, so they are
      // compared with the policy the inventory builds rather than with the
      // baseline, which would otherwise change at every authorization.
      $variant_snapshot = HeaderSnapshot::normalize($response->headers, $monitored);
      if ($this->policy->isActive() && !$this->ownPolicyMatches($variant_snapshot, $page, $url, $base)) {
        $findings++;
        $notes[] = new TranslatableMarkup('The script directives of the payment page policy as received differ from the ones the inventory builds.');
        $this->alertManager->raise('policy_altered', $page->id, AlertSeverity::Critical,
          new TranslatableMarkup('The script directives of the payment page policy on @page, as received, are not the ones this site sends. Something between Drupal and the browser changed them.', [
            '@page' => $page->label,
          ]), ['headers' => $variant_snapshot], $page->id);
      }
      // The module's own header lines, exactly as it builds them, are checked
      // above and below; leaving them out of the baseline keeps a change of
      // mode from reading as a header change. A line that differs stays in.
      if ($this->policy->isActive()) {
        $variant_snapshot = $this->withoutOwnHeaders($variant_snapshot, $page, $url, $base);
      }
      if ($state === NULL || $state['baseline_headers'] === NULL) {
        $this->pages->setBaseline($page->id, $page->label, $variant_snapshot, NULL);
        $state = $this->pages->load($page->id);
      }
      elseif ($changes = HeaderSnapshot::diff($state['baseline_headers'], $variant_snapshot)) {
        $findings += count($changes);
        $names = array_column($changes, 'header');
        $notes[] = new TranslatableMarkup('Security headers differ from the baseline: @headers.', [
          '@headers' => implode(', ', $names),
        ]);
        $this->alertManager->raise('header_changed', $page->id . ':' . hash('sha256', serialize($changes)), AlertSeverity::Warning,
          new TranslatableMarkup('Security headers on @page differ from the accepted baseline: @headers.', [
            '@page' => $page->label,
            '@headers' => implode(', ', $names),
          ]),
          ['changes' => $changes], $page->id);
      }
      $snapshot ??= $variant_snapshot;

      if ($this->policy->isActive() && !$this->hasOwnPolicy($response->headers, $page)) {
        $findings++;
        $notes[] = new TranslatableMarkup('The payment page policy is missing.');
        $this->alertManager->raise('policy_missing', $page->id, AlertSeverity::Critical,
          new TranslatableMarkup('The payment page Content-Security-Policy is missing from @page as received. Something between Drupal and the browser removed or replaced it, or the policy is not being applied.', [
            '@page' => $page->label,
          ]),
          [], $page->id);
      }
      else {
        $this->alertManager->resolveOpen('policy_missing', $page->id, new TranslatableMarkup('The policy was present on a later check.'));
      }

      $extraction = $this->extractor->extract($response->body, $response->url, $this->localBases($base, (bool) ($run['trust_request'] ?? TRUE)));
      $existing = $this->inventory->loadMultipleByKeys(array_map(static fn (ObservedScript $script): string => $script->key(), $extraction->scripts));
      foreach ($extraction->scripts as $script) {
        if (isset($observed[$script->key()])) {
          continue;
        }
        [$script, $finding] = $this->hashScript($run, $script, $existing[$script->key()] ?? NULL, $page, $url);
        $findings += $finding;
        $observed[$script->key()] = $script;
      }
      $handlers = max($handlers, $extraction->inlineHandlers);
      $unparsed = max($unparsed, $extraction->unparsedScripts);
      $reason = $provider?->verifyProbe($page, $entry['variant'], $response->body, $prepared);
      if ($reason !== NULL) {
        $incomplete[] = $reason instanceof TranslatableMarkup ? $reason : (string) $reason;
      }
    }

    if ($snapshot === NULL) {
      // Every variant was left out: nothing was requested at all.
      $this->pages->saveCheck($page->id, $page->label, 'incomplete', 0, $incomplete, [], $state['last_scripts'] ?? []);
      return [
        'status' => 'incomplete',
        'http' => 0,
        'message' => $incomplete,
        'findings' => 0,
        'incomplete' => $incomplete,
      ];
    }

    $observed = array_values($observed);
    $recorded = $this->inventory->recordObservation($page, $observed, 'probe');
    $findings += count($recorded['new']) + count($recorded['changed']);
    if ($recorded['new']) {
      $notes[] = new TranslatableMarkup('New scripts: @count.', ['@count' => count($recorded['new'])]);
    }
    if ($recorded['changed']) {
      $notes[] = new TranslatableMarkup('Changed scripts: @count.', ['@count' => count($recorded['changed'])]);
    }
    // Scripts past the limit of unreviewed ones are not stored, but they are
    // on the page and nobody authorized them: one of them may be a skimmer.
    $unrecorded = count($recorded['unrecorded']);
    if ($unrecorded) {
      $findings += $unrecorded;
      $notes[] = new TranslatableMarkup('Scripts not added to the inventory because too many on the page await review: @count.', [
        '@count' => $unrecorded,
      ]);
    }
    $reviewed = (bool) $this->state->get(ScriptInventory::REVIEWED_STATE);
    if ($reviewed && $recorded['unauthorized']) {
      $findings += count($recorded['unauthorized']);
      $notes[] = new TranslatableMarkup('Scripts on the page that are not authorized: @count.', [
        '@count' => count($recorded['unauthorized']),
      ]);
    }
    if ($reviewed && ($recorded['unauthorized'] || $unrecorded)) {
      $this->alertManager->raise('unauthorized_present', $page->id, AlertSeverity::Warning,
        new TranslatableMarkup('Scripts on @page that are not authorized: @count.', [
          '@page' => $page->label,
          '@count' => count($recorded['unauthorized']) + $unrecorded,
        ]),
        ['script_ids' => $recorded['unauthorized']], $page->id);
    }
    elseif (!$recorded['unauthorized'] && !$unrecorded) {
      $this->alertManager->resolveOpen('unauthorized_present', $page->id, new TranslatableMarkup('Every script on the page was authorized at a later check.'));
    }

    // Until a person accepts it, the baseline is only what the first check
    // happened to receive: say so on every run.
    if ($state !== NULL && (int) $state['baseline_by'] === 0) {
      $findings++;
      $notes[] = new TranslatableMarkup('The security header baseline has not been reviewed yet.');
      $this->alertManager->raise('baseline_unreviewed', $page->id, AlertSeverity::Notice,
        new TranslatableMarkup('The security header baseline of @page was recorded by a check and has not been reviewed. Review the headers and accept them as the baseline.', [
          '@page' => $page->label,
        ]), [], $page->id);
    }

    $scripts = [];
    foreach ($observed as $script) {
      $scripts[$script->key()] = $script->hash;
    }
    $removed = array_diff_key($state['last_scripts'] ?? [], $scripts);
    if ($removed) {
      $records = $this->inventory->loadMultipleByKeys(array_keys($removed));
      foreach ($records as $record) {
        $this->eventLog->log('script_removed', new TranslatableMarkup('@script is no longer on @page.', [
          '@script' => $record->label(),
          '@page' => $page->label,
        ]), [
          'script_id' => $record->id,
          'page_id' => $page->id,
        ]);
        if ($record->status === ScriptStatus::Authorized) {
          $this->alertManager->raise('script_removed', $page->id . ':' . $record->key, AlertSeverity::Notice,
            new TranslatableMarkup('Authorized script @script is no longer on @page. If it was a defensive script, find out why.', [
              '@script' => $record->shortLabel(),
              '@page' => $page->label,
            ]),
            [], $page->id, $record->id);
        }
      }
    }

    // A script tag the parser could not place is a script a browser may run
    // that nobody can review: never a clean result.
    if ($unparsed > 0) {
      $findings += $unparsed;
      $notes[] = new TranslatableMarkup('Script tags the parser could not place, whose scripts a browser may run: @count.', [
        '@count' => $unparsed,
      ]);
      $this->alertManager->raise('unparsed_script', $page->id, AlertSeverity::Warning,
        new TranslatableMarkup('@page holds @count script tags that a browser may run but the inventory cannot read, written the way skimmers hide from tools (inside noscript, SVG or odd comments). Inspect the page source.', [
          '@page' => $page->label,
          '@count' => $unparsed,
        ]),
        ['count' => $unparsed, 'source' => 'probe'], $page->id);
    }
    else {
      $this->alertManager->resolveOpen('unparsed_script', $page->id, new TranslatableMarkup('Every script tag was readable at a later check.'));
    }

    if ($handlers > 0 && $this->policy->isActive()) {
      $notes[] = new TranslatableMarkup('Inline event handlers, which the policy blocks: @count.', [
        '@count' => $handlers,
      ]);
      $this->alertManager->raise('inline_handlers', $page->id, AlertSeverity::Notice,
        new TranslatableMarkup('@page has inline event handlers or javascript: links (@count). The payment page policy blocks them; move them into a script file.', [
          '@page' => $page->label,
          '@count' => $handlers,
        ]),
        ['count' => $handlers], $page->id);
    }

    $status = $findings > 0 ? 'changed' : ($incomplete ? 'incomplete' : 'ok');
    $message = array_merge($notes, $incomplete) ?: new TranslatableMarkup('No changes.');
    $this->pages->saveCheck($page->id, $page->label, $status, $http, $message, $snapshot, $scripts);
    return [
      'status' => $status,
      'http' => $http,
      'message' => $message,
      'findings' => $findings,
      'incomplete' => $incomplete,
    ];
  }

  /**
   * Returns the one request a page needs when its provider plans none.
   *
   * @return array{variant: string, label: string, skip: null, parameters: array<string, int|string>}
   *   A variant without a gateway or other setup.
   */
  protected static function plainVariant(): array {
    return ['variant' => '', 'label' => '', 'skip' => NULL, 'parameters' => []];
  }

  /**
   * Returns the bases under which a script URL is a local file.
   *
   * The site's own base, and the base the file URL generator gives local
   * files when a CDN or object store serves them (the cdn module, s3fs and
   * similar rewrite file URLs that way).
   *
   * @param string $base
   *   The storefront base URL.
   * @param bool $trust_request
   *   Whether the current request's address can be trusted; the file URL
   *   generator builds on it when no CDN rewrites file URLs.
   *
   * @return list<string>
   *   Bases, the site's own first.
   */
  protected function localBases(string $base, bool $trust_request = TRUE): array {
    $bases = [$base];
    $probe = 'core/misc/drupal.js';
    $generated = '';
    if ($trust_request) {
      try {
        $generated = $this->fileUrlGenerator->generateAbsoluteString($probe);
      }
      catch (\Throwable) {
        // The configured file hosts below still apply.
      }
    }
    if (str_ends_with($generated, $probe)) {
      $file_base = substr($generated, 0, -strlen($probe));
      if ($file_base !== '' && $file_base !== $base && str_starts_with($file_base, 'http')) {
        $bases[] = $file_base;
      }
    }
    foreach ((array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('monitor.file_hosts') as $host) {
      $host = rtrim((string) $host, '/') . '/';
      if ($host !== '/' && !in_array($host, $bases, TRUE)) {
        $bases[] = $host;
      }
    }
    return $bases;
  }

  /**
   * Compares the script directives received with what the inventory builds.
   *
   * On a match, the directives are replaced in the snapshot by a placeholder,
   * so that the header baseline covers the rest of the policy without
   * changing at every authorization.
   *
   * @param array<string, list<string>> $snapshot
   *   The normalized headers, changed in place.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $url
   *   The URL that was requested.
   * @param string $base
   *   The storefront base URL.
   *
   * @return bool
   *   Whether every policy of this module carried the expected directives.
   */
  protected function ownPolicyMatches(array &$snapshot, SensitivePage $page, string $url, string $base): bool {
    $built = $this->policy->build($page, $this->probeRequest($url, $base));
    $expected = [];
    foreach ([$built['primary'], $built['companion']] as $policy) {
      if ($policy !== NULL) {
        $expected[] = HeaderSnapshot::scriptDirectives(HeaderSnapshot::maskNonces($policy->headerValue()));
      }
    }
    $matches = TRUE;
    foreach (['content-security-policy', 'content-security-policy-report-only'] as $name) {
      foreach ($snapshot[$name] ?? [] as $i => $value) {
        if (!str_contains($value, '/payment-page-integrity/report/')) {
          continue;
        }
        if (!self::scriptDirectivesAllowed(HeaderSnapshot::scriptDirectives($value), $expected)) {
          $matches = FALSE;
          continue;
        }
        $snapshot[$name][$i] = HeaderSnapshot::withoutScriptDirectives($value);
      }
      if (isset($snapshot[$name])) {
        sort($snapshot[$name]);
      }
    }
    return $matches;
  }

  /**
   * Removes the header lines this module sends, as it would send them.
   *
   * @param array<string, list<string>> $snapshot
   *   The normalized headers, with the module's script directives already
   *   replaced by ownPolicyMatches().
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $url
   *   The URL requested.
   * @param string $base
   *   The storefront base URL.
   *
   * @return array<string, list<string>>
   *   The snapshot without them.
   */
  protected function withoutOwnHeaders(array $snapshot, SensitivePage $page, string $url, string $base): array {
    $request = $this->probeRequest($url, $base);
    $built = $this->policy->build($page, $request);
    // The report address is built from wherever the check runs (Drush, cron,
    // a page), which need not be the storefront's address; the policy is
    // recognized by the rest.
    foreach ([$built['primary'], $built['companion']] as $policy) {
      if ($policy === NULL) {
        continue;
      }
      $name = strtolower($policy->headerName());
      $own = HeaderSnapshot::withoutReportDirectives(HeaderSnapshot::withoutScriptDirectives(HeaderSnapshot::maskNonces($policy->headerValue())));
      foreach ($snapshot[$name] ?? [] as $i => $value) {
        if (HeaderSnapshot::withoutReportDirectives($value) === $own && str_contains($value, '/payment-page-integrity/report/' . $page->id . '/')) {
          unset($snapshot[$name][$i]);
          break;
        }
      }
    }
    // The module adds its own member to any Reporting-Endpoints there.
    if ($this->policy->reportingEndpointsMember($page, $request) !== NULL) {
      foreach ($snapshot['reporting-endpoints'] ?? [] as $i => $value) {
        $snapshot['reporting-endpoints'][$i] = trim((string) preg_replace('/(^|,)\s*' . preg_quote(ReportEndpoint::GROUP, '/') . '="[^"]*"\s*/', '$1', $value), " ,");
      }
      $snapshot['reporting-endpoints'] = array_values(array_filter($snapshot['reporting-endpoints'] ?? [], static fn (string $value): bool => $value !== ''));
    }
    $kept = [];
    foreach ($snapshot as $name => $values) {
      if ($values) {
        $kept[$name] = array_values($values);
      }
    }
    return $kept;
  }

  /**
   * Returns a request for a page as the check requested it.
   *
   * The storefront can live under a path; the request knows it as its base
   * path, as when the page is served, so the policy built for it lists the
   * same local sources.
   *
   * @param string $url
   *   The URL requested.
   * @param string $base
   *   The storefront base URL.
   */
  protected function probeRequest(string $url, string $base): Request {
    $base_path = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
    $request = Request::create($url, 'GET', [], [], [], [
      'SCRIPT_NAME' => $base_path . '/index.php',
      'SCRIPT_FILENAME' => DRUPAL_ROOT . '/index.php',
    ]);
    $request->attributes->set(ProbeAuthenticationProvider::ATTRIBUTE, TRUE);
    return $request;
  }

  /**
   * Fills in the hash of a script as a browser would receive it.
   *
   * @param array<string, mixed> $run
   *   The run state, for the fetch budget.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The script from the page.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord|null $record
   *   Its inventory item, if it has one.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $page_url
   *   The page's address, sent as the referrer of the script's request.
   *
   * @return array{0: \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript, 1: int}
   *   The script with its hash, and the number of findings.
   */
  protected function hashScript(array &$run, ObservedScript $script, ?ScriptRecord $record, SensitivePage $page, string $page_url = ''): array {
    if ($script->type === ScriptType::Inline || $script->url === NULL) {
      return [$script, 0];
    }
    if ($script->type === ScriptType::External && $record !== NULL && $record->monitoring === 'origin') {
      return [$script, 0];
    }
    if ($run['fetches'] >= self::FETCH_BUDGET) {
      return [
        $script->type === ScriptType::File ? $script->withHash($this->hasher->hash($script->identifier)) : $script,
        0,
      ];
    }
    $run['fetches']++;
    try {
      $response = $script->type === ScriptType::File
        ? $this->fetcher->fetchSite($script->url, $page_url !== '' ? RemoteFetcher::scriptHeaders($page_url, TRUE) : [], RemoteFetcher::MAX_SCRIPT_BYTES)
        : $this->fetcher->fetchExternal($script->url, $page_url);
    }
    catch (FetchException $e) {
      $this->alertManager->raise('script_fetch_failed', $script->key(), AlertSeverity::Notice,
        new TranslatableMarkup('Could not download @script (@page): @reason', [
          '@script' => $script->identifier,
          '@page' => $page->label,
          '@reason' => $e->getMessage(),
        ]), [], $page->id, $record?->id);
      return [
        $script->type === ScriptType::File ? $script->withHash($this->hasher->hash($script->identifier)) : $script,
        0,
      ];
    }
    if ($response->status !== 200) {
      $this->alertManager->raise('script_fetch_failed', $script->key(), AlertSeverity::Notice,
        new TranslatableMarkup('Downloading @script (@page) answered HTTP @status.', [
          '@script' => $script->identifier,
          '@page' => $page->label,
          '@status' => $response->status,
        ]), [], $page->id, $record?->id);
      return [
        $script->type === ScriptType::File ? $script->withHash($this->hasher->hash($script->identifier)) : $script,
        0,
      ];
    }
    $received = Integrity::hash($response->body);
    if ($script->type === ScriptType::External) {
      return [$script->withHash($received), 0];
    }
    // Local files are recorded with their on-disk hash, the same value live
    // page views and integrity attributes use, so the two never fight. A
    // served copy that differs is its own finding: something between Drupal
    // and the browser changed it, and an integrity attribute would block it.
    $disk = $this->hasher->hash($script->identifier);
    if ($disk !== NULL && !hash_equals($disk, $received)) {
      $this->alertManager->raise('served_differs', $script->key(), AlertSeverity::Warning,
        new TranslatableMarkup('Served copy of @script differs from the file on disk (@page). A proxy, CDN or cache altered it.', [
          '@script' => $script->identifier,
          '@page' => $page->label,
        ]),
        ['disk' => $disk, 'received' => $received], $page->id, $record?->id);
      return [$script->withHash($disk), 1];
    }
    $this->alertManager->resolveOpen('served_differs', $script->key(), new TranslatableMarkup('The served copy matched the file on disk at a later check.'));
    return [$script->withHash($disk ?? $received), 0];
  }

  /**
   * Whether the received headers carry this page's payment page policy.
   *
   * @param array<string, list<string>> $headers
   *   Response headers, names lowercased.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   */
  protected function hasOwnPolicy(array $headers, SensitivePage $page): bool {
    $name = $this->policy->isReportOnly() ? 'content-security-policy-report-only' : 'content-security-policy';
    $marker = '/payment-page-integrity/report/' . $page->id . '/';
    foreach ($headers[$name] ?? [] as $value) {
      if (str_contains($value, $marker) && str_contains($value, "'nonce-")) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether received script directives are no looser than a built policy.
   *
   * The received script-src may lose sources (the csp module reduces source
   * lists it merges) but never gain one, must keep the nonce, and any
   * script-src-elem must repeat it; script-src-attr must be absent.
   *
   * @param array<string, list<string>> $received
   *   The received script directives.
   * @param list<array<string, list<string>>> $expected
   *   The script directives of the policies the inventory builds.
   */
  protected static function scriptDirectivesAllowed(array $received, array $expected): bool {
    $sources = $received['script-src'] ?? NULL;
    if ($sources === NULL || !in_array("'nonce-*'", $sources, TRUE) || isset($received['script-src-attr'])) {
      return FALSE;
    }
    if (isset($received['script-src-elem']) && $received['script-src-elem'] !== $sources) {
      return FALSE;
    }
    foreach ($expected as $built) {
      if (array_diff($sources, $built['script-src'] ?? []) === []) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds the absolute URL the check requests for a page.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param array<string, mixed> $run
   *   The run state.
   * @param string $base
   *   The storefront base URL.
   * @param array<string, int|string> $parameters
   *   Parameters of the variant being requested, which take precedence.
   */
  protected function pageUrl(SensitivePage $page, array $run, string $base, array $parameters = []): string {
    // Only the parameters the page needs; anything else would end up in the
    // query string.
    $available = ['user' => $run['uid']] + $parameters + (array) $run['parameters'];
    $route_parameters = $page->routeParameters + array_intersect_key($available, array_flip($page->requiredParameters));
    return Url::fromRoute($page->routeName, $route_parameters, ['absolute' => TRUE, 'base_url' => rtrim($base, '/')])
      ->toString(TRUE)
      ->getGeneratedUrl();
  }

}
