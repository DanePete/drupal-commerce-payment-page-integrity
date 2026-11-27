<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint;
use Drupal\commerce_payment_page_integrity\Report\InvalidReportException;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\commerce_payment_page_integrity\Report\ViolationReportParser;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\PrivateKey;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives Content-Security-Policy violation reports from browsers.
 *
 * Anyone can post here, so every step is defensive and cheap before the next:
 * the signed page ID is checked before anything else, the declared size and
 * media type before the body is read, the rate limits before parsing, and the
 * body is read with a hard cap. Responses carry no body and set no cookie.
 */
class ReportController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * The flood event counting reports per client.
   */
  private const string CLIENT_EVENT = 'commerce_payment_page_integrity.report_client';

  /**
   * The flood event counting reports in total.
   */
  private const string GLOBAL_EVENT = 'commerce_payment_page_integrity.report_global';

  /**
   * Constructs a ReportController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint $endpoint
   *   The report endpoint.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationReportParser $parser
   *   The report parser.
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationRecorder $recorder
   *   The report recorder.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\PrivateKey $privateKey
   *   The site private key, used to pseudonymize client addresses.
   */
  public function __construct(
    protected ReportEndpoint $endpoint,
    protected SensitivePageResolver $resolver,
    protected ViolationReportParser $parser,
    protected ViolationRecorder $recorder,
    protected FloodInterface $flood,
    protected ConfigFactoryInterface $configFactory,
    protected PrivateKey $privateKey,
  ) {}

  /**
   * Handles one report delivery.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $page_id
   *   The payment page ID from the path.
   * @param string $signature
   *   The signature from the path.
   */
  public function receive(Request $request, string $page_id, string $signature): Response {
    if (!$this->endpoint->verify($page_id, $signature)) {
      return $this->respond(404);
    }
    $page = $this->resolver->get($page_id);
    if ($page === NULL) {
      return $this->respond(404);
    }
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $max_bytes = max(1024, (int) $settings->get('reporting.max_body_bytes'));
    $length = $request->headers->get('Content-Length');
    if ($length !== NULL && (!ctype_digit($length) || (int) $length > $max_bytes)) {
      return $this->respond(413);
    }
    $content_type = (string) $request->headers->get('Content-Type', '');
    if (!in_array(ViolationReportParser::mediaType($content_type), ViolationReportParser::CONTENT_TYPES, TRUE)) {
      return $this->respond(415);
    }

    // Client addresses are only ever stored as a keyed hash, and only in the
    // flood table, for the length of the window.
    $client = substr(hash_hmac('sha256', self::clientNetwork((string) $request->getClientIp()), $this->privateKey->get()), 0, 32);
    $client_limit = max(1, (int) $settings->get('reporting.client_limit'));
    $global_limit = max(1, (int) $settings->get('reporting.global_limit'));
    if (!$this->flood->isAllowed(self::CLIENT_EVENT, $client_limit, 60, $client) || !$this->flood->isAllowed(self::GLOBAL_EVENT, $global_limit, 60, 'all')) {
      return $this->respond(429, ['Retry-After' => '60']);
    }
    $this->flood->register(self::CLIENT_EVENT, 60, $client);
    $this->flood->register(self::GLOBAL_EVENT, 60, 'all');

    $stream = $request->getContent(TRUE);
    $body = stream_get_contents($stream, $max_bytes + 1);
    if ($body === FALSE || $body === '') {
      return $this->respond(400);
    }
    if (strlen($body) > $max_bytes) {
      return $this->respond(413);
    }

    try {
      $parsed = $this->parser->parse($body, $content_type, $request->getHost());
    }
    catch (InvalidReportException $e) {
      return $this->respond($e->getCode() ?: 400);
    }
    $this->recorder->record($page, $parsed['reports'], $request->getSchemeAndHttpHost() . $request->getBasePath() . '/', $client);
    return $this->respond(204);
  }

  /**
   * Returns the network a client address is counted under.
   *
   * One IPv6 subscriber is usually given a whole /64, so counting each of its
   * addresses separately would give a single sender billions of allowances.
   *
   * @param string $address
   *   The client address.
   */
  public static function clientNetwork(string $address): string {
    $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($address) : FALSE;
    if ($packed === FALSE || strlen($packed) !== 16 || str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
      return $address;
    }
    return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
  }

  /**
   * Builds an empty, uncacheable response.
   *
   * @param int $status
   *   The status code.
   * @param array<string, string> $headers
   *   Extra headers.
   */
  protected function respond(int $status, array $headers = []): Response {
    return new Response('', $status, $headers + ['Cache-Control' => 'no-store']);
  }

}
