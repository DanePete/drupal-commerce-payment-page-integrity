<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the scheduled check against a real site, over real HTTP.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ScheduledCheckTest extends BrowserTestBase {

  use AssertMailTrait;
  use CheckoutSetupTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_example',
    'commerce_payment_page_integrity',
    'commerce_payment_page_integrity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpShop();
    PaymentGateway::create([
      'id' => 'onsite',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => 'made-up-key', 'payment_method_types' => ['credit_card']],
    ])->save();
    $this->config('commerce_payment_page_integrity.settings')
      ->set('monitor.base_url', $this->baseUrl . '/')
      ->set('alerts.emails', ['security@example.test'])
      ->save();
    $state = $this->container->get('state');
    $state->set('commerce_payment_page_integrity_test.libraries', ['authorized', 'external']);
    $state->set('commerce_payment_page_integrity_test.remote', [
      'https://cdn.example.test/pay/v1/pay.js' => [200, ['Content-Type' => 'text/javascript'], 'window.pay = {};'],
    ]);
  }

  /**
   * The check signs in, renders the payment pages, and finds what changed.
   */
  public function testScheduledCheck(): void {
    $check = $this->container->get(IntegrityCheck::class);
    $summary = $check->run('manual');
    $details = json_encode(array_column($this->container->get(PageRepository::class)->loadAll(), 'last_check_message', 'page_id'));
    $this->assertSame(3, $summary['checked'], $summary['message'] . ' ' . $details);
    $this->assertSame(0, $summary['failed'], $summary['message']);

    $pages = $this->container->get(PageRepository::class);
    foreach ([
      'checkout.default.order_information',
      'checkout.default.review',
      'route.entity.commerce_payment_method.add_form',
    ] as $page_id) {
      $state = $pages->load($page_id);
      $this->assertNotNull($state, $page_id);
      $this->assertSame(200, $state['last_check_http'], $page_id . ': ' . $state['last_check_message']);
    }
    $this->assertNull($pages->load('checkout.default.payment'), 'The step that processes payment is never requested.');

    $inventory = $this->container->get(ScriptInventory::class);
    $records = [];
    foreach ($inventory->list([], NULL) as $record) {
      $records[$record->identifier] = $record;
    }
    $this->assertArrayHasKey('core/misc/drupal.js', $records);
    $this->assertArrayHasKey($this->getModulePath('commerce_payment_page_integrity_test') . '/js/authorized.js', $records);
    $this->assertSame(Integrity::hash('window.pay = {};'), $records['https://cdn.example.test/pay/v1/pay.js']->currentHash, 'The external script was downloaded, through the fake remote.');
    $this->assertSame('probe', $records['https://cdn.example.test/pay/v1/pay.js']->discoveredVia);

    // The probe left nothing behind.
    $probe = $this->container->get(ProbeAccount::class)->load();
    $this->assertNotNull($probe);
    $this->assertSame([], \Drupal::entityQuery('commerce_order')->accessCheck(FALSE)->condition('uid', $probe->id())->execute());
    $this->assertSame([], $this->getMails(), 'The first inventory is a notice, not an email.');

    // Review everything and accept the baselines: the next run is clean.
    $reviewer = $this->drupalCreateUser();
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $reviewer);
    }
    foreach ($pages->loadAll() as $state) {
      $pages->setBaseline($state['page_id'], $state['label'], $state['last_headers'], $reviewer);
    }
    $start = hrtime(TRUE);
    $summary = $check->run('manual');
    $this->assertSame('ok', $summary['status'], $summary['message']);
    // How long a clean run takes, for the report's budgets: only when asked
    // for, because it describes a machine, not the code.
    $file = getenv('CPPI_BENCH');
    if (is_string($file) && $file !== '') {
      file_put_contents($file, json_encode([
        'check_pages' => $summary['checked'],
        'check_scripts' => count($inventory->list([], NULL)),
        'check_seconds' => round((hrtime(TRUE) - $start) / 1e9, 2),
      ], JSON_PRETTY_PRINT));
    }

    // Turning the policy on adds only this module's own headers, which are
    // checked on their own: the accepted baselines still hold.
    foreach (['report_only', 'enforce'] as $mode) {
      $this->config('commerce_payment_page_integrity.settings')->set('mode', $mode)->save();
      $summary = $check->run('manual');
      $details = json_encode(array_column($this->container->get(PageRepository::class)->loadAll(), 'last_check_message', 'page_id'));
      $this->assertSame('ok', $summary['status'], $mode . ': ' . $summary['message'] . ' ' . $details);
    }
    $this->assertSame([], $this->container->get(AlertManager::class)->list(['type' => 'header_changed'], NULL));

    // A new script appears on the payment pages.
    $this->container->get('state')->set('commerce_payment_page_integrity_test.libraries', [
      'authorized',
      'external',
      'unauthorized',
    ]);
    $summary = $check->run('manual');
    $this->assertSame('findings', $summary['status']);
    $alerts = $this->container->get(AlertManager::class)->list(['type' => 'unauthorized_script'], NULL);
    $this->assertCount(1, $alerts);
    $this->assertStringContainsString('unauthorized.js', $alerts[0]['summary']);
    $mails = $this->getMails();
    $this->assertNotEmpty($mails);
    $this->assertSame('security@example.test', $mails[0]['to']);
    $this->assertStringContainsString('unauthorized.js', (string) $mails[0]['subject']);
  }

  /**
   * The check renders the card form a gateway adds to the review step.
   *
   * Current gateways render their card form on the review step only when the
   * order has them selected, so a probe order without a gateway never sees
   * the page customers type their card into.
   */
  public function testPaymentFormRendered(): void {
    $flow = CheckoutFlow::load('default');
    $this->assertNotNull($flow);
    $plugin = $flow->getPlugin();
    $configuration = $plugin->getConfiguration();
    $pane = 'commerce_payment_page_integrity_test_gateway_review';
    $configuration['panes'][$pane] = ['step' => 'review', 'weight' => 20];
    $plugin->setConfiguration($configuration);
    $flow->save();
    $settings = $this->config('commerce_payment_page_integrity.settings');
    $settings->set('commerce.payment_panes', array_merge((array) $settings->get('commerce.payment_panes'), ['commerce_payment_page_integrity_test_gateway_review']))->save();
    $sdk = 'https://js.gateway.example.test/v1/sdk.js';
    $remote = (array) $this->container->get('state')->get('commerce_payment_page_integrity_test.remote', []);
    $remote[$sdk] = [200, ['Content-Type' => 'text/javascript'], 'window.gatewaySdk = {};'];
    $this->container->get('state')->set('commerce_payment_page_integrity_test.remote', $remote);

    // A test-mode gateway is selected on the probe order, so its form renders.
    $check = $this->container->get(IntegrityCheck::class);
    $summary = $check->run('manual');
    $this->assertNotSame('failed', $summary['status'], $summary['message']);
    $record = $this->container->get(ScriptInventory::class)->loadByKey(ObservedScript::keyFor(ScriptType::External, $sdk));
    $this->assertNotNull($record, 'The check saw the gateway SDK on the review step.');
    $this->assertSame('probe', $record->discoveredVia);
    $this->assertSame(Integrity::hash('window.gatewaySdk = {};'), $record->currentHash);
    $review = $this->container->get(PageRepository::class)->load('checkout.default.review');
    $this->assertNotNull($review);
    $this->assertNotSame('incomplete', $review['last_check_status'], $review['last_check_message']);

    // A live-mode gateway is not selected by default: the check says loudly
    // that it did not see that gateway's form, instead of reporting OK.
    $gateway = PaymentGateway::load('onsite');
    $this->assertNotNull($gateway);
    $gateway_configuration = $gateway->getPluginConfiguration();
    $gateway_configuration['mode'] = 'live';
    $gateway->setPluginConfiguration($gateway_configuration);
    $gateway->save();
    $summary = $check->run('manual');
    $this->assertNotSame('ok', $summary['status']);
    $review = $this->container->get(PageRepository::class)->load('checkout.default.review');
    $this->assertNotNull($review);
    $this->assertNotSame('ok', $review['last_check_status'], $review['last_check_message']);
    $this->assertStringContainsString('was not rendered', $review['last_check_message']);
    $this->assertStringContainsString('Card', $review['last_check_message']);
    $alerts = $this->container->get(AlertManager::class)->list(['type' => 'page_check_incomplete'], NULL);
    $this->assertNotEmpty($alerts, 'An incomplete check raises an alert.');
  }

  /**
   * Cron in a visitor's request never sends the check to the visitor's host.
   *
   * Automated cron runs the check at the end of whatever request comes along.
   * Without a configured storefront address and without trusted host
   * patterns, that request's Host header is the visitor's choice, and the
   * check would hand its probe credential to that host and fetch whatever
   * internal address it names.
   */
  public function testWebCronIgnoresTheHostHeader(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.base_url', '')->save();
    $state = $this->container->get('state');
    $state->delete('commerce_payment_page_integrity_test.requests');
    $response = $this->getHttpClient()->request('GET', $this->buildUrl('cron/' . $state->get('system.cron_key')), [
      'headers' => ['Host' => 'skimmer.example.test'],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(204, $response->getStatusCode(), 'The site ran cron for the request.');
    $state->resetCache();
    $last = $state->get(IntegrityCheck::STATE_LAST);
    $this->assertIsArray($last, 'Cron ran the check.');
    $requested = (array) $state->get('commerce_payment_page_integrity_test.requests', []);
    $this->assertSame([], preg_grep('#skimmer\.example\.test#', $requested), 'Nothing was requested from the host the visitor named.');
    $this->assertSame('failed', $last['status']);
    $this->assertStringContainsString('Set the storefront base URL', (string) $last['message']);
  }

  /**
   * The probe credential is worthless outside the check.
   */
  public function testProbeCredentialScope(): void {
    $order = $this->createCart($this->container->get(ProbeAccount::class)->ensure());
    $tokens = $this->container->get(ProbeToken::class);
    $review = Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'review'])->toString();
    $path = substr($review, strlen(base_path()) - 1);

    $client = $this->getHttpClient();
    $valid = $tokens->create($path);
    $response = $client->request('GET', $this->baseUrl . $path, [
      'headers' => ['Cookie' => ProbeToken::cookieName() . '=' . $valid],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), 'A fresh token opens the payment page it was made for.');
    $this->assertSame([], $response->getHeader('Set-Cookie'), 'The probe has no session.');

    $replay = $client->request('GET', $this->baseUrl . $path, [
      'headers' => ['Cookie' => ProbeToken::cookieName() . '=' . $valid],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(403, $replay->getStatusCode(), 'A replayed token is anonymous, and anonymous users cannot see this cart.');

    $forged = $client->request('GET', $this->baseUrl . $path, [
      'headers' => ['Cookie' => ProbeToken::cookieName() . '=v1.9999999999.AAAAAAAAAAAAAAAAAAAAAA.forged'],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(403, $forged->getStatusCode());

    $profile = Url::fromRoute('entity.user.edit_form', ['user' => $order->getCustomerId()])->toString();
    $profile_path = substr($profile, strlen(base_path()) - 1);
    $elsewhere = $client->request('GET', $this->baseUrl . $profile_path, [
      'headers' => ['Cookie' => $tokens->cookie($profile_path)],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(403, $elsewhere->getStatusCode(), 'A valid token is refused on a page that is not a payment page.');
  }

}
