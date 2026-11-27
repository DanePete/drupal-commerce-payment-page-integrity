<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests storing messages as English evidence that can be shown translated.
 */
#[CoversClass(StoredMessage::class)]
#[Group('commerce_payment_page_integrity')]
class StoredMessageTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * The English text is the plain text the arguments held, never markup.
   */
  public function testEnglish(): void {
    $message = new TranslatableMarkup('Unauthorized script @script appeared on %page.', [
      '@script' => 'https://evil.example.test/<img src=x>?a=1&b=2',
      '%page' => 'Review',
    ]);
    $this->assertSame('Unauthorized script https://evil.example.test/<img src=x>?a=1&b=2 appeared on Review.', StoredMessage::english($message));
    $this->assertSame('as it is', StoredMessage::english('as it is'));
    $this->assertSame('New scripts: 2. No changes.', StoredMessage::english([
      new TranslatableMarkup('New scripts: @count.', ['@count' => 2]),
      new TranslatableMarkup('No changes.'),
    ]));
    $one = new PluralTranslatableMarkup(1, '1 script changed.', '@count scripts changed.');
    $many = new PluralTranslatableMarkup(3, '1 script changed.', '@count scripts changed.');
    $this->assertSame('1 script changed.', StoredMessage::english($one));
    $this->assertSame('3 scripts changed.', StoredMessage::english($many));
  }

  /**
   * What is encoded comes back as the same template and arguments.
   */
  public function testRoundTrip(): void {
    $this->assertNull(StoredMessage::encode('a plain string'), 'Nothing translatable, nothing encoded.');
    $message = new TranslatableMarkup('Script @script was first seen on @page.', [
      '@script' => 'core/misc/drupal.js',
      '@page' => 'Review',
    ]);
    $parts = StoredMessage::parts(StoredMessage::encode($message), 'fallback', ['langcode' => 'de']);
    $this->assertCount(1, $parts);
    $this->assertInstanceOf(TranslatableMarkup::class, $parts[0]);
    $this->assertSame('Script @script was first seen on @page.', $parts[0]->getUntranslatedString());
    $this->assertSame(['@script' => 'core/misc/drupal.js', '@page' => 'Review'], $parts[0]->getArguments());
    $this->assertSame('de', $parts[0]->getOption('langcode'));
    $this->assertSame('Script core/misc/drupal.js was first seen on Review.', StoredMessage::text(StoredMessage::encode($message), 'fallback'));

    $plural = new PluralTranslatableMarkup(3, '1 script changed.', '@count scripts changed.', ['@page' => 'Review']);
    $parts = StoredMessage::parts(StoredMessage::encode([$plural, 'from a person']), 'fallback');
    $this->assertInstanceOf(PluralTranslatableMarkup::class, $parts[0]);
    $this->assertSame('from a person', $parts[1]);
    $this->assertSame('3 scripts changed. from a person', StoredMessage::text(StoredMessage::encode([
      $plural,
      'from a person',
    ]), 'fallback'));
  }

  /**
   * A stored row is data: anything unexpected in it falls back to English.
   */
  public function testHostileRows(): void {
    $this->assertSame(['English'], StoredMessage::parts(NULL, 'English'));
    $this->assertSame(['English'], StoredMessage::parts('', 'English'));
    $this->assertSame(['English'], StoredMessage::parts('{not json', 'English'));
    $this->assertSame(['English'], StoredMessage::parts('[{"x": 1}]', 'English'));
    // Only @ and % placeholders survive, so a stored row cannot turn an
    // argument into a link with ":" or drop in raw markup with "!".
    $parts = StoredMessage::parts('[{"t": "A @a :u !r", "a": {"@a": "<b>x</b>", ":u": "javascript:alert(1)", "!r": "<script>"}}]', 'English');
    $this->assertInstanceOf(TranslatableMarkup::class, $parts[0]);
    $this->assertSame(['@a' => '<b>x</b>'], $parts[0]->getArguments());
    $this->assertSame('A &lt;b&gt;x&lt;/b&gt; :u !r', (string) $parts[0]);
    $build = StoredMessage::build('[{"t": "A @a", "a": {"@a": "<b>x</b>"}}, {"s": "<i>person</i>"}]', 'English');
    $this->assertSame('A &lt;b&gt;x&lt;/b&gt;', (string) $build[0]['#markup']);
    $this->assertSame('<i>person</i>', $build[1]['#plain_text'], 'Plain strings are left for the renderer to escape.');
    $this->assertSame(' ', $build[1]['#prefix']);
  }

}
