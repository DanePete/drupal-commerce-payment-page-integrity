<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Commerce;

use Drupal\commerce_checkout\CheckoutFlowManager;
use Drupal\commerce_checkout\Entity\CheckoutFlowInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface as CheckoutFlowPluginInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowWithPanesInterface;
use Drupal\commerce_checkout\Resolver\ChainCheckoutFlowResolverInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\PaymentGatewayStorageInterface;
use Drupal\commerce_payment\Plugin\Commerce\CheckoutPane\PaymentCheckoutPaneBase;
use Drupal\commerce_payment_page_integrity\Page\ConfigurableSensitivePageProviderInterface;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Commerce integration: checkout steps are payment pages.
 *
 * Everything that knows about Drupal Commerce lives in this namespace; the
 * engine only sees SensitivePage objects. A checkout step is a payment page
 * when its step ID is listed in the settings (by default the order
 * information, review and payment steps) or, when detection is on, when it
 * holds a payment pane: any pane extending commerce_payment's
 * PaymentCheckoutPaneBase, and any pane ID the merchant lists.
 *
 * For the scheduled check it creates a cart for the probe account (see
 * ProbeCart), supplies its ID as the "commerce_order" route parameter, and
 * deletes it afterwards. The step that holds the payment process pane is
 * never requested: rendering it attempts the payment.
 */
class CheckoutPageProvider implements ConfigurableSensitivePageProviderInterface {

  use StringTranslationTrait;

  /**
   * The route that serves every checkout step.
   */
  public const string CHECKOUT_ROUTE = 'commerce_checkout.form';

  /**
   * Checkout pages per flow, computed during this request.
   *
   * @var array<string, array<string, \Drupal\commerce_payment_page_integrity\Page\SensitivePage>>
   */
  protected array $flowPages = [];

  /**
   * Constructs a CheckoutPageProvider.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_checkout\CheckoutFlowManager $checkoutFlowManager
   *   The checkout flow plugin manager.
   * @param \Drupal\commerce_checkout\Resolver\ChainCheckoutFlowResolverInterface $checkoutFlowResolver
   *   The checkout flow resolver.
   * @param \Drupal\commerce_payment_page_integrity\Commerce\ProbeCart $probeCart
   *   The probe cart.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CheckoutFlowManager $checkoutFlowManager,
    protected ChainCheckoutFlowResolverInterface $checkoutFlowResolver,
    protected ProbeCart $probeCart,
    protected StateInterface $state,
    protected TimeInterface $time,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'checkout';
  }

  /**
   * {@inheritdoc}
   */
  public function pages(): array {
    $pages = [];
    $flows = $this->entityTypeManager->getStorage('commerce_checkout_flow')->loadByProperties(['status' => TRUE]);
    ksort($flows);
    foreach ($flows as $flow) {
      if ($flow instanceof CheckoutFlowInterface) {
        foreach ($this->checkoutPages($flow) as $page) {
          $pages[$page->id] = $page;
        }
      }
    }
    return $pages;
  }

  /**
   * {@inheritdoc}
   */
  public function fromRouteMatch(RouteMatchInterface $route_match): ?SensitivePage {
    if ($route_match->getRouteName() !== self::CHECKOUT_ROUTE) {
      return NULL;
    }
    $order = $route_match->getParameter('commerce_order');
    $step = $route_match->getRawParameter('step');
    if (!$order instanceof OrderInterface || !is_string($step) || $step === '') {
      return NULL;
    }
    $flow = $order->get('checkout_flow')->entity;
    if (!$flow instanceof CheckoutFlowInterface) {
      // The controller stores the resolved flow on the order; resolve it here
      // without saving, in case this runs first.
      $flow = $this->checkoutFlowResolver->resolve($order);
    }
    return $this->checkoutPages($flow)[$step] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function cacheTags(): array {
    return ['config:commerce_payment_page_integrity.settings', 'config:commerce_checkout_flow_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function probeParameters(): array {
    return ['commerce_order'];
  }

  /**
   * {@inheritdoc}
   *
   * One cart per checkout flow whose pages are about to be requested, so
   * each flow is checked with an order that checks out with it.
   */
  public function prepareProbe(UserInterface $account, array $pages): array {
    $flows = [];
    $needed = FALSE;
    foreach ($pages as $page) {
      if ($page->provider === $this->id()) {
        $flows[self::flowOf($page)] = TRUE;
      }
      $needed = $needed || $page->provider === $this->id() || in_array('commerce_order', $page->requiredParameters, TRUE);
    }
    if (!$needed) {
      return [];
    }
    $this->probeCart->deleteStale($account, $this->time->getCurrentTime());
    $steps = function (CheckoutFlowInterface $flow): array {
      return array_keys(array_filter($this->checkoutPages($flow), static fn (SensitivePage $page): bool => $page->probeable));
    };
    $orders = [];
    $errors = [];
    foreach (array_keys($flows ?: ['' => TRUE]) as $flow_id) {
      try {
        $order = $this->probeCart->create($account, $steps, $flow_id !== '' ? (string) $flow_id : NULL);
        $orders[$flow_id] = (int) $order->id();
      }
      catch (\RuntimeException $e) {
        $errors[$flow_id] = $e->getMessage();
      }
    }
    if (!$orders) {
      throw new \RuntimeException((string) reset($errors));
    }
    return ['commerce_order' => (int) reset($orders), '_orders' => $orders, '_errors' => $errors];
  }

  /**
   * {@inheritdoc}
   *
   * A checkout page is requested once for each payment gateway the cart can
   * use, with that gateway selected, because gateways render their card form
   * only when selected. Gateways in live mode are left out unless the
   * settings allow them: rendering a live gateway's form can create a
   * payment at the provider (never completed). A page with a gateway left
   * out is reported as checked only in part.
   */
  public function probePlan(SensitivePage $page, array $prepared): array {
    if ($page->provider !== $this->id()) {
      return [['variant' => '', 'label' => '', 'skip' => NULL, 'parameters' => []]];
    }
    $flow_id = self::flowOf($page);
    $order_id = $prepared['_orders'][$flow_id] ?? NULL;
    if ($order_id === NULL) {
      $reason = (string) ($prepared['_errors'][$flow_id] ?? $this->t('no product resolves to it'));
      return [
        [
          'variant' => '',
          'label' => '',
          'skip' => $this->t('No cart could be made for the @flow checkout flow: @reason', [
            '@flow' => $flow_id,
            '@reason' => $reason,
          ]),
          'parameters' => [],
        ],
      ];
    }
    $order = $this->entityTypeManager->getStorage('commerce_order')->load($order_id);
    if (!$order instanceof OrderInterface) {
      return [['variant' => '', 'label' => '', 'skip' => $this->t('The probe cart disappeared.'), 'parameters' => []]];
    }
    $gateway_storage = $this->entityTypeManager->getStorage('commerce_payment_gateway');
    $gateways = $gateway_storage instanceof PaymentGatewayStorageInterface ? $gateway_storage->loadMultipleForOrder($order) : [];
    $plan = [];
    $allowed_live = (array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('commerce.probe_live_gateways');
    foreach ($gateways as $gateway) {
      if (!$gateway instanceof PaymentGatewayInterface) {
        continue;
      }
      $skip = NULL;
      if (self::isLiveMode($gateway) && !in_array($gateway->id(), $allowed_live, TRUE)) {
        $skip = $this->t('The form of payment gateway @gateway (live mode) was not rendered: the check selects live gateways only when the settings allow it, because that can create a payment at the provider, never completed. Live customer views and browser reports still cover it.', [
          '@gateway' => (string) $gateway->label(),
        ]);
      }
      $plan[] = [
        'variant' => (string) $gateway->id(),
        'label' => (string) $gateway->label(),
        'skip' => $skip,
        'parameters' => ['commerce_order' => (int) $order_id],
      ];
    }
    // The page is always requested at least once, so its headers and the
    // scripts it renders without a gateway selected are checked even when
    // every gateway's own form has to be left out.
    if (!array_filter($plan, static fn (array $entry): bool => $entry['skip'] === NULL)) {
      $plan[] = ['variant' => '', 'label' => '', 'skip' => NULL, 'parameters' => ['commerce_order' => (int) $order_id]];
    }
    return $plan;
  }

  /**
   * {@inheritdoc}
   */
  public function prepareVariant(SensitivePage $page, string $variant, array $prepared): void {
    if ($page->provider !== $this->id() || $variant === '') {
      return;
    }
    $order_id = $prepared['_orders'][self::flowOf($page)] ?? NULL;
    $order = $order_id !== NULL ? $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order_id) : NULL;
    if ($order instanceof OrderInterface && $order->get('payment_gateway')->target_id !== $variant) {
      $order->set('payment_gateway', $variant);
      $order->set('payment_method', NULL);
      $order->save();
    }
  }

  /**
   * {@inheritdoc}
   *
   * Every payment pane of the step that is visible for the probe cart, with
   * the variant's gateway selected, must be in the page.
   */
  public function verifyProbe(SensitivePage $page, string $variant, string $html, array $prepared): \Stringable|string|null {
    if ($page->provider !== $this->id()) {
      return NULL;
    }
    $order_id = $prepared['_orders'][self::flowOf($page)] ?? NULL;
    $order = $order_id !== NULL ? $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order_id) : NULL;
    $flow = $order instanceof OrderInterface ? $order->get('checkout_flow')->entity : NULL;
    if (!$order instanceof OrderInterface || !$flow instanceof CheckoutFlowInterface) {
      return NULL;
    }
    $step = (string) ($page->routeParameters['step'] ?? '');
    $listed = (array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('commerce.payment_panes');
    $configuration = ['_entity' => $flow] + (array) $flow->get('configuration');
    $plugin = $this->checkoutFlowManager->createInstance((string) $flow->getPluginId(), $configuration);
    if (!$plugin instanceof CheckoutFlowWithPanesInterface) {
      return NULL;
    }
    $plugin->setOrder($order);
    $missing = [];
    foreach ($plugin->getPanes() as $pane_id => $pane) {
      if ((string) $pane->getStepId() !== $step || !($pane instanceof PaymentCheckoutPaneBase || in_array($pane_id, $listed, TRUE))) {
        continue;
      }
      $pane->setOrder($order);
      if (!$pane->isVisible()) {
        continue;
      }
      if (!str_contains($html, 'checkout-pane-' . str_replace('_', '-', (string) $pane_id))) {
        $missing[] = (string) $pane->getLabel();
      }
    }
    if (!$missing) {
      return NULL;
    }
    return $this->t('The payment form (@panes) did not render for gateway @gateway, so its scripts were not checked.', [
      '@panes' => implode(', ', $missing),
      '@gateway' => $variant !== '' ? $variant : '-',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function finishProbe(UserInterface $account, array $parameters): void {
    $ids = array_values(array_filter(array_map('intval', (array) ($parameters['_orders'] ?? []))));
    if (!$ids && !empty($parameters['commerce_order'])) {
      $ids = [(int) $parameters['commerce_order']];
    }
    foreach ($this->entityTypeManager->getStorage('commerce_order')->loadMultiple($ids) as $order) {
      if ($order instanceof OrderInterface && (int) $order->getCustomerId() === (int) $account->id() && $order->getData(ProbeCart::DATA_KEY) === TRUE) {
        $this->probeCart->delete($order);
      }
    }
  }

  /**
   * Returns the checkout flow ID of one of this provider's pages.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page, whose ID is "checkout.FLOW.STEP".
   */
  protected static function flowOf(SensitivePage $page): string {
    return explode('.', $page->id)[1] ?? '';
  }

  /**
   * Whether a gateway talks to a provider's live system.
   *
   * Gateways name their modes themselves; anything not recognizably a test
   * mode counts as live, to be safe.
   *
   * @param \Drupal\commerce_payment\Entity\PaymentGatewayInterface $gateway
   *   The gateway.
   */
  public static function isLiveMode(PaymentGatewayInterface $gateway): bool {
    $mode = strtolower((string) ($gateway->getPluginConfiguration()['mode'] ?? ''));
    return !in_array($mode, ['', 'n/a', 'test', 'testing', 'sandbox', 'dev', 'development', 'staging'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function cleanupProbe(UserInterface $account, bool $everything): void {
    $this->probeCart->deleteStale($account, $this->time->getCurrentTime(), $everything);
  }

  /**
   * {@inheritdoc}
   */
  public function requirements(): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    if (!$settings->get('monitor.enabled') || $this->probeCart->variation() !== NULL) {
      return [];
    }
    return [
      'commerce_payment_page_integrity_probe_cart' => [
        'title' => $this->t('Payment page check cart'),
        'value' => $this->t('No product'),
        'description' => $this->t('The scheduled check needs a purchasable product variation in a published store to put in its cart.'),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsLabel(): string {
    return (string) $this->t('Checkout payment pages');
  }

  /**
   * {@inheritdoc}
   */
  public function buildSettings(array $element, FormStateInterface $form_state): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $element['checkout_steps'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Checkout steps that are payment pages'),
      '#description' => $this->t('One step ID per line, applied to every checkout flow. The defaults are the steps that collect, confirm and process payment.'),
      '#default_value' => implode("\n", (array) $settings->get('commerce.checkout_steps')),
      '#rows' => 3,
    ];
    $element['detect_payment_panes'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also treat any checkout step that holds a payment pane as a payment page'),
      '#default_value' => $settings->get('commerce.detect_payment_panes'),
    ];
    $element['payment_panes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Payment pane IDs'),
      '#description' => $this->t("One checkout pane ID per line. Panes extending commerce_payment's payment pane base class are always payment panes."),
      '#default_value' => implode("\n", (array) $settings->get('commerce.payment_panes')),
      '#rows' => 3,
    ];
    $live = [];
    foreach ($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]) as $gateway) {
      if ($gateway instanceof PaymentGatewayInterface && self::isLiveMode($gateway)) {
        $live[(string) $gateway->id()] = (string) $gateway->label();
      }
    }
    if ($live) {
      $element['probe_live_gateways'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Live-mode gateways the check may select'),
        '#description' => $this->t("The check requests each checkout payment page once per gateway, with that gateway selected on its cart, because gateways render their card form only then. Selecting a live gateway can create a payment at the provider (for example a payment intent), which is never completed. Gateways not ticked here are left out, and their pages are reported as checked only in part; live customer views and browser reports still cover them."),
        '#options' => $live,
        '#default_value' => array_values(array_intersect((array) $settings->get('commerce.probe_live_gateways'), array_keys($live))),
      ];
    }
    $variation_id = (int) $this->state->get(ProbeCart::STATE_VARIATION, 0);
    $element['probe_variation'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'commerce_product_variation',
      '#title' => $this->t("Product for the check's cart"),
      '#description' => $this->t('Leave empty to use the first purchasable product. The cart is deleted after each check and never paid for.'),
      '#default_value' => $variation_id ? $this->entityTypeManager->getStorage('commerce_product_variation')->load($variation_id) : NULL,
    ];
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function validateSettings(array $element, FormStateInterface $form_state): void {
    foreach (['checkout_steps', 'payment_panes'] as $field) {
      $invalid = array_values(array_filter(self::lines($form_state->getValue([
        ...$element['#parents'],
        $field,
      ])), static fn (string $value): bool => !preg_match('/^[a-z0-9_]{1,64}$/', $value)));
      if ($invalid) {
        $form_state->setError($element[$field], $this->t('These are not valid machine names: %list.', [
          '%list' => implode(', ', $invalid),
        ]));
      }
    }
    $variation_id = $form_state->getValue([...$element['#parents'], 'probe_variation']);
    if ($variation_id) {
      $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load($variation_id);
      if (!$variation instanceof ProductVariationInterface || !$variation->isPublished()) {
        $form_state->setError($element['probe_variation'], $this->t('Choose an active product variation.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitSettings(array $element, FormStateInterface $form_state): void {
    $parents = $element['#parents'];
    $ticked = (array) $form_state->getValue([...$parents, 'probe_live_gateways'], []);
    $live_gateways = array_values(array_filter(array_map('strval', $ticked)));
    $this->configFactory->getEditable('commerce_payment_page_integrity.settings')
      ->set('commerce.checkout_steps', self::lines($form_state->getValue([...$parents, 'checkout_steps'])))
      ->set('commerce.detect_payment_panes', (bool) $form_state->getValue([...$parents, 'detect_payment_panes']))
      ->set('commerce.payment_panes', self::lines($form_state->getValue([...$parents, 'payment_panes'])))
      ->set('commerce.probe_live_gateways', $live_gateways)
      ->save();
    $variation_id = (int) $form_state->getValue([...$parents, 'probe_variation']);
    if ($variation_id > 0) {
      $this->state->set(ProbeCart::STATE_VARIATION, $variation_id);
    }
    else {
      $this->state->delete(ProbeCart::STATE_VARIATION);
    }
    $this->flowPages = [];
  }

  /**
   * Returns the payment pages of one checkout flow, keyed by step ID.
   *
   * @param \Drupal\commerce_checkout\Entity\CheckoutFlowInterface $flow
   *   The checkout flow.
   *
   * @return array<string, \Drupal\commerce_payment_page_integrity\Page\SensitivePage>
   *   Pages keyed by step ID, in flow order.
   */
  public function checkoutPages(CheckoutFlowInterface $flow): array {
    $flow_id = (string) $flow->id();
    // Labels are in the current language: the flow's label through config
    // translation, the step's through the interface translation.
    $key = $flow_id . ':' . $this->languageManager->getCurrentLanguage()->getId();
    if (isset($this->flowPages[$key])) {
      return $this->flowPages[$key];
    }
    $cid = 'commerce_payment_page_integrity:flow_pages:' . $key;
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data)) {
      return $this->flowPages[$key] = $cached->data;
    }

    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $listed_steps = (array) $settings->get('commerce.checkout_steps');
    $listed_panes = (array) $settings->get('commerce.payment_panes');
    $detect = (bool) $settings->get('commerce.detect_payment_panes');

    // A fresh plugin instance: the one the entity holds is shared with the
    // checkout form, and building its panes before the order is set on it
    // would leave them without an order.
    $configuration = ['_entity' => $flow] + (array) $flow->get('configuration');
    $plugin = $this->checkoutFlowManager->createInstance((string) $flow->getPluginId(), $configuration);
    assert($plugin instanceof CheckoutFlowPluginInterface);
    $steps = $plugin->getSteps();

    $payment_steps = [];
    $processing_steps = [];
    if ($plugin instanceof CheckoutFlowWithPanesInterface) {
      foreach ($plugin->getPanes() as $pane_id => $pane) {
        $step_id = (string) $pane->getStepId();
        if (!isset($steps[$step_id])) {
          // Disabled panes and sidebar panes have no step of their own.
          continue;
        }
        if ($detect && ($pane instanceof PaymentCheckoutPaneBase || in_array($pane_id, $listed_panes, TRUE))) {
          $payment_steps[$step_id] = TRUE;
        }
        if ($pane_id === 'payment_process') {
          $processing_steps[$step_id] = TRUE;
        }
      }
    }

    $pages = [];
    foreach ($steps as $step_id => $step) {
      $step_id = (string) $step_id;
      if (!in_array($step_id, $listed_steps, TRUE) && !isset($payment_steps[$step_id])) {
        continue;
      }
      $processing = isset($processing_steps[$step_id]) || $step_id === 'payment';
      $pages[$step_id] = new SensitivePage(
        'checkout.' . $flow_id . '.' . $step_id,
        (string) new TranslatableMarkup('@flow checkout: @step', [
          '@flow' => (string) $flow->label(),
          '@step' => (string) ($step['label'] ?? $step_id),
        ]),
        self::CHECKOUT_ROUTE,
        ['step' => $step_id],
        ['commerce_order'],
        !$processing,
        $processing ? (string) new TranslatableMarkup('This step processes the payment, so the check never requests it; browser violation reports still cover it.') : '',
        $this->id(),
      );
    }

    $this->cache->set($cid, $pages, CacheBackendInterface::CACHE_PERMANENT, array_merge($flow->getCacheTags(), [
      'config:commerce_payment_page_integrity.settings',
      'config:core.extension',
    ]));
    return $this->flowPages[$key] = $pages;
  }

  /**
   * Splits a textarea value into trimmed, non-empty, unique lines.
   *
   * @param mixed $value
   *   The submitted value.
   *
   * @return list<string>
   *   The lines.
   */
  protected static function lines(mixed $value): array {
    $lines = array_map('trim', preg_split('/\R/', (string) $value) ?: []);
    return array_values(array_unique(array_filter($lines, static fn (string $line): bool => $line !== '')));
  }

}
