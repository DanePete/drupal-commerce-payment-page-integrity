<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the scheduled change and tamper check against a simulated site.
 */
#[CoversClass(IntegrityCheck::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class IntegrityCheckTest extends IntegrityKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_payment_example', 'commerce_payment_page_integrity_test'];

  /**
   * The storefront base URL the check requests.
   */
  private const string BASE = 'https://shop.example.test/';

  /**
   * Responses keyed by URL without query string: [status, headers, body].
   *
   * @var array<string, array<int, mixed>>
   */
  protected array $responses = [];

  /**
   * Requests made: URL => request headers.
   *
   * @var list<array{url: string, headers: array<array<string>>}>
   */
  protected array $requests = [];

  /**
   * Security headers every page answers with.
   *
   * @var array<string, string>
   */
  protected array $pageHeaders = [
    'Content-Type' => 'text/html; charset=UTF-8',
    'Strict-Transport-Security' => 'max-age=31536000',
    'X-Frame-Options' => 'SAMEORIGIN',
    'X-Content-Type-Options' => 'nosniff',
  ];

  /**
   * The scripts every page carries.
   */
  protected string $pageScripts = '<script src="/core/misc/drupal.js?v=11"></script><script src="https://js.example.test/v3/"></script><script>init()</script>';

  /**
   * Whether every page answers with an error.
   */
  protected bool $failPages = FALSE;

  /**
   * The status the add payment method form answers with, when not 200.
   */
  protected int $paymentMethodFormStatus = 200;

  /**
   * A Content-Security-Policy the review step answers with, if any.
   */
  protected ?string $reviewPolicy = NULL;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Every request the check makes goes to this handler instead of the
    // network.
    $container->register('commerce_payment_page_integrity.http_client', Client::class)
      ->addArgument(['handler' => HandlerStack::create([$this, 'handle'])]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.base_url', self::BASE)->save();
    // A gateway that saves cards, so the form for adding one is checked.
    PaymentGateway::create([
      'id' => 'onsite',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => 'made-up-key', 'payment_method_types' => ['credit_card']],
    ])->save();
    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => 'ACME-1',
      'price' => ['number' => '5.00', 'currency_code' => 'USD'],
      'status' => 1,
    ]);
    $variation->save();
    Product::create([
      'type' => 'default',
      'title' => 'Acme anvil',
      'variations' => [$variation],
      'stores' => [$this->store],
      'status' => 1,
    ])->save();
    $this->responses['https://js.example.test/v3/'] = [200, ['Content-Type' => 'text/javascript'], 'sdk v1'];
    $this->responses[self::BASE . 'core/misc/drupal.js'] = [
      200,
      ['Content-Type' => 'text/javascript'],
      (string) file_get_contents($this->root . '/core/misc/drupal.js'),
    ];
  }

  /**
   * Serves a simulated site.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   * @param array<string, mixed> $options
   *   Request options.
   */
  public function handle(RequestInterface $request, array $options): mixed {
    $uri = $request->getUri();
    $url = (string) $uri->withQuery('')->withFragment('');
    $this->requests[] = ['url' => (string) $uri, 'headers' => $request->getHeaders()];
    if (isset($this->responses[$url])) {
      $status = (int) $this->responses[$url][0];
      $headers = (array) $this->responses[$url][1];
      $body = (string) $this->responses[$url][2];
    }
    elseif ($this->failPages && (str_starts_with($url, self::BASE . 'checkout/') || str_contains($url, '/payment-methods/add'))) {
      [$status, $headers, $body] = [500, [], 'Error'];
    }
    elseif ($this->paymentMethodFormStatus !== 200 && str_contains($url, '/payment-methods/add')) {
      [$status, $headers, $body] = [$this->paymentMethodFormStatus, [], 'Access denied'];
    }
    elseif (str_starts_with($url, self::BASE . 'checkout/') || str_contains($url, '/payment-methods/add')) {
      [$status, $headers, $body] = [
        200,
        $this->pageHeaders + ($this->reviewPolicy !== NULL && str_ends_with($url, '/review') ? ['Content-Security-Policy' => $this->reviewPolicy] : []),
        '<!DOCTYPE html><html><head>' . $this->pageScripts . '</head><body><form><div class="checkout-pane checkout-pane-payment-information"></div></form></body></html>',
      ];
    }
    else {
      [$status, $headers, $body] = [404, [], 'Not found'];
    }
    if (isset($options['sink']) && $options['sink'] instanceof StreamInterface) {
      $options['sink']->write($body);
    }
    return Create::promiseFor(new Response($status, $headers, $body));
  }

  /**
   * Returns the open alerts as type => count.
   *
   * @return array<string, int>
   *   Counts.
   */
  protected function openAlerts(): array {
    $counts = [];
    foreach ($this->container()->get(AlertManager::class)->list(['status' => 'unresolved'], NULL) as $alert) {
      $counts[$alert['type']] = ($counts[$alert['type']] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
  }

  /**
   * Accepts the header baselines a check recorded, as a reviewer does.
   *
   * @param \Drupal\user\UserInterface $reviewer
   *   The reviewer.
   */
  protected function acceptBaselines(UserInterface $reviewer): void {
    $pages = $this->container()->get(PageRepository::class);
    foreach ($pages->loadAll() as $state) {
      if (!empty($state['last_headers'])) {
        $pages->setBaseline($state['page_id'], $state['label'], $state['last_headers'], $reviewer);
        // Accepting is the response to the alerts about the baseline.
        $this->container()->get(AlertManager::class)->resolveOpen('baseline_unreviewed', $state['page_id'], 'The baseline was accepted.', $reviewer);
      }
    }
  }

  /**
   * A first run, a clean run, then tampering of every kind.
   */
  public function testCheck(): void {
    $check = $this->container()->get(IntegrityCheck::class);
    $this->assertTrue($check->isDue());

    // First run: everything is new; baselines are recorded unreviewed.
    $summary = $check->run('cron');
    $this->assertSame('findings', $summary['status'], $summary['message']);
    $this->assertSame(3, $summary['pages'], 'Order information, review and the stored payment method form.');
    $this->assertSame(3, $summary['checked']);
    $this->assertFalse($check->isDue());

    $urls = array_column($this->requests, 'url');
    $checkout = array_values(array_filter($urls, static fn (string $url): bool => str_contains($url, '/checkout/')));
    $this->assertCount(2, $checkout);
    $this->assertMatchesRegularExpression('#^https://shop\.example\.test/checkout/\d+/order_information$#', $checkout[0]);
    $this->assertMatchesRegularExpression('#^https://shop\.example\.test/checkout/\d+/review$#', $checkout[1]);
    $this->assertSame([], preg_grep('#/checkout/\d+/payment$#', $urls), 'The step that processes payment is never requested.');
    // Each page request carried a fresh token for exactly its own path.
    $page_request = $this->requests[0];
    $cookie = (string) ($page_request['headers']['Cookie'][0] ?? '');
    $this->assertStringStartsWith(ProbeToken::cookieName() . '=', $cookie);
    $token = substr($cookie, strlen(ProbeToken::cookieName()) + 1);
    // The check looks like a browser, not like a named bot.
    $this->assertStringStartsWith('Mozilla/5.0', (string) ($page_request['headers']['User-Agent'][0] ?? ''));
    $path = (string) parse_url($page_request['url'], PHP_URL_PATH);
    $this->assertTrue($this->container()->get(ProbeToken::class)->verify($token, $path));
    // The probe cart is gone.
    $probe = $this->container()->get(ProbeAccount::class)->load();
    $this->assertNotNull($probe);
    $this->assertSame([], \Drupal::entityQuery('commerce_order')->accessCheck(FALSE)->condition('uid', $probe->id())->execute());

    $inventory = $this->container()->get(ScriptInventory::class);
    $this->assertSame(3, $inventory->counts()['pending']);
    $external = $inventory->list(['type' => 'external'], NULL)[0];
    $this->assertSame(Integrity::hash('sdk v1'), $external->currentHash, 'External scripts are downloaded and hashed.');
    $local = $inventory->list(['type' => 'file'], NULL)[0];
    $this->assertSame(Integrity::hash((string) file_get_contents($this->root . '/core/misc/drupal.js')), $local->currentHash);
    $pages = $this->container()->get(PageRepository::class);
    $state = $pages->load('checkout.default.review');
    $this->assertNotNull($state);
    $this->assertSame(0, $state['baseline_by'], 'The first baseline is recorded as unreviewed.');
    $this->assertSame(['max-age=31536000'], $state['baseline_headers']['strict-transport-security'] ?? NULL);
    $this->assertArrayNotHasKey('content-type', (array) $state['baseline_headers'], 'Only security-impacting headers are kept.');

    // Review everything: the next run is clean.
    $reviewer = $this->createUser();
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $reviewer);
    }
    $this->acceptBaselines($reviewer);
    $summary = $check->run('drush');
    $this->assertSame('ok', $summary['status'], $summary['message']);
    $this->assertSame([], array_diff_key($this->openAlerts(), ['initial_inventory' => 1, 'settings_changed' => 1]));

    // The vendor ships a new SDK, a proxy rewrites drupal.js, HSTS is lost
    // and an inline script appears.
    $this->responses['https://js.example.test/v3/'][2] = 'sdk v2';
    $this->responses[self::BASE . 'core/misc/drupal.js'][2] .= "\n/* injected */";
    unset($this->pageHeaders['Strict-Transport-Security']);
    $this->pageScripts .= '<script>steal()</script>';
    $summary = $check->run('cron');
    $this->assertSame('findings', $summary['status']);
    $alerts = $this->openAlerts();
    $this->assertSame(1, $alerts['script_changed'], 'The authorized SDK changed.');
    $this->assertSame(1, $alerts['served_differs'], 'drupal.js as served differs from the file on disk.');
    $this->assertSame(3, $alerts['header_changed'], 'One per page.');
    $this->assertSame(1, $alerts['unauthorized_script']);
    $this->assertSame(3, $alerts['unauthorized_present']);

    // The defensive script disappears.
    $this->pageScripts = '<script src="/core/misc/drupal.js?v=11"></script><script>init()</script><script>steal()</script>';
    $check->run('cron');
    $this->assertSame(3, $this->openAlerts()['script_removed']);
  }

  /**
   * The enforced policy must arrive with the page.
   */
  public function testPolicyPresence(): void {
    $check = $this->container()->get(IntegrityCheck::class);
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $check->run('cron');
    $this->assertSame(3, $this->openAlerts()['policy_missing']);

    $this->pageHeaders['Content-Security-Policy'] = "script-src 'nonce-AAAAAAAAAAAAAAAAAAAAAA' 'strict-dynamic'; report-uri https://shop.example.test/payment-page-integrity/report/checkout.default.review/sig";
    $check->run('cron');
    $alerts = $this->container()->get(AlertManager::class)->list(['type' => 'policy_missing'], NULL);
    $current = array_filter($alerts, static fn (array $alert): bool => (int) $alert['cleared_at'] === 0);
    $current_pages = array_values(array_map(static fn (array $alert): string => (string) $alert['page_id'], $current));
    sort($current_pages);
    $this->assertSame(['checkout.default.order_information', 'route.entity.commerce_payment_method.add_form'], $current_pages, 'Only the page whose own policy arrived has its condition cleared.');
    // Cleared is not resolved: the alert waits for a person.
    $this->assertCount(3, array_filter($alerts, static fn (array $alert): bool => $alert['status'] === 'open'));
  }

  /**
   * A loose script-src put in front of the module's own is an altered policy.
   *
   * Browsers obey the first of two directives with the same name, so a proxy
   * or CDN rule that prepends "script-src * 'unsafe-inline'" disarms the
   * policy while the module's own directive still follows, untouched.
   */
  public function testPrependedScriptDirectiveIsAltered(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $own = "script-src 'nonce-AAAAAAAAAAAAAAAAAAAAAA' 'strict-dynamic' 'report-sample'; object-src 'none'; base-uri 'self'; report-uri https://shop.example.test/payment-page-integrity/report/checkout.default.review/sig";
    $this->reviewPolicy = "script-src * 'unsafe-inline'; " . $own;
    $this->container()->get(IntegrityCheck::class)->run('cron');
    $altered = $this->container()->get(AlertManager::class)->list([
      'type' => 'policy_altered',
      'page_id' => 'checkout.default.review',
    ], NULL);
    $this->assertCount(1, $altered, 'The policy browsers obey on the review step allows any script.');
    $this->assertSame('critical', $altered[0]['severity']);
  }

  /**
   * A script tag the parser could not place is a finding, never "ok".
   */
  public function testScriptHiddenFromParserIsFinding(): void {
    $check = $this->container()->get(IntegrityCheck::class);
    $check->run('cron');
    $inventory = $this->container()->get(ScriptInventory::class);
    $reviewer = $this->createUser();
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $reviewer);
    }
    $this->acceptBaselines($reviewer);
    $this->assertSame('ok', $check->run('cron')['status']);

    // A browser, which parses noscript as raw text, runs steal(); a parser
    // without scripting reads it as the content of a style element.
    $this->pageScripts .= '<noscript><style></noscript><script>steal()</script></style></noscript>';
    $summary = $check->run('cron');
    $this->assertSame('findings', $summary['status'], 'A script the parser could not place is a finding.');
    $this->assertSame(3, $this->openAlerts()['unparsed_script'] ?? 0, 'One alert per page.');
  }

  /**
   * Scripts left out of the inventory are never reported as all authorized.
   *
   * Past the limit of unreviewed inline scripts (or external URLs with query
   * strings) a page's new ones are not stored. A skimmer that arrives then
   * must still make the check report findings, not "ok".
   */
  public function testScriptsOverTheLimitAreFindings(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.max_pending_inline', 1)->save();
    $check = $this->container()->get(IntegrityCheck::class);
    $check->run('cron');
    // The site reviews its file and its SDK; its inline script, which embeds
    // a value that changes per view, stays unreviewed.
    $inventory = $this->container()->get(ScriptInventory::class);
    $reviewer = $this->createUser();
    foreach ($inventory->list([], NULL) as $record) {
      if ($record->type->value !== 'inline') {
        $inventory->authorize($record->id, 'Part of the made-up checkout.', $reviewer);
      }
    }
    $this->acceptBaselines($reviewer);

    $this->pageScripts = '<script src="/core/misc/drupal.js?v=11"></script><script src="https://js.example.test/v3/"></script><script>init(2)</script><script>steal()</script>';
    $summary = $check->run('cron');
    $this->assertSame('findings', $summary['status'], $summary['message']);
    $this->assertSame(3, $this->openAlerts()['unauthorized_present'] ?? 0, 'No page is reported as wholly authorized.');
    $state = $this->container()->get(PageRepository::class)->load('checkout.default.review');
    $this->assertNotNull($state);
    $this->assertSame('changed', $state['last_check_status']);
    $this->assertStringContainsString('not added to the inventory', (string) $state['last_check_message']);
  }

  /**
   * A page the probe account may not open says how to give it access.
   */
  public function testForbiddenPageNamesTheProbeAccount(): void {
    $this->paymentMethodFormStatus = 403;
    $summary = $this->container()->get(IntegrityCheck::class)->run('manual');
    $this->assertSame(2, $summary['checked']);
    $this->assertSame(1, $this->openAlerts()['page_check_failed']);
    $state = $this->container()->get(PageRepository::class)->load('route.entity.commerce_payment_method.add_form');
    $this->assertNotNull($state);
    $this->assertSame(403, (int) $state['last_check_http']);
    $this->assertStringContainsString('give the probe account the role', (string) $state['last_check_message']);

    // Once no gateway saves payment methods the page is skipped, and its
    // failure is marked cleared for a person to resolve.
    PaymentGateway::load('onsite')?->disable()->save();
    $this->container()->get(SensitivePageResolver::class)->reset();
    $this->assertSame(2, $this->container()->get(IntegrityCheck::class)->run('manual')['checked']);
    $alerts = $this->container()->get(AlertManager::class)->list(['type' => 'page_check_failed'], NULL);
    $this->assertCount(1, $alerts);
    $this->assertGreaterThan(0, (int) $alerts[0]['cleared_at']);
    $this->assertStringContainsString('no longer requests this page', (string) $alerts[0]['cleared_note']);
    $this->assertSame('open', $alerts[0]['status']);
  }

  /**
   * Failures alert instead of passing silently.
   */
  public function testFailures(): void {
    $check = $this->container()->get(IntegrityCheck::class);

    // A script that cannot be downloaded, and one on an internal address.
    $this->responses['https://js.example.test/v3/'] = [500, [], ''];
    $this->pageScripts .= '<script src="https://internal.example.test/x.js"></script>';
    \Drupal::state()->set('commerce_payment_page_integrity_test.hosts', ['internal.example.test' => ['10.0.0.5']]);
    $summary = $check->run('cron');
    $this->assertSame('findings', $summary['status']);
    $this->assertSame(2, $this->openAlerts()['script_fetch_failed'], 'The 500 and the internal host are both reported.');
    $this->assertSame([], preg_grep('#internal\.example\.test#', array_column($this->requests, 'url')), 'The internal host is never requested.');

    // Every page fails: the run fails, critically.
    $this->failPages = TRUE;
    $summary = $check->run('cron');
    $this->assertSame('failed', $summary['status']);
    $this->assertSame(0, $summary['checked']);
    $alerts = $this->openAlerts();
    $this->assertSame(1, $alerts['check_failed']);
    $this->assertSame(3, $alerts['page_check_failed']);
    $this->assertFalse($check->isDue(), 'A failed run is retried after an hour, not on every cron run.');
    \Drupal::state()->set(IntegrityCheck::STATE_LAST, [
      'started' => \Drupal::time()->getCurrentTime() - 3601,
      'status' => 'failed',
    ]);
    $this->assertTrue($check->isDue());

    // No base URL from the command line is a failure too: Drush without
    // --uri makes its request for the host "default".
    $this->failPages = FALSE;
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.base_url', '')->save();
    // The check reads the main request, the first on the stack.
    $stack = $this->container()->get('request_stack');
    $main = $stack->pop();
    $stack->push(Request::create('http://default/'));
    $summary = $check->run('cron');
    $this->assertSame('failed', $summary['status']);
    $this->assertStringContainsString('give Drush the address with --uri', $summary['message']);
    $this->assertNull($check->baseUrl());
    // With --uri, the check requests that address.
    $stack->pop();
    $stack->push(Request::create('https://shop.example.test/'));
    $this->assertSame(self::BASE, $check->baseUrl());
    $stack->pop();
    if ($main !== NULL) {
      $stack->push($main);
    }

    // Recovery marks the failure alerts as cleared; they stay for a person.
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.base_url', self::BASE)->save();
    $check->run('cron');
    $this->acceptBaselines($this->createUser());
    $this->assertSame('ok', $check->run('cron')['status'], 'Scripts that cannot be downloaded are notices, not findings.');
    foreach (['check_failed', 'page_check_failed'] as $type) {
      foreach ($this->container()->get(AlertManager::class)->list(['type' => $type], NULL) as $alert) {
        $this->assertGreaterThan(0, (int) $alert['cleared_at'], $type . ' is marked cleared.');
        $this->assertSame('open', $alert['status'], $type . ' is not resolved by the system.');
      }
    }
    $this->assertNotNull(\Drupal::state()->get(IntegrityCheck::STATE_LAST_SUCCESS));
  }

  /**
   * Files a CDN serves are the site's own files, not new external scripts.
   *
   * Every rewritten file would otherwise be a new unauthorized item on every
   * run, downloaded as if it were a third party's and never compared with the
   * file on disk.
   */
  public function testFilesServedFromAnotherHost(): void {
    $disk = (string) file_get_contents($this->root . '/core/misc/drupal.js');
    $js = ['Content-Type' => 'text/javascript'];
    $this->responses['https://files.example.test/core/misc/drupal.js'] = [200, $js, $disk];
    $this->pageScripts = '<script src="https://files.example.test/core/misc/drupal.js?v=11"></script>';
    $inventory = $this->container()->get(ScriptInventory::class);
    $check = $this->container()->get(IntegrityCheck::class);

    // Without being told, the CDN host is a third party.
    $check->run('cron');
    $this->assertCount(1, $inventory->list(['type' => 'external'], NULL));
    $this->assertSame([], $inventory->list(['type' => 'file'], NULL));

    // Told about it, the same URL is the local file, compared with the disk.
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.file_hosts', ['https://files.example.test/'])->save();
    $this->responses['https://files.example.test/core/misc/drupal.js'][2] = $disk . "\n/* injected by the CDN */";
    $this->pageScripts = '<script src="https://files.example.test/core/misc/drupal.js?v=12"></script>';
    $check->run('cron');
    $files = $inventory->list(['type' => 'file'], NULL);
    $this->assertCount(1, $files);
    $this->assertSame('core/misc/drupal.js', $files[0]->identifier);
    $this->assertSame(Integrity::hash($disk), $files[0]->currentHash, 'The file on disk is what is recorded.');
    $this->assertSame(1, $this->openAlerts()['served_differs'], 'A CDN that changed the file is found.');
  }

  /**
   * A check that has not succeeded for too long is a critical alert.
   *
   * The check runs from cron: when cron stops, nothing runs and nothing
   * alerts, until cron runs again and says so.
   */
  public function testOverdueCheckIsAnAlert(): void {
    $check = $this->container()->get(IntegrityCheck::class);
    $now = \Drupal::time()->getCurrentTime();
    $state = \Drupal::state();

    $state->set(IntegrityCheck::STATE_LAST_SUCCESS, $now - 3600);
    $this->assertFalse($check->alertIfOverdue());
    $this->assertArrayNotHasKey('check_overdue', $this->openAlerts());

    // The interval is a day; a day more is the grace before it is overdue.
    $state->set(IntegrityCheck::STATE_LAST_SUCCESS, $now - 86400 * 3);
    $this->assertTrue($check->alertIfOverdue());
    $alerts = $this->container()->get(AlertManager::class)->list(['type' => 'check_overdue'], NULL);
    $this->assertCount(1, $alerts);
    $this->assertSame('critical', $alerts[0]['severity']);

    // Checking is switched off on purpose: nothing is overdue.
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.enabled', FALSE)->save();
    $this->assertFalse($check->alertIfOverdue());
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.enabled', TRUE)->save();

    // A check that succeeds later marks the alert cleared; a person closes it.
    $check->run('cron');
    $alerts = $this->container()->get(AlertManager::class)->list(['type' => 'check_overdue'], NULL);
    $this->assertSame('open', $alerts[0]['status']);
    $this->assertGreaterThan(0, (int) $alerts[0]['cleared_at']);
  }

}
