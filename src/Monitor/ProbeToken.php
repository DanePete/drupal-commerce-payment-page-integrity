<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Signs and verifies the one-time credential of a scheduled check request.
 *
 * The scheduled check requests payment pages over HTTP, as a browser would,
 * signed in as the dedicated probe account. Rather than a password or a
 * session, each request carries a token that is bound to one path, expires
 * within minutes, can be used once, and is signed with the site's private
 * key, so it is worthless to anyone who sees it.
 */
class ProbeToken {

  /**
   * Returns the name of the cookie carrying the token on this site.
   *
   * Derived from the site's hash salt, so it differs from site to site and
   * names nothing: anything between the check and the site that wants to
   * serve the check a clean page has no fixed, documented marker to key on.
   */
  public static function cookieName(): string {
    return 'p' . substr(hash('sha256', 'commerce_payment_page_integrity:probe-cookie' . Settings::getHashSalt()), 0, 15);
  }

  /**
   * Returns the token a request carries, if any.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  public static function fromRequest(Request $request): ?string {
    $token = $request->cookies->get(self::cookieName());
    return is_string($token) && $token !== '' ? $token : NULL;
  }

  /**
   * Builds the Cookie header value carrying a fresh token for one path.
   *
   * @param string $path
   *   The path below the site's base path.
   */
  public function cookie(string $path): string {
    return self::cookieName() . '=' . $this->create($path);
  }

  /**
   * Seconds a token stays valid.
   */
  public const int TTL = 300;

  /**
   * Key-value collection remembering spent tokens until they expire.
   */
  public const string COLLECTION = 'commerce_payment_page_integrity.probe_tokens';

  /**
   * Constructs a ProbeToken.
   *
   * @param \Drupal\Core\PrivateKey $privateKey
   *   The site private key.
   * @param \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface $keyValueExpirable
   *   The expirable key-value factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected PrivateKey $privateKey,
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
    protected TimeInterface $time,
  ) {}

  /**
   * Creates a token for one request path.
   *
   * @param string $path
   *   The path below the site's base path, as Request::getPathInfo() will
   *   report it, for example "/checkout/12/review".
   */
  public function create(string $path): string {
    $expires = $this->time->getCurrentTime() + self::TTL;
    $id = Crypt::randomBytesBase64(16);
    return 'v1.' . $expires . '.' . $id . '.' . $this->sign($expires, $id, $path);
  }

  /**
   * Verifies a token for a path and spends it.
   *
   * @param string $token
   *   The header value.
   * @param string $path
   *   The request path.
   */
  public function verify(string $token, string $path): bool {
    $parts = explode('.', $token);
    if (count($parts) !== 4 || $parts[0] !== 'v1' || !ctype_digit($parts[1]) || !preg_match('/^[A-Za-z0-9_-]{22}$/', $parts[2])) {
      return FALSE;
    }
    [, $expires, $id, $signature] = $parts;
    $expires = (int) $expires;
    $now = $this->time->getCurrentTime();
    if ($expires < $now || $expires > $now + self::TTL) {
      return FALSE;
    }
    if (!hash_equals($this->sign($expires, $id, $path), $signature)) {
      return FALSE;
    }
    // Spend it; a second use within its lifetime is a replay.
    return $this->keyValueExpirable->get(self::COLLECTION)->setWithExpireIfNotExists($id, $expires, self::TTL + 60);
  }

  /**
   * Computes the signature.
   *
   * @param int $expires
   *   The expiry time.
   * @param string $id
   *   The token ID.
   * @param string $path
   *   The path.
   */
  protected function sign(int $expires, string $id, string $path): string {
    return Crypt::hmacBase64('commerce_payment_page_integrity:probe|v1|' . $expires . '|' . $id . '|' . $path, $this->privateKey->get() . Settings::getHashSalt());
  }

}
