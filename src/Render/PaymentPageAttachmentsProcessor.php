<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Render;

use Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageContext;
use Drupal\commerce_payment_page_integrity\Policy\NonceProvider;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Nonces authorized scripts that modules add through html_head.
 *
 * Some modules add <script src="..."> through #attached['html_head'] instead
 * of a library, so those elements never pass through the JavaScript asset
 * renderer. Inline html_head scripts need nothing here: they are authorized
 * by the hash of their content in the policy.
 */
class PaymentPageAttachmentsProcessor implements AttachmentsResponseProcessorInterface {

  /**
   * Constructs a PaymentPageAttachmentsProcessor.
   *
   * @param \Drupal\Core\Render\AttachmentsResponseProcessorInterface $inner
   *   The decorated processor.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageContext $context
   *   The payment page context.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy $policy
   *   The payment page policy.
   * @param \Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer $authorizer
   *   The script authorizer.
   * @param \Drupal\commerce_payment_page_integrity\Policy\NonceProvider $nonceProvider
   *   The nonce provider.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor $extractor
   *   The script extractor, for classifying URLs.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector $collector
   *   The observation collector.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected AttachmentsResponseProcessorInterface $inner,
    protected SensitivePageContext $context,
    protected PaymentPagePolicy $policy,
    protected ScriptAuthorizer $authorizer,
    protected NonceProvider $nonceProvider,
    protected ScriptExtractor $extractor,
    protected ObservationCollector $collector,
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processAttachments(AttachmentsInterface $response) {
    $attachments = $response->getAttachments();
    if (!empty($attachments['html_head']) && $this->context->page() !== NULL) {
      $request = $this->requestStack->getMainRequest();
      $site_base = $request ? $request->getSchemeAndHttpHost() . $request->getBasePath() . '/' : '';
      $document_url = $request ? $request->getUri() : '';
      $active = $this->policy->isActive();
      foreach ($attachments['html_head'] as $index => $item) {
        $element = $item[0] ?? NULL;
        if (!is_array($element) || ($element['#tag'] ?? NULL) !== 'script' || !is_string($element['#attributes']['src'] ?? NULL)) {
          continue;
        }
        $src = $element['#attributes']['src'];
        $script = $this->extractor->fromSource($src, $document_url, $site_base);
        if ($script === NULL) {
          continue;
        }
        $this->collector->addRendered((string) $script->url, $script);
        if (!$active) {
          continue;
        }
        $decision = $this->authorizer->decide($script);
        if ($decision['allowed']) {
          $attachments['html_head'][$index][0]['#attributes']['nonce'] = $this->nonceProvider->value();
        }
        if ($decision['integrity'] !== NULL && empty($element['#attributes']['integrity'])) {
          $attachments['html_head'][$index][0]['#attributes']['integrity'] = $decision['integrity'];
          if ($decision['crossorigin']) {
            $attachments['html_head'][$index][0]['#attributes']['crossorigin'] = 'anonymous';
          }
        }
      }
      $response->setAttachments($attachments);
    }
    return $this->inner->processAttachments($response);
  }

}
