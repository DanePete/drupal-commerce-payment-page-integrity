<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

use Drupal\commerce_payment_page_integrity\Authentication\ProbeAuthenticationProvider;
use Drupal\Core\EventSubscriber\MainContentViewSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Answers "is this request a sensitive page view?" for request-time services.
 *
 * Always looks at the main request: assets for an exception page or a
 * BigPipe placeholder belong to the page the visitor asked for.
 */
class SensitivePageContext {

  /**
   * Constructs a SensitivePageContext.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The sensitive page resolver.
   */
  public function __construct(
    protected RequestStack $requestStack,
    protected SensitivePageResolver $resolver,
  ) {}

  /**
   * Returns the sensitive page of the main request, if it is one.
   */
  public function page(): ?SensitivePage {
    $request = $this->requestStack->getMainRequest();
    return $request ? $this->resolver->fromRequest($request) : NULL;
  }

  /**
   * Whether the main request renders a full HTML document.
   *
   * AJAX and dialog responses run in a document that already has its policy
   * and nonce, so nonces must not be added to what they load.
   */
  public function isDocumentRequest(): bool {
    $request = $this->requestStack->getMainRequest();
    if (!$request) {
      return FALSE;
    }
    $wrapper = $request->query->get(MainContentViewSubscriber::WRAPPER_FORMAT, $request->request->get(MainContentViewSubscriber::WRAPPER_FORMAT));
    return ($wrapper === NULL || $wrapper === 'html') && $request->getRequestFormat() === 'html';
  }

  /**
   * Whether the main request is the scheduled check's probe.
   */
  public function isProbe(): bool {
    $request = $this->requestStack->getMainRequest();
    return $request instanceof Request && ProbeAuthenticationProvider::isProbeRequest($request);
  }

}
