<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Authentication;

use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Authentication\AuthenticationProviderFilterInterface;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Signs the scheduled check in as the probe account, on payment pages only.
 *
 * Applies only to GET and HEAD requests that carry the probe header, and only
 * authenticates when the token verifies for exactly the requested path. The
 * route filter then refuses the credential on anything but a payment page the
 * check is allowed to request, so a token cannot be used to reach another
 * page even before it expires.
 */
class ProbeAuthenticationProvider implements AuthenticationProviderInterface, AuthenticationProviderFilterInterface {

  /**
   * Request attribute set when a request authenticated as the probe.
   */
  public const string ATTRIBUTE = '_commerce_payment_page_integrity_probe';

  /**
   * Constructs a ProbeAuthenticationProvider.
   *
   * @param \Drupal\commerce_payment_page_integrity\Monitor\ProbeToken $probeToken
   *   The probe token service.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount $probeAccount
   *   The probe account.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The payment page resolver.
   */
  public function __construct(
    protected ProbeToken $probeToken,
    protected ProbeAccount $probeAccount,
    protected SensitivePageResolver $resolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request) {
    return ProbeToken::fromRequest($request) !== NULL && in_array($request->getMethod(), ['GET', 'HEAD'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request) {
    $token = (string) ProbeToken::fromRequest($request);
    if (strlen($token) > 256 || !$this->probeToken->verify($token, $request->getPathInfo())) {
      return NULL;
    }
    $user = $this->probeAccount->load();
    if ($user === NULL || $user->isBlocked()) {
      return NULL;
    }
    $request->attributes->set(self::ATTRIBUTE, TRUE);
    return $user;
  }

  /**
   * {@inheritdoc}
   */
  public function appliesToRoutedRequest(Request $request, $authenticated) {
    $page = $this->resolver->fromRequest($request);
    return $page !== NULL && $page->probeable;
  }

  /**
   * Whether a request was authenticated by this provider.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  public static function isProbeRequest(Request $request): bool {
    return $request->attributes->get(self::ATTRIBUTE) === TRUE;
  }

}
