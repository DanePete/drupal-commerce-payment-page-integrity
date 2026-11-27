<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Asset;

use Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageContext;
use Drupal\commerce_payment_page_integrity\Policy\NonceProvider;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer;
use Drupal\Core\Asset\AssetCollectionRendererInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Gives authorized payment page scripts their nonce and integrity value.
 *
 * This is where 6.4.3 authorization reaches the browser: a script element
 * gets the response nonce only if its inventory item is authorized, so under
 * the policy an unauthorized library file is blocked (or reported) even
 * though Drupal itself rendered it. Rendering runs on every response, after
 * the dynamic page cache, so the per-response nonce is never cached.
 */
class PaymentPageJsCollectionRenderer implements AssetCollectionRendererInterface {

  /**
   * Constructs a PaymentPageJsCollectionRenderer.
   *
   * @param \Drupal\Core\Asset\AssetCollectionRendererInterface $inner
   *   The decorated renderer.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageContext $context
   *   The payment page context.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy $policy
   *   The payment page policy.
   * @param \Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer $authorizer
   *   The script authorizer.
   * @param \Drupal\commerce_payment_page_integrity\Policy\NonceProvider $nonceProvider
   *   The nonce provider.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector $collector
   *   The observation collector.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected AssetCollectionRendererInterface $inner,
    protected SensitivePageContext $context,
    protected PaymentPagePolicy $policy,
    protected ScriptAuthorizer $authorizer,
    protected NonceProvider $nonceProvider,
    protected ObservationCollector $collector,
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, array<string, mixed>> $assets
   *   The JavaScript assets.
   *
   * @return list<array<string, mixed>>
   *   Script element render arrays.
   */
  public function render(array $assets) {
    $page = $this->context->page();
    if ($page === NULL) {
      return array_values($this->inner->render($assets));
    }
    $active = $this->policy->isActive();
    $document = $this->context->isDocumentRequest();
    $request_url = $this->requestStack->getMainRequest()?->getUri() ?? '';

    $elements = [];
    // Render asset by asset so each element can be matched to its source;
    // the core renderer treats every asset independently.
    foreach ($assets as $key => $asset) {
      foreach ($this->inner->render([$key => $asset]) as $element) {
        $src = $element['#attributes']['src'] ?? NULL;
        $type = $asset['type'] ?? NULL;
        $script = NULL;
        $absolute = is_string($src) ? ScriptExtractor::resolve($src, $request_url) : NULL;
        if ($absolute !== NULL && $type === 'file' && is_string($asset['data'] ?? NULL)) {
          $script = new ObservedScript(ScriptType::File, ltrim($asset['data'], '/'), NULL, NULL, $absolute);
        }
        elseif ($absolute !== NULL && $type === 'external') {
          $script = new ObservedScript(ScriptType::External, ScriptExtractor::normalizeExternal($absolute), NULL, NULL, $absolute);
        }
        if ($script !== NULL && $absolute !== NULL) {
          $this->collector->addRendered($absolute, $script);
          if ($active) {
            $element = $this->decorate($element, $script, $document);
          }
        }
        $elements[] = $element;
      }
    }
    return $elements;
  }

  /**
   * Adds the nonce and integrity attributes an authorized script earns.
   *
   * @param array<string, mixed> $element
   *   The script element render array.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The script.
   * @param bool $document
   *   Whether this is a full document response.
   *
   * @return array<string, mixed>
   *   The element.
   */
  protected function decorate(array $element, ObservedScript $script, bool $document): array {
    $decision = $this->authorizer->decide($script);
    // Scripts added by AJAX run in a document whose nonce was fixed when it
    // loaded; under 'strict-dynamic' they are trusted because the trusted
    // AJAX code inserts them.
    if ($decision['allowed'] && $document) {
      $element['#attributes']['nonce'] = $this->nonceProvider->value();
    }
    // The integrity value goes to a local file that is not allowed to run as
    // well: a policy that only reports, or none, still cannot make a browser
    // run bytes other than the ones that were authorized.
    if ($decision['integrity'] !== NULL && empty($element['#attributes']['integrity'])) {
      $element['#attributes']['integrity'] = $decision['integrity'];
      if ($decision['crossorigin'] && !isset($element['#attributes']['crossorigin'])) {
        $element['#attributes']['crossorigin'] = 'anonymous';
      }
    }
    return $element;
  }

}
