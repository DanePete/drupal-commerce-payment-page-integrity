<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

/**
 * Thrown when the scheduled check cannot or may not fetch a URL.
 */
final class FetchException extends \RuntimeException {}
