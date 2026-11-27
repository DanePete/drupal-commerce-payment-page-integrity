<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\History\EventLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The history is chained, so a changed or removed row is found.
 */
#[CoversClass(EventLog::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class EventLogTest extends IntegrityKernelTestBase {

  /**
   * Writes three rows and returns their IDs.
   *
   * @return list<int>
   *   The row IDs.
   */
  protected function rows(): array {
    $log = $this->container()->get(EventLog::class);
    return [
      $log->log('authorized', 'Script one was authorized.', ['uid' => 7, 'data' => ['account_name' => 'jane.admin']]),
      $log->log('authorized', 'Script two was authorized.', ['uid' => 7]),
      $log->log('rejected', 'Script three was rejected.', ['uid' => 8]),
    ];
  }

  /**
   * An untouched history verifies.
   */
  public function testIntactChain(): void {
    $this->rows();
    $result = $this->container()->get(EventLog::class)->verify();
    $this->assertTrue($result['intact']);
    $this->assertNull($result['first_broken']);
    $this->assertGreaterThanOrEqual(3, $result['rows']);
    $this->assertNotSame('', $result['head']);
  }

  /**
   * A row changed in the database breaks the chain at that row.
   */
  public function testChangedRow(): void {
    [, $second] = $this->rows();
    \Drupal::database()->update('cppi_event')->fields(['message' => 'Script two was never authorized.'])->condition('id', $second)->execute();
    $result = $this->container()->get(EventLog::class)->verify();
    $this->assertFalse($result['intact']);
    $this->assertSame($second, $result['first_broken']);
  }

  /**
   * A row removed from the middle breaks the chain after it.
   */
  public function testRemovedRow(): void {
    [, $second, $third] = $this->rows();
    \Drupal::database()->delete('cppi_event')->condition('id', $second)->execute();
    $result = $this->container()->get(EventLog::class)->verify();
    $this->assertFalse($result['intact']);
    $this->assertSame($third, $result['first_broken']);
  }

  /**
   * A row that was forged with the right shape but the wrong key is found.
   */
  public function testForgedRow(): void {
    $this->rows();
    \Drupal::database()->insert('cppi_event')->fields([
      'created' => \Drupal::time()->getCurrentTime(),
      'type' => 'authorized',
      'uid' => 1,
      'message' => 'A decision nobody made.',
      'data' => '{}',
      'prev' => '',
      'chain' => str_repeat('a', 64),
    ])->execute();
    $this->assertFalse($this->container()->get(EventLog::class)->verify()['intact']);
  }

}
