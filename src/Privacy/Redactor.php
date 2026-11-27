<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Privacy;

/**
 * Keeps cardholder and personal data out of what this module stores.
 *
 * A skimmer that is blocked by the policy is reported with the URL it tried
 * to reach, and that URL routinely carries the stolen card number in its path
 * or query string. Inline scripts and script samples can carry customer data
 * too. Storing any of it would put the Drupal database in scope for cardholder
 * data, so everything taken from a report or a page passes through here.
 */
final class Redactor {

  /**
   * Replaces a run of digits long enough to be a card number.
   *
   * Thirteen to nineteen digits, optionally separated by single spaces, dots,
   * hyphens, slashes, plus signs or underscores, covers every primary account
   * number length and the ways a skimmer splits one into a URL. Shorter runs
   * pass, so order IDs and line numbers stay readable.
   */
  private const string PAN_PATTERN = '/(?<![0-9])(?:[0-9][ .\-\/+_]?){12,18}[0-9](?![0-9])/';

  /**
   * A token that may be an encoded value: base64, base64url or hex.
   */
  private const string ENCODED_PATTERN = '/[A-Za-z0-9+\/_\-%]{16,}={0,2}/';

  /**
   * Email addresses.
   */
  private const string EMAIL_PATTERN = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

  /**
   * Non-network schemes that are reported as a scheme only.
   */
  private const array SCHEME_ONLY = [
    'data',
    'blob',
    'filesystem',
    'about',
    'javascript',
    'chrome-extension',
    'moz-extension',
    'safari-extension',
    'safari-web-extension',
    'ms-browser-extension',
    'edge-extension',
    'chrome',
    'resource',
    'webpack',
  ];

  /**
   * Redacts and truncates free text.
   *
   * @param string $text
   *   The untrusted text.
   * @param int $max_length
   *   The longest result, in characters.
   */
  public static function text(string $text, int $max_length): string {
    // Invalid UTF-8 cannot be stored or displayed safely.
    if (!mb_check_encoding($text, 'UTF-8')) {
      $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    $text = (string) preg_replace(self::PAN_PATTERN, '[number removed]', $text);
    // Stolen data usually travels encoded: a token that decodes to something
    // holding a card number is removed as a whole.
    $text = (string) preg_replace_callback(self::ENCODED_PATTERN, static fn (array $match): string => self::hidesCardNumber($match[0]) ? '[encoded number removed]' : $match[0], $text);
    $text = (string) preg_replace(self::EMAIL_PATTERN, '[email removed]', $text);
    if (mb_strlen($text) > $max_length) {
      $text = mb_substr($text, 0, max(0, $max_length - 1)) . '…';
    }
    return $text;
  }

  /**
   * Reduces a URL to what is safe and useful to store.
   *
   * Keeps the scheme, host, port and path; drops user information, the query
   * string and the fragment, and redacts card-number-like digit runs in the
   * path. Non-network URLs are reduced to their scheme.
   *
   * @param string $url
   *   The untrusted URL.
   * @param int $max_length
   *   The longest result, in characters.
   *
   * @return string|null
   *   The reduced URL, or NULL when the value is not a usable URL.
   */
  public static function url(string $url, int $max_length = 512): ?string {
    $url = trim($url);
    if ($url === '' || strlen($url) > 8192) {
      return NULL;
    }
    if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $matches)) {
      $scheme = strtolower($matches[1]);
      if (in_array($scheme, self::SCHEME_ONLY, TRUE)) {
        return $scheme;
      }
    }
    $parts = parse_url($url);
    if ($parts === FALSE || empty($parts['scheme']) || empty($parts['host'])) {
      return NULL;
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https', 'ws', 'wss'], TRUE)) {
      return $scheme;
    }
    $host = strtolower($parts['host']);
    if (!preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9.\-]+)$/', $host)) {
      return NULL;
    }
    $result = $scheme . '://' . $host;
    if (isset($parts['port'])) {
      $result .= ':' . $parts['port'];
    }
    $path = $parts['path'] ?? '';
    $result .= self::text($path, $max_length);
    if (mb_strlen($result) > $max_length) {
      $result = mb_substr($result, 0, $max_length - 1) . '…';
    }
    return $result;
  }

  /**
   * Checks whether a reduced URL or keyword comes from a browser extension.
   *
   * Extensions inject scripts into every page and trigger violations the
   * merchant can do nothing about, so those are recorded but never alerted.
   *
   * @param string $value
   *   A value returned by url(), or a report keyword.
   */
  public static function isBrowserNoise(string $value): bool {
    return in_array($value, [
      'chrome-extension',
      'moz-extension',
      'safari-extension',
      'safari-web-extension',
      'ms-browser-extension',
      'edge-extension',
      'chrome',
      'resource',
      'webpack',
    ], TRUE);
  }

  /**
   * Whether a token decodes to text holding a card-number-like digit run.
   *
   * @param string $token
   *   A token of base64, base64url, hex or percent-encoded characters.
   */
  public static function hidesCardNumber(string $token): bool {
    // A path segment is as likely to be the encoded value as the whole run.
    $parts = array_filter(explode('/', $token), static fn (string $part): bool => strlen($part) >= 12);
    foreach (array_unique([$token, ...$parts]) as $part) {
      $candidates = [rawurldecode($part)];
      $base64 = strtr(rtrim($part, '='), '-_', '+/');
      $decoded = base64_decode($base64 . str_repeat('=', (4 - strlen($base64) % 4) % 4), TRUE);
      if ($decoded !== FALSE) {
        $candidates[] = $decoded;
      }
      if (strlen($part) % 2 === 0 && ctype_xdigit($part)) {
        $hex = hex2bin($part);
        if ($hex !== FALSE) {
          $candidates[] = $hex;
        }
      }
      foreach ($candidates as $candidate) {
        if ($candidate !== $part && preg_match(self::PAN_PATTERN, $candidate)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

}
