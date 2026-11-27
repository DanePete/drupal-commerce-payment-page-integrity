<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Report;

/**
 * Thrown when a request to the violation endpoint is not a usable report.
 *
 * The exception code is the HTTP status to answer with.
 */
final class InvalidReportException extends \RuntimeException {}
