<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the wording shared by the admin screens.
 */
#[CoversClass(AdminFormatter::class)]
#[Group('commerce_payment_page_integrity')]
class AdminFormatterTest extends UnitTestCase {

  /**
   * Builds the formatter.
   */
  protected function formatter(): AdminFormatter {
    $dates = $this->createStub(DateFormatterInterface::class);
    $dates->method('formatInterval')->willReturnCallback(static fn (int $seconds): string => $seconds . ' sec');
    $formatter = new AdminFormatter($dates, $this->createStub(EntityTypeManagerInterface::class), $this->createStub(SensitivePageResolver::class));
    $formatter->setStringTranslation($this->getStringTranslationStub());
    return $formatter;
  }

  /**
   * Schedules read as a person would say them, in the largest whole unit.
   */
  public function testEvery(): void {
    $formatter = $this->formatter();
    $this->assertSame('Every hour', (string) $formatter->every(3600));
    $this->assertSame('Every 6 hours', (string) $formatter->every(21600));
    $this->assertSame('Every day', (string) $formatter->every(86400));
    $this->assertSame('Every week', (string) $formatter->every(604800));
    $this->assertSame('Every 2 weeks', (string) $formatter->every(1209600));
    $this->assertSame('Every 30 days', (string) $formatter->every(2592000));
    $this->assertSame('Every 90 sec', (string) $formatter->every(90));
  }

  /**
   * Every event type the module records has a label; others pass through.
   */
  public function testEventTypes(): void {
    $formatter = $this->formatter();
    $recorded = [
      'authorized',
      'rejected',
      'revoked',
      'added',
      'discovered',
      'content_changed',
      'script_removed',
      'baseline_accepted',
      'baseline_recorded',
      'mode_changed',
      'alert_raised',
      'alert_acknowledged',
      'alert_resolved',
      'alert_cleared',
      'settings_changed',
      'check_run',
      'evidence_exported',
    ];
    $labels = array_map(static fn (string $type): string => (string) $formatter->eventType($type), $recorded);
    $this->assertSame([], array_intersect($recorded, $labels), 'No machine name is shown as a label.');
    $this->assertCount(count($recorded), array_unique($labels), 'Labels are distinct.');
    $this->assertSame('Header baseline accepted', (string) $formatter->eventType('baseline_accepted'));
    $this->assertSame('something_new', (string) $formatter->eventType('something_new'));
  }

  /**
   * Every alert type the module raises has a label of its own.
   */
  public function testAlertTypes(): void {
    $formatter = $this->formatter();
    $raised = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      assert($file instanceof \SplFileInfo);
      preg_match_all("/->raise\\('([a-z_]+)'/", (string) file_get_contents($file->getPathname()), $matches);
      $raised = array_merge($raised, $matches[1]);
    }
    $raised = array_values(array_unique($raised));
    $this->assertGreaterThan(10, count($raised));
    foreach ($raised as $type) {
      $this->assertNotSame($type, (string) $formatter->alertType($type), $type . ' has a label.');
    }
  }

  /**
   * Identifiers are plain text marked left to right.
   */
  public function testCode(): void {
    $this->assertSame([
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#plain_text' => 'https://js.example.test/v3/?a=1',
      '#attributes' => ['dir' => 'ltr'],
    ], $this->formatter()->code('https://js.example.test/v3/?a=1'));
  }

  /**
   * A wide table becomes a named, focusable region.
   */
  public function testScrollable(): void {
    $table = ['#type' => 'table', '#caption' => 'Scripts', '#rows' => []];
    $shell = $this->formatter()->scrollable($table);
    $this->assertSame(['cppi-scroll-shell'], $shell['#attributes']['class']);
    $this->assertSame(['commerce_payment_page_integrity/admin'], $shell['#attached']['library']);
    $this->assertSame('container', $shell['region']['#type']);
    // The table keeps everything it had and takes the module's table class.
    $this->assertSame($table + ['#attributes' => ['class' => ['cppi-table']]], $shell['region']['table']);
    $this->assertSame([
      'class' => ['cppi-scroll'],
      'role' => 'region',
      'tabindex' => '0',
      'aria-label' => 'Scripts',
    ], $shell['region']['#attributes']);
  }

}
