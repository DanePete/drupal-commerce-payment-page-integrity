<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\Core\Language\LanguageManagerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Makes the scheduled check's HTTP requests, with hard limits.
 *
 * Every request has connect and total timeouts and a body size cap, sends no
 * cookies, and follows no redirect it has not checked. Requests to this site
 * go to the configured storefront base URL only. Requests anywhere else pass
 * through UrlGuard and are pinned to the vetted address.
 */
class RemoteFetcher {

  /**
   * Largest page body read, in bytes.
   */
  public const int MAX_PAGE_BYTES = 5242880;

  /**
   * Largest script body read, in bytes.
   */
  public const int MAX_SCRIPT_BYTES = 3145728;

  /**
   * Redirects followed for an external script.
   */
  public const int MAX_REDIRECTS = 3;

  /**
   * The User-Agent of a current desktop browser.
   *
   * Skimmers commonly serve clean code to anything that looks like a bot, so
   * the check does not announce itself; requests to this site are still
   * recognizable to the site itself by the probe cookie.
   */
  public const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

  /**
   * Returns the headers a browser sends when it opens a page.
   *
   * @return array<string, string>
   *   Headers.
   */
  public static function documentHeaders(): array {
    return [
      'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
      'Sec-Fetch-Dest' => 'document',
      'Sec-Fetch-Mode' => 'navigate',
      'Sec-Fetch-Site' => 'none',
      'Sec-Fetch-User' => '?1',
      'Upgrade-Insecure-Requests' => '1',
    ];
  }

  /**
   * Returns the headers a browser sends when a page loads a script.
   *
   * @param string $page_url
   *   The page that references the script.
   * @param bool $same_site
   *   Whether the script is on the page's own site.
   *
   * @return array<string, string>
   *   Headers.
   */
  public static function scriptHeaders(string $page_url, bool $same_site): array {
    return [
      'Accept' => '*/*',
      'Referer' => $page_url,
      'Sec-Fetch-Dest' => 'script',
      'Sec-Fetch-Mode' => 'no-cors',
      'Sec-Fetch-Site' => $same_site ? 'same-origin' : 'cross-site',
    ];
  }

  /**
   * Constructs a RemoteFetcher.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The module's HTTP client.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\UrlGuard $urlGuard
   *   The URL guard.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager, for the Accept-Language a customer would send.
   */
  public function __construct(
    #[Autowire(service: 'commerce_payment_page_integrity.http_client')]
    protected ClientInterface $httpClient,
    protected UrlGuard $urlGuard,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Fetches a URL on this site, without following redirects.
   *
   * @param string $url
   *   An absolute URL under the storefront base URL.
   * @param array<string, string> $headers
   *   Extra request headers.
   * @param int $max_bytes
   *   The body size cap.
   *
   * @throws \Drupal\commerce_payment_page_integrity\Monitor\FetchException
   */
  public function fetchSite(string $url, array $headers = [], int $max_bytes = self::MAX_PAGE_BYTES): FetchResult {
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], TRUE)) {
      throw new FetchException('Only http and https URLs are fetched.');
    }
    return $this->request($url, $headers, $max_bytes, []);
  }

  /**
   * Fetches an external script URL after vetting each hop.
   *
   * @param string $url
   *   The absolute https URL.
   * @param string $page_url
   *   The payment page that references it, sent as the Referer.
   *
   * @throws \Drupal\commerce_payment_page_integrity\Monitor\FetchException
   */
  public function fetchExternal(string $url, string $page_url = ''): FetchResult {
    if (!function_exists('curl_init')) {
      // Without cURL the connection cannot be pinned to the vetted address.
      throw new FetchException('External scripts are only fetched when the PHP curl extension is available.');
    }
    for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
      $target = $this->urlGuard->check($url);
      $resolve = $target['host'] . ':' . $target['port'] . ':' . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip']);
      $result = $this->request($url, $page_url !== '' ? self::scriptHeaders($page_url, FALSE) : [], self::MAX_SCRIPT_BYTES, [CURLOPT_RESOLVE => [$resolve]]);
      if ($result->status < 300 || $result->status >= 400 || empty($result->headers['location'][0])) {
        return $result;
      }
      $next = ScriptExtractor::resolve($result->headers['location'][0], $url);
      if ($next === NULL) {
        throw new FetchException('The script redirects to an unusable location.');
      }
      $url = $next;
    }
    throw new FetchException('The script redirects too many times.');
  }

  /**
   * Sends one GET request.
   *
   * @param string $url
   *   The URL.
   * @param array<string, string> $headers
   *   Extra headers.
   * @param int $max_bytes
   *   The body size cap.
   * @param array<int, mixed> $curl
   *   cURL options.
   *
   * @throws \Drupal\commerce_payment_page_integrity\Monitor\FetchException
   */
  protected function request(string $url, array $headers, int $max_bytes, array $curl): FetchResult {
    $sink = new CappedStream($max_bytes);
    $options = [
      'headers' => $headers + [
        'User-Agent' => self::USER_AGENT,
        'Accept-Language' => $this->languageManager->getDefaultLanguage()->getId() . ',en;q=0.5',
      ],
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'cookies' => FALSE,
      'connect_timeout' => 5,
      'timeout' => 20,
      'decode_content' => TRUE,
      'sink' => $sink,
    ];
    if ($curl) {
      $options['curl'] = $curl;
    }
    try {
      $response = $this->httpClient->request('GET', $url, $options);
    }
    catch (GuzzleException $e) {
      throw new FetchException($sink->exceeded() ? 'The response is larger than the limit.' : 'The request failed: ' . $e->getMessage(), 0, $e);
    }
    $body = $response->getBody();
    if ($body->isSeekable()) {
      $body->rewind();
    }
    $content = Utils::copyToString($body, $max_bytes + 1);
    if ($sink->exceeded() || strlen($content) > $max_bytes) {
      throw new FetchException('The response is larger than the limit.');
    }
    $result_headers = [];
    foreach ($response->getHeaders() as $name => $values) {
      $result_headers[strtolower((string) $name)] = array_values(array_map('strval', $values));
    }
    return new FetchResult($url, $response->getStatusCode(), $result_headers, $content);
  }

}
