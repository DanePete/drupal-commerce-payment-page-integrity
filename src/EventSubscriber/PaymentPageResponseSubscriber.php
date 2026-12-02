<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\EventSubscriber;

use Drupal\commerce_payment_page_integrity\Authentication\ProbeAuthenticationProvider;
use Drupal\commerce_payment_page_integrity\Inventory\LibraryFileMap;
use Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector;
use Drupal\commerce_payment_page_integrity\Inventory\ObservationRecorder;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Routing\RouteObjectInterface;
use Masterminds\HTML5;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Applies the payment page policy to payment page responses.
 *
 * - Before the controller runs, the anonymous page cache is switched off for
 *   the request: a page carrying a per-response nonce must never be served
 *   twice, and that cache ignores max-age.
 * - On the response, the policy headers are added (unless the csp module has
 *   already merged the primary policy into its own), and in enforce mode
 *   unauthorized libraries, and unauthorized scripts written into their
 *   markup, are withheld from AJAX responses, which browsers would otherwise
 *   trust under 'strict-dynamic'. That covers AJAX a payment
 *   page sends to other routes too (a view, a dialog), recognized by the
 *   page that sent the request.
 * - BigPipe is kept off payment pages by PaymentPagePlaceholderStrategy, so
 *   no script reaches them in a streamed placeholder.
 * - After the response is sent, the page is inventoried.
 */
class PaymentPageResponseSubscriber implements EventSubscriberInterface {

  /**
   * Request attribute set when the csp module carried the primary policy.
   */
  public const string MERGED_ATTRIBUTE = '_commerce_payment_page_integrity_policy_merged';

  /**
   * Request attribute holding the payment page an AJAX request came from.
   */
  public const string ORIGIN_ATTRIBUTE = '_commerce_payment_page_integrity_origin_page';

  /**
   * Constructs a PaymentPageResponseSubscriber.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy $policy
   *   The payment page policy.
   * @param \Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer $authorizer
   *   The script authorizer.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LibraryFileMap $libraryFileMap
   *   The library file map.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector $collector
   *   The observation collector.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservationRecorder $recorder
   *   The observation recorder.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   The page cache kill switch.
   * @param \Symfony\Component\Routing\Matcher\RequestMatcherInterface $router
   *   The router without access checks, to recognize the page an AJAX
   *   request came from.
   * @param \Drupal\Core\PathProcessor\InboundPathProcessorInterface $pathProcessor
   *   The inbound path processor, for aliases and language prefixes.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor $extractor
   *   The script extractor, for scripts written into AJAX markup.
   */
  public function __construct(
    protected SensitivePageResolver $resolver,
    protected PaymentPagePolicy $policy,
    protected ScriptAuthorizer $authorizer,
    protected LibraryFileMap $libraryFileMap,
    protected ObservationCollector $collector,
    protected ObservationRecorder $recorder,
    protected KillSwitch $pageCacheKillSwitch,
    protected RequestMatcherInterface $router,
    protected InboundPathProcessorInterface $pathProcessor,
    protected ScriptExtractor $extractor,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // After the router (32) has matched and upcast the route.
      KernelEvents::REQUEST => ['onRequest', 30],
      // After HtmlResponseSubscriber and the csp module (0), before
      // AjaxResponseSubscriber processes attachments (-100).
      KernelEvents::RESPONSE => ['onResponse', -10],
      KernelEvents::TERMINATE => ['onTerminate', 0],
    ];
  }

  /**
   * Keeps payment pages out of the anonymous page cache.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The event.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->isMainRequest() && $this->resolver->fromRequest($event->getRequest())) {
      $this->pageCacheKillSwitch->trigger();
    }
  }

  /**
   * Adds the policy, guards AJAX responses and queues inventory.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The event.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $request = $event->getRequest();
    $response = $event->getResponse();
    $page = $this->resolver->fromRequest($request);
    if ($page === NULL && $response instanceof AjaxResponse) {
      $page = $this->originPage($request);
      if ($page !== NULL) {
        $request->attributes->set(self::ORIGIN_ATTRIBUTE, $page);
      }
    }
    if ($page === NULL) {
      return;
    }
    $site_base = $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';

    if ($response instanceof HtmlResponse) {
      if ($this->policy->isActive()) {
        $this->addPolicyHeaders($response, $page, $request);
      }
      if ($response->isSuccessful() && !ProbeAuthenticationProvider::isProbeRequest($request) && $this->recorder->claim($page, 'document')) {
        $this->recorder->queueDocument($page, (string) $response->getContent(), $request->getUri(), $site_base);
      }
      return;
    }

    if ($response instanceof AjaxResponse) {
      if ($this->policy->isActive() && !$this->policy->isReportOnly()) {
        $this->withholdUnauthorizedLibraries($response, $request);
        $this->withholdUnauthorizedMarkupScripts($response, $request);
      }
      if (!ProbeAuthenticationProvider::isProbeRequest($request) && $this->recorder->claim($page, 'ajax')) {
        // The add_js commands only exist once AjaxResponseSubscriber has run,
        // so the URLs are read after the response, in onTerminate().
        $request->attributes->set('_commerce_payment_page_integrity_ajax', TRUE);
      }
    }
  }

  /**
   * Inventories what the response contained.
   *
   * @param \Symfony\Component\HttpKernel\Event\TerminateEvent $event
   *   The event.
   */
  public function onTerminate(TerminateEvent $event): void {
    $request = $event->getRequest();
    $origin = $request->attributes->get(self::ORIGIN_ATTRIBUTE);
    $page = $this->resolver->fromRequest($request) ?? ($origin instanceof SensitivePage ? $origin : NULL);
    if ($page === NULL) {
      return;
    }
    $response = $event->getResponse();
    if ($response instanceof AjaxResponse && $request->attributes->get('_commerce_payment_page_integrity_ajax')) {
      $urls = [];
      foreach ($response->getCommands() as $command) {
        if (($command['command'] ?? NULL) === 'add_js') {
          foreach ((array) ($command['data'] ?? []) as $script) {
            if (is_array($script) && is_string($script['src'] ?? NULL)) {
              $urls[] = $script['src'];
            }
          }
        }
      }
      foreach ($this->markupScripts($response, $request) as [, , $script]) {
        if ($script->url !== NULL) {
          $urls[] = $script->url;
        }
      }
      if ($urls) {
        $this->recorder->queueAjax($page, $urls, $request->getUri(), $request->getSchemeAndHttpHost() . $request->getBasePath() . '/');
      }
    }
    $this->recorder->flush($page);
  }

  /**
   * Adds the policy headers to an HTML response.
   *
   * @param \Drupal\Core\Render\HtmlResponse $response
   *   The response.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  protected function addPolicyHeaders(HtmlResponse $response, SensitivePage $page, Request $request): void {
    $policies = $this->policy->build($page, $request);
    // A second header line is a second policy, and browsers enforce every
    // policy they receive, so appending can only tighten what is there.
    if ($request->attributes->get(self::MERGED_ATTRIBUTE) !== TRUE) {
      $response->headers->set($policies['primary']->headerName(), $policies['primary']->headerValue(), FALSE);
    }
    if ($policies['companion'] !== NULL) {
      $response->headers->set($policies['companion']->headerName(), $policies['companion']->headerValue(), FALSE);
    }
    $member = $this->policy->reportingEndpointsMember($page, $request);
    if ($member !== NULL) {
      $existing = trim((string) $response->headers->get('Reporting-Endpoints', ''));
      $response->headers->set('Reporting-Endpoints', $existing !== '' ? $existing . ', ' . $member : $member);
    }
  }

  /**
   * Finds the payment page that sent an AJAX request to another route.
   *
   * A payment page also requests AJAX from routes that are not payment pages
   * (a view, a dialog with the terms), and the scripts in those responses run
   * on the payment page. The page is recognized from the request's Referer,
   * which browsers send on same-origin requests unless the site's referrer
   * policy forbids it.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The AJAX request.
   */
  protected function originPage(Request $request): ?SensitivePage {
    $referer = (string) $request->headers->get('Referer', '');
    $site = $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';
    if ($referer === '' || !str_starts_with($referer, $site)) {
      return NULL;
    }
    $path = '/' . substr((string) parse_url($referer, PHP_URL_PATH), strlen($request->getBasePath()) + 1);
    try {
      $origin = Request::create($request->getSchemeAndHttpHost() . $request->getBasePath() . $path, 'GET', [], [], [], $request->server->all());
      $origin->setSession($request->hasSession() ? $request->getSession() : new Session(new MockArraySessionStorage()));
      $processed = $this->pathProcessor->processInbound($path, $origin);
      if ($processed !== $path) {
        $origin = Request::create($request->getSchemeAndHttpHost() . $request->getBasePath() . $processed, 'GET', [], [], [], $request->server->all());
        $origin->setSession($request->hasSession() ? $request->getSession() : new Session(new MockArraySessionStorage()));
      }
      $parameters = $this->router->matchRequest($origin);
    }
    catch (\Exception) {
      return NULL;
    }
    $route_name = $parameters[RouteObjectInterface::ROUTE_NAME] ?? NULL;
    $route = $parameters[RouteObjectInterface::ROUTE_OBJECT] ?? NULL;
    if (!is_string($route_name) || !$route instanceof Route) {
      return NULL;
    }
    $raw = $parameters['_raw_variables'] ?? NULL;
    $route_match = new RouteMatch($route_name, $route, $parameters, $raw instanceof ParameterBag ? $raw->all() : []);
    return $this->resolver->fromRouteMatch($route_match);
  }

  /**
   * Removes libraries with unauthorized scripts from an AJAX response.
   *
   * @param \Drupal\Core\Ajax\AjaxResponse $response
   *   The response, before its attachments are turned into commands.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  protected function withholdUnauthorizedLibraries(AjaxResponse $response, Request $request): void {
    $attachments = $response->getAttachments();
    $libraries = array_values(array_filter((array) ($attachments['library'] ?? []), 'is_string'));
    if (!$libraries) {
      return;
    }
    $page_state = $request->attributes->get('ajax_page_state');
    $already_loaded = is_array($page_state) && !empty($page_state['libraries']) ? explode(',', (string) $page_state['libraries']) : [];
    $site_base = $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';
    $keep = [];
    foreach ($this->libraryFileMap->scriptsFor($libraries, $already_loaded) as $library => $assets) {
      $allowed = TRUE;
      foreach ($assets as $asset) {
        $script = $asset['type'] === 'file'
          ? new ObservedScript(ScriptType::File, ltrim($asset['data'], '/'))
          : (($absolute = ScriptExtractor::resolve($asset['data'], $site_base)) !== NULL ? new ObservedScript(ScriptType::External, ScriptExtractor::normalizeExternal($absolute)) : NULL);
        if ($script !== NULL && !$this->authorizer->decide($script)['allowed']) {
          $allowed = FALSE;
          $this->collector->addRefused($script);
        }
      }
      if ($allowed) {
        $keep[] = $library;
      }
    }
    if (count($keep) !== count($libraries)) {
      $attachments['library'] = $keep;
      $response->setAttachments($attachments);
    }
  }

  /**
   * Removes unauthorized scripts written into the markup of AJAX commands.
   *
   * Drupal's AJAX code inserts the markup of a command through jQuery, which
   * turns each script element in it into one of its own; a browser trusts
   * those under 'strict-dynamic', so the server leaves out what is not
   * authorized, as it does for libraries. Markup without an unauthorized
   * script is sent exactly as it was.
   *
   * @param \Drupal\Core\Ajax\AjaxResponse $response
   *   The response.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  protected function withholdUnauthorizedMarkupScripts(AjaxResponse $response, Request $request): void {
    $changed = [];
    foreach ($this->markupScripts($response, $request) as [$index, $element, $script, $markup]) {
      if ($this->authorizer->decide($script)['allowed']) {
        continue;
      }
      $element->parentNode?->removeChild($element);
      $this->collector->addRefused($script);
      $changed[$index] = $markup;
    }
    if (!$changed) {
      return;
    }
    $commands = &$response->getCommands();
    foreach ($changed as $index => $markup) {
      $commands[$index]['data'] = (new HTML5(['disable_html_ns' => TRUE]))->saveHTML($markup);
    }
  }

  /**
   * Finds the script elements in the markup of AJAX commands.
   *
   * @param \Drupal\Core\Ajax\AjaxResponse $response
   *   The response.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return list<array{0: int, 1: \DOMElement, 2: \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript, 3: \DOMDocumentFragment}>
   *   The command index, the element, the script, and the parsed markup of
   *   the command the element is in.
   */
  protected function markupScripts(AjaxResponse $response, Request $request): array {
    $site_base = $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';
    // Relative sources resolve against the page the markup is inserted into.
    $referer = (string) $request->headers->get('Referer', '');
    $document_url = str_starts_with($referer, $site_base) ? $referer : $request->getUri();
    $found = [];
    foreach ($response->getCommands() as $index => $command) {
      $data = $command['data'] ?? NULL;
      if (!is_string($data) || stripos($data, '<script') === FALSE) {
        continue;
      }
      $markup = (new HTML5(['disable_html_ns' => TRUE, 'encoding' => 'UTF-8']))->loadHTMLFragment($data);
      $elements = $markup->ownerDocument !== NULL ? (new \DOMXPath($markup->ownerDocument))->query('.//script', $markup) : FALSE;
      foreach ($elements ?: [] as $element) {
        if ($element instanceof \DOMElement && ($script = $this->extractor->fromElement($element, $document_url, $site_base)) !== NULL) {
          $found[] = [(int) $index, $element, $script, $markup];
        }
      }
    }
    return $found;
  }

}
