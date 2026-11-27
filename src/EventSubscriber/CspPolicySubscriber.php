<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\EventSubscriber;

use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\csp\Csp;
use Drupal\csp\CspEvents;
use Drupal\csp\Event\PolicyAlterEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Merges the payment page policy into the csp module's policy.
 *
 * Registered only when the Content-Security-Policy module is installed (see
 * CommercePaymentPageIntegrityServiceProvider). On payment pages it replaces
 * the script directives of the csp module's policy of the same disposition
 * with the ones built from the authorized inventory, tightens object-src and
 * base-uri only where the site left them unset, adds the configured extra
 * directives, and points reporting at this module's endpoint. Everything
 * else the site configured in the csp module stays as it is. It runs last so
 * that no later alter can loosen the script directives again.
 *
 * When the csp module's policy of that disposition is disabled, the csp
 * module sends no header and dispatches no event for it, and
 * PaymentPageResponseSubscriber sends the payment page policy itself.
 */
class CspPolicySubscriber implements EventSubscriberInterface {

  /**
   * Constructs a CspPolicySubscriber.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy $policy
   *   The payment page policy.
   */
  public function __construct(
    protected RequestStack $requestStack,
    protected SensitivePageResolver $resolver,
    protected PaymentPagePolicy $policy,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the csp module's own nonce and hash handling (-32).
    return [CspEvents::POLICY_ALTER => ['onPolicyAlter', -1024]];
  }

  /**
   * Applies the payment page policy to the csp module's policy.
   *
   * @param \Drupal\csp\Event\PolicyAlterEvent $event
   *   The event.
   */
  public function onPolicyAlter(PolicyAlterEvent $event): void {
    $request = $this->requestStack->getMainRequest();
    if ($request === NULL || !$this->policy->isActive()) {
      return;
    }
    $page = $this->resolver->fromRequest($request);
    $csp = $event->getPolicy();
    if ($page === NULL || $csp->isReportOnly() !== $this->policy->isReportOnly()) {
      return;
    }

    $ours = $this->policy->build($page, $request)['primary'];
    foreach (['script-src', 'script-src-elem'] as $directive) {
      $csp->setDirective($directive, $ours->get('script-src'));
    }
    // Without its own value script-src-attr falls back to script-src, whose
    // nonce blocks inline event handlers.
    $csp->removeDirective('script-src-attr');
    foreach (['object-src', 'base-uri'] as $directive) {
      if (!$csp->hasDirective($directive)) {
        $csp->setDirective($directive, $ours->get($directive));
      }
    }
    foreach ($ours->directives() as $directive => $sources) {
      if (in_array($directive, ['script-src', 'object-src', 'base-uri', 'report-uri', 'report-to'], TRUE) || !isset(Csp::DIRECTIVES[$directive])) {
        continue;
      }
      if ($csp->hasDirective($directive)) {
        $csp->appendDirective($directive, $sources);
      }
      else {
        $csp->setDirective($directive, $sources);
      }
    }
    if ($ours->has('report-uri')) {
      $csp->appendDirective('report-uri', $ours->get('report-uri'));
    }
    if ($ours->has('report-to')) {
      // report-to names a single group; on payment pages it is this one.
      $csp->setDirective('report-to', $ours->get('report-to'));
    }
    $request->attributes->set(PaymentPageResponseSubscriber::MERGED_ATTRIBUTE, TRUE);
  }

}
