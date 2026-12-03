<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * AJAX responses to a payment page never carry unauthorized scripts.
 *
 * Scripts an AJAX response adds are inserted by Drupal's JavaScript, which
 * the browser trusts under 'strict-dynamic', so the server must leave them
 * out: both for the payment page's own AJAX and for AJAX the page requests
 * from other routes, such as a terms dialog.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AjaxWithholdingTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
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
   * @param callable(): bool $condition
   *   The condition.
   * @param string $message
   *   The failure message.
   */
  protected function waitForServer(callable $condition, string $message): void {
    $deadline = microtime(TRUE) + 30;
    while (!$condition()) {
      if (microtime(TRUE) > $deadline) {
        $this->fail($message);
      }
      usleep(100000);
    }
  }

  /**
   * Withheld from the page's own AJAX and from a dialog on another route.
   */
  public function testWithholding(): void {
    $this->config('commerce_payment_page_integrity.settings')
      ->set('pages.routes', ['commerce_payment_page_integrity_test.pay'])
      ->set('inventory.observe_interval', 0)
      ->save();
    $page = Url::fromRoute('commerce_payment_page_integrity_test.pay');

    // Inventory the page and authorize what it loads.
    $this->drupalGet($page);
    $inventory = $this->container->get(ScriptInventory::class);
    $this->waitForServer(fn (): bool => count($inventory->list([], NULL)) > 3, 'The page was inventoried.');
    $reviewer = $this->drupalCreateUser();
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up payment page.', $reviewer);
    }

    // Without a policy, a script written into the markup an AJAX response
    // inserts runs: Drupal's AJAX code makes it a script element.
    $this->drupalGet($page);
    $this->assertJsCondition('window.cppiAuthorizedRan === true && document.readyState === "complete"', 10000);
    $this->getSession()->getPage()->pressButton('Refresh');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $this->assertJsCondition('window.cppiAjaxMarkupRan === true', 10000);
    // The browser runs the scripts a parser can be made to miss, and one
    // from an add_js command of the callback's own.
    $this->assertJsCondition('window.cppiCommentRan === true', 10000);
    $this->assertJsCondition('window.cppiSvgStyleRan === true', 10000);
    $this->assertJsCondition('window.cppiSvgRan === true', 10000);
    $this->assertJsCondition('window.cppiAddJsRan === true', 10000);

    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($page);
    $this->assertJsCondition('window.cppiAuthorizedRan === true && document.readyState === "complete"', 10000);
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiAjaxMarkupRan === "undefined"'), 'A fresh page.');

    // The page's own AJAX rebuild.
    $this->getSession()->getPage()->pressButton('Refresh');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $this->assertTrue($this->assertSession()->waitForText('refreshed'), 'The AJAX rebuild answered.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiAjaxUnauthorizedRan === "undefined"'), 'The library the AJAX response attached was withheld.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiAjaxMarkupRan === "undefined"'), 'The script in the inserted markup was withheld.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiCommentRan === "undefined"'), 'The script after an empty comment was withheld.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiSvgStyleRan === "undefined"'), 'The script in an SVG style element was withheld.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiSvgRan === "undefined"'), 'The script after the SVG was left was withheld.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiAddJsRan === "undefined"'), 'The add_js script was withheld.');

    // AJAX from the payment page to a route that is not a payment page.
    $this->getSession()->getPage()->clickLink('Terms');
    $this->assertSession()->assertWaitOnAjaxRequest(30000);
    $this->assertTrue($this->assertSession()->waitForText('terms'), 'The dialog answered.');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiDialogUnauthorizedRan === "undefined"'), 'The library of the dialog from another route was withheld.');

    // Both refusals are recorded.
    $alerts = $this->container->get(AlertManager::class);
    $this->waitForServer(function () use ($alerts): bool {
      $summaries = implode("\n", array_column($alerts->list(['type' => 'refused_script'], NULL), 'summary'));
      return str_contains($summaries, 'ajax-unauthorized.js') && str_contains($summaries, 'dialog-unauthorized.js');
    }, 'Both withheld scripts raised an alert.');
  }

}
