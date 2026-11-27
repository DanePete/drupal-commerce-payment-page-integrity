<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response sink that refuses to grow past a size limit.
 *
 * The cURL handler writes the body through StreamInterface::write(), and a
 * short write makes it abort the transfer, so an oversized or endless
 * response stops at the limit instead of filling memory.
 */
final class CappedStream implements StreamInterface {

  use StreamDecoratorTrait;

  /**
   * Whether a write was refused because of the limit.
   */
  private bool $exceeded = FALSE;

  /**
   * The decorated stream.
   */
  private StreamInterface $stream;

  /**
   * Constructs a CappedStream.
   *
   * @param int $limit
   *   The largest body accepted, in bytes.
   */
  public function __construct(
    private readonly int $limit,
  ) {
    $resource = fopen('php://temp', 'r+');
    if ($resource === FALSE) {
      throw new \RuntimeException('A temporary stream could not be opened.');
    }
    $this->stream = Utils::streamFor($resource);
  }

  /**
   * {@inheritdoc}
   */
  public function write(string $string): int {
    if ((int) $this->stream->getSize() + strlen($string) > $this->limit) {
      $this->exceeded = TRUE;
      return 0;
    }
    return $this->stream->write($string);
  }

  /**
   * Whether the limit was reached.
   */
  public function exceeded(): bool {
    return $this->exceeded;
  }

}
