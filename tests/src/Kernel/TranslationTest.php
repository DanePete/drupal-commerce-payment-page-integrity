<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Commerce\CheckoutPageProvider;
use Drupal\commerce_payment_page_integrity\Export\EvidenceExporter;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// cspell:ignore autorisiertes einem erschien gesehen Kasse Kundenbesuch
// cspell:ignore Nicht Skript wurde zuerst
/**
 * Alerts and history are stored in English and shown in any language.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class TranslationTest extends IntegrityKernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'filter',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
    'language',
    'locale',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['language', 'locale']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    // A made-up translation of two of the module's messages.
    $storage = $this->container()->get('locale.storage');
    foreach ([
      'Unauthorized script @script appeared on @page.' => 'Nicht autorisiertes Skript @script erschien auf @page.',
      'Script @script was first seen on @page in a customer page view.' => 'Skript @script wurde zuerst auf @page bei einem Kundenbesuch gesehen.',
      '@flow checkout: @step' => 'Kasse @flow: @step',
    ] as $source => $translation) {
      $string = $storage->createString(['source' => $source, 'context' => ''])->save();
      $storage->createTranslation(['lid' => $string->getId(), 'language' => 'de', 'translation' => $translation])->save();
    }
  }

  /**
   * The same alert reads in English as evidence and in German on screen.
   */
  public function testAlertInTwoLanguages(): void {
    $this->container()->get('state')->set(ScriptInventory::REVIEWED_STATE, TRUE);
    $this->container()->get(ScriptInventory::class)->recordObservation($this->page(), [
      new ObservedScript(ScriptType::External, 'https://tags.example.test/t.js'),
    ], 'live');

    $alert = $this->container()->get(AlertManager::class)->list(['type' => 'unauthorized_script'], NULL)[0];
    $english = 'Unauthorized script https://tags.example.test/t.js appeared on Default checkout: Review.';
    $this->assertSame($english, $alert['summary'], 'The stored evidence is English.');
    $this->assertSame('Nicht autorisiertes Skript https://tags.example.test/t.js erschien auf Default checkout: Review.', StoredMessage::text($alert['summary_template'], $alert['summary'], ['langcode' => 'de']));
    $this->assertSame($english, StoredMessage::text($alert['summary_template'], $alert['summary'], ['langcode' => 'en']));

    $events = $this->container()->get(EventLog::class)->load(['type' => 'discovered'], 10);
    $this->assertSame('Skript https://tags.example.test/t.js wurde zuerst auf Default checkout: Review bei einem Kundenbesuch gesehen.', StoredMessage::text($events[0]['message_template'], $events[0]['message'], ['langcode' => 'de']));

    // Exports stay in the language the evidence was recorded in.
    $rows = iterator_to_array($this->container()->get(EvidenceExporter::class)->rows('alerts'), FALSE);
    $this->assertContains($english, array_column($rows, 'summary'));

    // Alert emails go out in the site's default language.
    $provider = $this->container()->get(CheckoutPageProvider::class);
    $flow = CheckoutFlow::load('default');
    $this->assertNotNull($flow);
    $this->assertSame('Default checkout: Review', $provider->checkoutPages($flow)['review']->label);
    $this->config('system.site')->set('default_langcode', 'de')->save();
    $this->container()->get('language_manager')->reset();
    // What core's language request subscriber does at the start of a request.
    $this->container()->get('string_translation')->setDefaultLangcode('de');
    // Page labels follow the language too, though the English ones were
    // built and cached first.
    $this->assertSame('Kasse Default: Review', $provider->checkoutPages($flow)['review']->label);
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.emails', ['security@example.test'])->save();
    $this->container()->get(ScriptInventory::class)->recordObservation($this->page(), [
      new ObservedScript(ScriptType::External, 'https://ads.example.test/a.js'),
    ], 'live');
    $mails = $this->getMails(['to' => 'security@example.test']);
    $this->assertNotEmpty($mails);
    $last = end($mails);
    $this->assertStringContainsString('Nicht autorisiertes Skript https://ads.example.test/a.js erschien auf', (string) $last['subject']);
    $this->assertStringContainsString('Nicht autorisiertes Skript https://ads.example.test/a.js erschien auf', (string) $last['body']);
  }

}
