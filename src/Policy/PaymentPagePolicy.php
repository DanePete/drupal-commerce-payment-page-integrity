<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

use Drupal\commerce_payment_page_integrity\Authentication\ProbeAuthenticationProvider;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Symfony\Component\HttpFoundation\Request;

/**
 * Assembles the policy of one payment page response.
 */
class PaymentPagePolicy {

  /**
   * Request attribute holding this response's reporting decision.
   */
  private const string REPORTING_ATTRIBUTE = '_commerce_payment_page_integrity_reporting';

  /**
   * Constructs a PaymentPagePolicy.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PolicyBuilder $builder
   *   The policy builder.
   * @param \Drupal\commerce_payment_page_integrity\Policy\NonceProvider $nonceProvider
   *   The nonce provider.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint $reportEndpoint
   *   The report endpoint.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected PolicyBuilder $builder,
    protected NonceProvider $nonceProvider,
    protected ScriptInventory $inventory,
    protected ReportEndpoint $reportEndpoint,
  ) {}

  /**
   * Returns the configured mode: "inventory", "report_only" or "enforce".
   */
  public function mode(): string {
    return (string) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('mode');
  }

  /**
   * Whether payment pages carry a policy at all.
   */
  public function isActive(): bool {
    return in_array($this->mode(), ['report_only', 'enforce'], TRUE);
  }

  /**
   * Whether the primary policy is report-only.
   */
  public function isReportOnly(): bool {
    return $this->mode() !== 'enforce';
  }

  /**
   * Builds the policies for a payment page response.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The main request.
   *
   * @return array{primary: \Drupal\commerce_payment_page_integrity\Policy\Policy, companion: \Drupal\commerce_payment_page_integrity\Policy\Policy|null}
   *   The policies.
   */
  public function build(SensitivePage $page, Request $request): array {
    return $this->builder->build($this->inputs($page, $request));
  }

  /**
   * Gathers the inputs for a payment page response.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The main request.
   */
  public function inputs(SensitivePage $page, Request $request): PolicyInputs {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $reporting = $this->reportingRequested($request);
    $additional = [];
    foreach ((array) $settings->get('policy.additional_directives') as $item) {
      if (!is_array($item) || !in_array($item['directive'] ?? NULL, PolicyBuilder::ADDITIONAL_DIRECTIVES, TRUE)) {
        continue;
      }
      // Validated again here, not only in the settings form: configuration
      // can also arrive by import, and a source such as "x; script-src *"
      // would add a directive of its own.
      $sources = array_values(array_filter(array_map('strval', (array) ($item['sources'] ?? [])), PolicyBuilder::isValidSource(...)));
      if ($sources) {
        $additional[(string) $item['directive']] = $sources;
      }
    }
    return new PolicyInputs(
      reportOnly: $this->isReportOnly(),
      nonce: $this->nonceProvider->value(),
      inlineHashes: $this->inventory->authorizedInlineHashes(),
      externalSources: $this->inventory->authorizedExternalSources(),
      strictDynamic: (bool) $settings->get('policy.strict_dynamic'),
      monitorDescendants: (bool) $settings->get('policy.monitor_descendants'),
      allowUnsafeEval: (bool) $settings->get('policy.allow_unsafe_eval'),
      reportUri: $reporting ? $this->reportEndpoint->url($page->id) : NULL,
      reportToGroup: $reporting && $this->usesReportingApi($request) ? ReportEndpoint::GROUP : NULL,
      additionalDirectives: $additional,
      localSources: self::localSources($this->inventory->authorizedLocalPaths(), $request->getSchemeAndHttpHost() . $request->getBasePath() . '/'),
    );
  }

  /**
   * Returns the Reporting-Endpoints header member for a page, if one is sent.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The main request.
   */
  public function reportingEndpointsMember(SensitivePage $page, Request $request): ?string {
    if (!$this->reportingRequested($request) || !$this->usesReportingApi($request)) {
      return NULL;
    }
    return ReportEndpoint::GROUP . '="' . $this->reportEndpoint->url($page->id) . '"';
  }

  /**
   * Whether this response asks browsers for violation reports.
   *
   * Reporting can be sampled on busy stores; enforcement never is. The
   * scheduled check is always given the full policy so that its header
   * comparison is stable.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The main request.
   */
  public function reportingRequested(Request $request): bool {
    if ($request->attributes->has(self::REPORTING_ATTRIBUTE)) {
      return (bool) $request->attributes->get(self::REPORTING_ATTRIBUTE);
    }
    $percent = (int) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('reporting.sample_percent');
    $requested = ProbeAuthenticationProvider::isProbeRequest($request) || $percent >= 100 || random_int(1, 100) <= max(1, $percent);
    $request->attributes->set(self::REPORTING_ATTRIBUTE, $requested);
    return $requested;
  }

  /**
   * Whether the Reporting API is used for this response.
   *
   * Browsers only accept Reporting-Endpoints from secure contexts, and a
   * browser that sees report-to drops report-uri, so report-to is only sent
   * when it can work.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The main request.
   */
  protected function usesReportingApi(Request $request): bool {
    return $request->isSecure() && (bool) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('reporting.reporting_api');
  }

  /**
   * Builds the CSP sources that allow authorized local files.
   *
   * A directory source ("https://shop.example/core/misc/") allows every
   * script in it, which is no wider than what someone who can write there
   * could do to an authorized file anyway; the files themselves are pinned
   * with Subresource Integrity. The public files directory takes uploads, so
   * files there are listed one by one.
   *
   * @param list<string> $paths
   *   Paths of authorized local files, relative to the Drupal root.
   * @param string $base
   *   The site base URL, ending in a slash.
   *
   * @return list<string>
   *   Source expressions.
   */
  public static function localSources(array $paths, string $base): array {
    $uploads = trim(PublicStream::basePath(), '/') . '/';
    $sources = [];
    foreach ($paths as $path) {
      $path = ltrim($path, '/');
      if (!preg_match('#^[A-Za-z0-9._~!$&\'()*+=:@%/-]+$#', $path)) {
        continue;
      }
      $directory = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/') + 1) : '';
      $sources[] = $base . (str_starts_with($path, $uploads) || $directory === '' ? $path : $directory);
    }
    $sources = array_values(array_unique($sources));
    sort($sources);
    return $sources;
  }

}
