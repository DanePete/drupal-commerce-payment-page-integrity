<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\WaitTerminateTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Scripts in the AJAX responses a payment page receives.
 *
 * Drupal's AJAX code makes every script in inserted markup, and every
 * add_js command, a script of the page, which 'strict-dynamic' trusts. They
 * are inventoried in every mode, and withheld under enforce, however the
 * markup is written.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AjaxMarkupTest extends BrowserTestBase {

  use WaitTerminateTestTrait;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWaitForTerminate();
    $this->config('commerce_payment_page_integrity.settings')
      ->set('pages.routes', ['commerce_payment_page_integrity_test.pay'])
      ->set('inventory.observe_interval', 0)
      ->save();
  }

  /**
   * Requests the markup route as the payment page's AJAX does.
   *
   * @return list<array<string, mixed>>
   *   The AJAX commands.
   */
  protected function requestMarkup(): array {
    $referer = Url::fromRoute('commerce_payment_page_integrity_test.pay')->setAbsolute()->toString();
    $content = $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity_test.markup'), [], ['Referer' => $referer]);
    $this->assertSession()->statusCodeEquals(200);
    $commands = json_decode($content, TRUE);
    $this->assertIsArray($commands);
    return array_values($commands);
  }

  /**
   * Inventoried when the policy only reports; withheld under enforce.
   */
  public function testMarkupScripts(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'report_only')->save();
    $this->requestMarkup();

    $inventory = $this->container->get(ScriptInventory::class);
    $keys = static fn (array $records): array => array_map(static fn ($record): string => $record->key, $records);
    $recorded = $keys($inventory->list([], NULL));
    $this->assertContains(ObservedScript::keyFor(ScriptType::Inline, Integrity::hash('window.cppiMarkupInline = 1;')), $recorded, 'An inline script in the markup is inventoried.');
    $this->assertContains(ObservedScript::keyFor(ScriptType::External, 'https://evil.example.test/svg-breakout.js'), $recorded, 'A script after the SVG was left is inventoried by its src.');
    $this->assertContains(ObservedScript::keyFor(ScriptType::External, 'https://evil.example.test/add-js.js'), $recorded, 'An add_js script is inventoried.');
    $this->assertNotEmpty($this->container->get(AlertManager::class)->list(['type' => 'unparsed_script'], NULL), 'The script the parser could not place raised an alert.');

    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $sent = json_encode($this->requestMarkup());
    $this->assertIsString($sent);
    $this->assertStringNotContainsString('cppiMarkupInline', $sent);
    $this->assertStringNotContainsString('cppiMarkupNoscript', $sent, 'The script hidden after a noscript was withheld.');
    $this->assertStringNotContainsString('svg-breakout.js', $sent);
    $this->assertStringNotContainsString('add-js.js', $sent, 'The add_js command lost its unauthorized script.');
  }

}
