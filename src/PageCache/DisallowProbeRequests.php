<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\PageCache;

use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps scheduled check requests out of the anonymous page cache.
 *
 * A probe request carries a credential but no session cookie, so without
 * this policy the page cache would treat it as anonymous: it could be served
 * a cached page instead of the real one, or store the probe's page.
 */
class DisallowProbeRequests implements RequestPolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Request $request) {
    return ProbeToken::fromRequest($request) !== NULL ? static::DENY : NULL;
  }

}
