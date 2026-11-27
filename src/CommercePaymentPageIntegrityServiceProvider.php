<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity;

use Drupal\commerce_payment_page_integrity\EventSubscriber\CspPolicySubscriber;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the csp module integration only when that module is installed.
 *
 * The subscriber's event and policy classes belong to the csp module, so the
 * service cannot be declared unconditionally in the services file.
 */
class CommercePaymentPageIntegrityServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $modules = $container->getParameter('container.modules');
    if (!is_array($modules) || !isset($modules['csp'])) {
      return;
    }
    $container->register('commerce_payment_page_integrity.csp_policy_subscriber', CspPolicySubscriber::class)
      ->addArgument(new Reference('request_stack'))
      ->addArgument(new Reference('commerce_payment_page_integrity.sensitive_page_resolver'))
      ->addArgument(new Reference('commerce_payment_page_integrity.payment_page_policy'))
      ->addTag('event_subscriber');
  }

}
