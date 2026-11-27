<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\MemoryStorage;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the one-time credential of the scheduled check.
 */
#[CoversClass(ProbeToken::class)]
#[Group('commerce_payment_page_integrity')]
class ProbeTokenTest extends UnitTestCase {

  /**
   * The current time.
   */
  protected int $now = 1795000000;

  /**
   * Builds the service with a fixed key and clock.
   *
   * @param string $private_key
   *   The private key.
   */
  protected function token(string $private_key = 'made-up-private-key'): ProbeToken {
    new Settings(['hash_salt' => 'made-up-salt']);
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturn($private_key);
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $store = new class('probe') extends MemoryStorage {

      /**
       * Expirable values with their expiry.
       *
       * @var array<string, mixed>
       */
      protected array $expiring = [];

      /**
       * Mimics the expirable store's atomic set-if-absent.
       */
      public function setWithExpireIfNotExists(string $key, mixed $value, int $expire): bool {
        if (array_key_exists($key, $this->expiring)) {
          return FALSE;
        }
        $this->expiring[$key] = $value;
        return TRUE;
      }

    };
    $factory = $this->createStub(KeyValueExpirableFactoryInterface::class);
    $factory->method('get')->willReturn($store);
    return new ProbeToken(new PrivateKey($state), $factory, $time);
  }

  /**
   * A token verifies once, for its own path only.
   */
  public function testRoundTrip(): void {
    $service = $this->token();
    $token = $service->create('/checkout/12/review');
    $this->assertMatchesRegularExpression('/^v1\.\d+\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]+$/', $token);
    $this->assertFalse($service->verify($token, '/checkout/12/order_information'), 'A token is bound to one path.');
    $this->assertTrue($service->verify($token, '/checkout/12/review'));
    $this->assertFalse($service->verify($token, '/checkout/12/review'), 'A token can only be used once.');
  }

  /**
   * Expired, future-dated, tampered and malformed tokens fail.
   */
  public function testRejections(): void {
    $service = $this->token();
    $token = $service->create('/checkout/1/review');

    $this->now += ProbeToken::TTL + 1;
    $this->assertFalse($service->verify($token, '/checkout/1/review'), 'Expired.');
    $this->now -= ProbeToken::TTL + 1;

    [$version, $expires, $id, $signature] = explode('.', $token);
    $this->assertFalse($service->verify(implode('.', [$version, (string) ((int) $expires + 3600), $id, $signature]), '/checkout/1/review'), 'A forged expiry breaks the signature or exceeds the lifetime.');
    $this->assertFalse($service->verify(implode('.', [$version, $expires, $id, strrev($signature)]), '/checkout/1/review'), 'Tampered signature.');
    $this->assertFalse($this->token('another-site-key')->verify($token, '/checkout/1/review'), 'Another site cannot verify it.');
    foreach ([
      '',
      'v1',
      'v2.' . $expires . '.' . $id . '.' . $signature,
      'v1.abc.' . $id . '.' . $signature,
      'v1.' . $expires . '.short.' . $signature,
      $token . '.extra',
    ] as $malformed) {
      $this->assertFalse($service->verify($malformed, '/checkout/1/review'), 'Malformed: ' . $malformed);
    }
    // The genuine token still works afterwards: failed attempts spend nothing.
    $this->assertTrue($service->verify($token, '/checkout/1/review'));
  }

}
