<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

/**
 * An HTTP response as the scheduled check received it.
 */
final class FetchResult {

  /**
   * Constructs a FetchResult.
   *
   * @param string $url
   *   The final URL, after any redirects that were followed.
   * @param int $status
   *   The HTTP status code.
   * @param array<string, list<string>> $headers
   *   Response headers, names lowercased, each with every value received.
   * @param string $body
   *   The response body, decoded.
   */
  public function __construct(
    public readonly string $url,
    public readonly int $status,
    public readonly array $headers,
    public readonly string $body,
  ) {}

}
