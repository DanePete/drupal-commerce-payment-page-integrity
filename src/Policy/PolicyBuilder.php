<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

/**
 * Builds payment page Content-Security-Policies from the authorized inventory.
 *
 * Authorization is carried by the nonce: only script elements for authorized
 * inventory items receive it, so anything else is blocked (enforce) or
 * reported (report-only). Inline scripts are authorized by their hash, which
 * also pins their content. With 'strict-dynamic', scripts an authorized script
 * inserts at run time are trusted too (Drupal's AJAX and most payment SDKs
 * need that); the companion report-only policy then reports any of those that
 * come from an origin the inventory has not authorized, so they are not
 * invisible.
 *
 * @see https://www.w3.org/TR/CSP3/#strict-dynamic-usage
 */
final class PolicyBuilder {

  /**
   * Directives a merchant may add to the payment page policy.
   *
   * Script directives are deliberately absent: those are built from the
   * inventory and must not be loosened by hand.
   */
  public const array ADDITIONAL_DIRECTIVES = [
    'child-src',
    'connect-src',
    'default-src',
    'font-src',
    'form-action',
    'frame-ancestors',
    'frame-src',
    'img-src',
    'manifest-src',
    'media-src',
    'style-src',
    'worker-src',
  ];

  /**
   * Builds the primary policy and, when applicable, its companion.
   *
   * @param \Drupal\commerce_payment_page_integrity\Policy\PolicyInputs $inputs
   *   The inputs.
   *
   * @return array{primary: \Drupal\commerce_payment_page_integrity\Policy\Policy, companion: \Drupal\commerce_payment_page_integrity\Policy\Policy|null}
   *   The policies.
   */
  public function build(PolicyInputs $inputs): array {
    $primary = new Policy($inputs->reportOnly);
    $primary->set('script-src', $this->scriptSources($inputs, $inputs->strictDynamic));
    $primary->set('object-src', ["'none'"]);
    $primary->set('base-uri', ["'self'"]);
    foreach ($inputs->additionalDirectives as $name => $sources) {
      if (in_array($name, self::ADDITIONAL_DIRECTIVES, TRUE) && $sources) {
        $primary->set($name, $sources);
      }
    }
    $this->addReporting($primary, $inputs);

    $companion = NULL;
    if ($inputs->strictDynamic && $inputs->monitorDescendants && $inputs->reportUri !== NULL) {
      $companion = new Policy(TRUE);
      $companion->set('script-src', $this->scriptSources($inputs, FALSE));
      $this->addReporting($companion, $inputs);
    }

    return ['primary' => $primary, 'companion' => $companion];
  }

  /**
   * Returns the script-src source list.
   *
   * @param \Drupal\commerce_payment_page_integrity\Policy\PolicyInputs $inputs
   *   The inputs.
   * @param bool $strict_dynamic
   *   Whether to include 'strict-dynamic'.
   *
   * @return list<string>
   *   The sources.
   */
  public function scriptSources(PolicyInputs $inputs, bool $strict_dynamic): array {
    $sources = ["'nonce-" . $inputs->nonce . "'"];
    if ($strict_dynamic) {
      $sources[] = "'strict-dynamic'";
    }
    foreach ($inputs->inlineHashes as $hash) {
      $sources[] = "'" . $hash . "'";
    }
    // Browsers that implement 'strict-dynamic' ignore host sources; they are
    // listed for the rest, and are what the allowlist policy actually uses.
    // Not 'self', which would allow any script on this site, including one
    // uploaded to the public files directory: the directories of authorized
    // local files instead, and uploaded files one by one.
    foreach ($inputs->localSources as $source) {
      $sources[] = $source;
    }
    foreach ($inputs->externalSources as $source) {
      $sources[] = $source;
    }
    if ($inputs->allowUnsafeEval) {
      $sources[] = "'unsafe-eval'";
    }
    // The first 40 characters of a blocked inline script tell the reviewer
    // what it was. Samples are redacted before they are stored.
    $sources[] = "'report-sample'";
    return $sources;
  }

  /**
   * Checks a source expression a merchant typed for an additional directive.
   *
   * Accepts keyword, scheme and host sources (CSP3 section 2.3.1). Nonces and
   * hashes are refused: they only make sense per response.
   *
   * @param string $source
   *   The source expression.
   */
  public static function isValidSource(string $source): bool {
    $keyword = "'(?:self|none|unsafe-inline|unsafe-eval|wasm-unsafe-eval|unsafe-hashes|report-sample)'";
    $scheme = '[a-z][a-z0-9+.\-]*:';
    $host = '(?:[a-z][a-z0-9+.\-]*://)?(?:\*|(?:\*\.)?[a-z0-9\-]+(?:\.[a-z0-9\-]+)*)(?::(?:[0-9]{1,5}|\*))?(?:/[^\s;,\']*)?';
    return (bool) preg_match('~^(?:' . $keyword . '|' . $scheme . '|' . $host . ')$~i', $source);
  }

  /**
   * Adds the reporting directives.
   *
   * @param \Drupal\commerce_payment_page_integrity\Policy\Policy $policy
   *   The policy.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PolicyInputs $inputs
   *   The inputs.
   */
  private function addReporting(Policy $policy, PolicyInputs $inputs): void {
    if ($inputs->reportUri === NULL) {
      return;
    }
    // report-uri is deprecated but is still the only mechanism some browsers
    // implement; browsers that support report-to ignore it when both exist.
    $policy->set('report-uri', [$inputs->reportUri]);
    if ($inputs->reportToGroup !== NULL) {
      $policy->set('report-to', [$inputs->reportToGroup]);
    }
  }

}
