<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the policy in a real browser.
 *
 * What runs, what is blocked, what is reported, and that checkout still
 * works.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class EnforcementTest extends WebDriverTestBase {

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
   * Waits until a condition on the site's state holds.
   *
   * The browser delivers violation reports and the site inventories pages
   * after responding, both asynchronously, so tests wait on the result
   * rather than for a fixed time.
   *
   * @param callable(): bool $condition
   *   The condition.
   * @param string $message
   *   The failure message.
   */
  protected function waitForServer(callable $condition, string $message): void {
    $deadline = microtime(TRUE) + 15;
    while (!$condition()) {
      if (microtime(TRUE) > $deadline) {
        $this->fail($message);
      }
      usleep(100000);
    }
  }

  /**
   * Counts stored violation reports matching a blocked URL fragment.
   *
   * @param string $fragment
   *   Part of the blocked URL.
   * @param string $disposition
   *   Either "enforce" or "report".
   */
  protected function violations(string $fragment, string $disposition): int {
    return (int) Query::run(\Drupal::database()->select('cppi_violation', 'v')
      ->condition('blocked', '%' . \Drupal::database()->escapeLike($fragment) . '%', 'LIKE')
      ->condition('disposition', $disposition)
      ->countQuery()
      )
      ->fetchField();
  }

  /**
   * Authorized scripts run, the stand-in skimmer does not, AJAX works.
   */
  public function testEnforcement(): void {
    $this->setUpShop();
    PaymentGateway::create([
      'id' => 'onsite',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => 'made-up-key', 'payment_method_types' => ['credit_card']],
      'weight' => 0,
    ])->save();
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
    $state = $this->container->get('state');
    $state->set('commerce_payment_page_integrity_test.libraries', ['authorized', 'unauthorized']);
    $state->set('commerce_payment_page_integrity_test.inline', 'window.cppiInlineRan = true;');
    $customer = $this->drupalCreateUser(['access checkout', 'manage own commerce_payment_method']);
    $this->drupalLogin($customer);
    $order = $this->createCart($customer);
    $information = Url::fromRoute('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => 'order_information',
    ]);

    // Inventory the page, including what the payment method AJAX adds.
    $this->drupalGet($information);
    $this->assertSession()->waitForElementVisible('css', 'input[name="payment_information[payment_method]"][value="manual"]');
    $this->getSession()->getPage()->selectFieldOption('payment_information[payment_method]', 'manual');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $inventory = $this->container->get(ScriptInventory::class);
    $this->waitForServer(fn (): bool => count($inventory->list([], NULL)) > 5, 'The page was inventoried.');
    foreach ($inventory->list([], NULL) as $record) {
      if (!str_ends_with($record->identifier, 'js/unauthorized.js')) {
        $inventory->authorize($record->id, 'Part of the made-up checkout.', $customer);
      }
    }

    // Enforce.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($information);
    $this->assertJsCondition('window.cppiAuthorizedRan === true && document.readyState === "complete"');
    $this->assertJsCondition('window.cppiInlineRan === true', 10000, 'The authorized inline script ran.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiUnauthorizedRan === "undefined"'), 'The unauthorized script was blocked.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof Drupal !== "undefined" && typeof Drupal.behaviors.commercePaymentPageIntegrityTestAuthorized === "object"'));
    $this->waitForServer(fn (): bool => $this->violations('js/unauthorized.js', 'enforce') > 0, 'The browser reported the blocked script.');

    // Checkout's AJAX still works under the enforced policy: the card form
    // goes away and comes back.
    $card_number = '[name="payment_information[add_payment_method][payment_details][number]"]';
    $this->assertSession()->elementExists('css', $card_number);
    $this->getSession()->getPage()->selectFieldOption('payment_information[payment_method]', 'manual');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', $card_number));
    $this->getSession()->getPage()->selectFieldOption('payment_information[payment_method]', 'new--credit_card--onsite');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', $card_number), 'The card form arrived by AJAX.');
    $this->assertSame(0, (int) Query::run(\Drupal::database()->select('cppi_violation', 'v')->condition('blocked', '%core/%', 'LIKE')->countQuery())->fetchField(), 'No core script was blocked.');

    // Report-only: the script runs, and is reported.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'report_only')->save();
    $this->drupalGet($information);
    $this->assertJsCondition('window.cppiUnauthorizedRan === true', 10000, 'Report-only lets the script run.');
    $this->waitForServer(fn (): bool => $this->violations('js/unauthorized.js', 'report') > 0, 'The browser reported the script it ran.');

    // A file modified on the server after it was authorized does not run,
    // even when the site keeps serving changed files: its integrity value is
    // the authorized one, and the browser refuses bytes that do not match.
    $this->config('commerce_payment_page_integrity.settings')
      ->set('mode', 'enforce')
      ->set('policy.changed_script_action', 'allow')
      ->save();
    $record = $inventory->loadByKey(ObservedScript::keyFor(ScriptType::File, $this->getModulePath('commerce_payment_page_integrity_test') . '/js/authorized.js'));
    $this->assertNotNull($record);
    \Drupal::database()->update('cppi_script')->fields(['authorized_hash' => 'sha384-' . str_repeat('A', 64)])->condition('id', $record->id)->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags([ScriptInventory::CACHE_TAG]);
    $this->drupalGet($information);
    $this->assertJsCondition('document.readyState === "complete"');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiAuthorizedRan === "undefined"'), 'The browser refused the modified file.');
  }

}
