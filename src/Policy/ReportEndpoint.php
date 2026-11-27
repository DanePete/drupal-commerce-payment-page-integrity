<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;

/**
 * Builds and verifies the signed violation report URL of each payment page.
 *
 * Signing the page ID into the path means a report is attributed to the page
 * whose policy produced it, and requests to made-up page IDs are refused
 * before their body is read. The signature is not a secret from visitors (it
 * is in every policy header); it only stops arbitrary values reaching the
 * parser and the database.
 */
class ReportEndpoint {

  /**
   * The Reporting API endpoint group name used in report-to.
   */
  public const string GROUP = 'commerce-payment-page-integrity';

  /**
   * The route that receives reports.
   */
  public const string ROUTE = 'commerce_payment_page_integrity.report';

  /**
   * Constructs a ReportEndpoint.
   *
   * @param \Drupal\Core\PrivateKey $privateKey
   *   The site private key.
   */
  public function __construct(
    protected PrivateKey $privateKey,
  ) {}

  /**
   * Returns the signature for a page ID.
   *
   * @param string $page_id
   *   The payment page ID.
   */
  public function signature(string $page_id): string {
    return substr(Crypt::hmacBase64('commerce_payment_page_integrity:report:' . $page_id, $this->privateKey->get() . Settings::getHashSalt()), 0, 32);
  }

  /**
   * Checks a signature in constant time.
   *
   * @param string $page_id
   *   The payment page ID from the path.
   * @param string $signature
   *   The signature from the path.
   */
  public function verify(string $page_id, string $signature): bool {
    return hash_equals($this->signature($page_id), $signature);
  }

  /**
   * Returns the absolute report URL for a page.
   *
   * @param string $page_id
   *   The payment page ID.
   */
  public function url(string $page_id): string {
    return Url::fromRoute(self::ROUTE, [
      'page_id' => $page_id,
      'signature' => $this->signature($page_id),
    ], ['absolute' => TRUE])->toString(TRUE)->getGeneratedUrl();
  }

}
