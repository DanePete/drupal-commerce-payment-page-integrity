<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

/**
 * The content changed between the review and the decision.
 *
 * An authorization covers the exact content the reviewer looked at; when a
 * newer version arrived in the meantime, the decision is refused rather
 * than applied to content nobody reviewed.
 */
class ContentChangedException extends \RuntimeException {
}
