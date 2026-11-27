<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

/**
 * Everything one payment page policy is built from.
 *
 * Gathered from configuration, the authorized inventory and the request by
 * PaymentPagePolicy, so that PolicyBuilder stays a pure function that unit
 * tests can drive directly.
 */
final class PolicyInputs {

  /**
   * Constructs PolicyInputs.
   *
   * @param bool $reportOnly
   *   Whether the primary policy is report-only.
   * @param string $nonce
   *   The per-response nonce given to authorized script elements.
   * @param list<string> $inlineHashes
   *   SRI-format hashes of authorized inline scripts.
   * @param list<string> $externalSources
   *   CSP source expressions for authorized external scripts.
   * @param bool $strictDynamic
   *   Whether authorized scripts may load further scripts ('strict-dynamic').
   * @param bool $monitorDescendants
   *   Whether to send the companion report-only allowlist policy when
   *   'strict-dynamic' is in use.
   * @param bool $allowUnsafeEval
   *   Whether to allow eval() and friends.
   * @param string|null $reportUri
   *   The violation endpoint, or NULL when this response asks for no reports.
   * @param string|null $reportToGroup
   *   The Reporting API endpoint group, or NULL to send report-uri only.
   * @param array<string, list<string>> $additionalDirectives
   *   Further directives configured by the merchant, keyed by name.
   * @param list<string> $localSources
   *   CSP source expressions for authorized local files: their directories,
   *   or the files themselves where the directory takes uploads.
   */
  public function __construct(
    public readonly bool $reportOnly,
    public readonly string $nonce,
    public readonly array $inlineHashes = [],
    public readonly array $externalSources = [],
    public readonly bool $strictDynamic = TRUE,
    public readonly bool $monitorDescendants = TRUE,
    public readonly bool $allowUnsafeEval = FALSE,
    public readonly ?string $reportUri = NULL,
    public readonly ?string $reportToGroup = NULL,
    public readonly array $additionalDirectives = [],
    public readonly array $localSources = [],
  ) {}

}
