<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

use Drupal\Component\Utility\Crypt;
use Drupal\csp\Nonce;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides the one nonce of the current response.
 *
 * When the Content-Security-Policy module is installed its nonce is used, so
 * that scripts it or its Twig function nonce and scripts this module nonces
 * are allowed by the same source. Otherwise a 128-bit random value is kept on
 * the main request, as the CSP specification recommends.
 *
 * @see https://www.w3.org/TR/CSP3/#security-nonces
 */
class NonceProvider {

  /**
   * The request attribute holding this module's own nonce.
   */
  private const string ATTRIBUTE = '_commerce_payment_page_integrity_nonce';

  /**
   * Constructs a NonceProvider.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\csp\Nonce|null $cspNonce
   *   The csp module's nonce service, when that module is installed.
   */
  public function __construct(
    protected RequestStack $requestStack,
    protected ?Nonce $cspNonce = NULL,
  ) {}

  /**
   * Returns the nonce value, base64 encoded.
   */
  public function value(): string {
    if ($this->cspNonce !== NULL) {
      return $this->cspNonce->getValue();
    }
    $request = $this->requestStack->getMainRequest();
    if ($request === NULL) {
      throw new \LogicException('A nonce can only be generated while handling a request.');
    }
    if (!$request->attributes->has(self::ATTRIBUTE)) {
      $request->attributes->set(self::ATTRIBUTE, Crypt::randomBytesBase64(16));
    }
    return (string) $request->attributes->get(self::ATTRIBUTE);
  }

}
