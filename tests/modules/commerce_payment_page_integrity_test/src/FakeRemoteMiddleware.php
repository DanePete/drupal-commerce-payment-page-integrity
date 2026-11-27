<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test;

use Drupal\Core\State\StateInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Serves canned responses for example.test hosts.
 *
 * State "commerce_payment_page_integrity_test.remote" maps a URL to
 * [status, headers, body]. Unknown example.test URLs answer 404. Every
 * request to an example.test host is recorded in
 * "commerce_payment_page_integrity_test.requests".
 */
class FakeRemoteMiddleware {

  /**
   * Constructs a FakeRemoteMiddleware.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Returns the middleware.
   */
  public function __invoke(): callable {
    return function (callable $handler): callable {
      return function (RequestInterface $request, array $options) use ($handler) {
        $host = $request->getUri()->getHost();
        if (!str_ends_with($host, 'example.test')) {
          return $handler($request, $options);
        }
        $url = (string) $request->getUri();
        $log = (array) $this->state->get('commerce_payment_page_integrity_test.requests', []);
        $log[] = $url;
        $this->state->set('commerce_payment_page_integrity_test.requests', $log);
        $responses = (array) $this->state->get('commerce_payment_page_integrity_test.remote', []);
        [$status, $headers, $body] = $responses[$url] ?? [404, [], ''];
        $response = new Response($status, $headers, $body);
        if (isset($options['sink']) && $options['sink'] instanceof StreamInterface) {
          $options['sink']->write($body);
        }
        return Create::promiseFor($response);
      };
    };
  }

}
