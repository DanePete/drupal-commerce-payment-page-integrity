<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\commerce_payment_page_integrity\Privacy\Redactor;
use Masterminds\HTML5;

/**
 * Finds the scripts a browser would execute in a payment page document.
 *
 * Parses with an HTML5-conformant parser rather than a regular expression so
 * that the script set matches what a browser builds, including scripts whose
 * markup a pattern would miss. Inline content is hashed byte for byte, which
 * is exactly what a CSP hash-source matches.
 */
class ScriptExtractor {

  /**
   * MIME types a browser treats as classic JavaScript.
   *
   * @see https://html.spec.whatwg.org/multipage/scripting.html#prepare-the-script-element
   * @see https://mimesniff.spec.whatwg.org/#javascript-mime-type
   */
  private const array JAVASCRIPT_TYPES = [
    'application/ecmascript',
    'application/javascript',
    'application/x-ecmascript',
    'application/x-javascript',
    'text/ecmascript',
    'text/javascript',
    'text/javascript1.0',
    'text/javascript1.1',
    'text/javascript1.2',
    'text/javascript1.3',
    'text/javascript1.4',
    'text/javascript1.5',
    'text/jscript',
    'text/livescript',
    'text/x-ecmascript',
    'text/x-javascript',
  ];

  /**
   * Script types that are not JavaScript but are still governed by CSP.
   */
  private const array POLICY_GOVERNED_TYPES = ['module', 'importmap', 'speculationrules'];

  /**
   * Length of the redacted excerpt kept for an inline script.
   */
  private const int EXCERPT_LENGTH = 300;

  /**
   * Extracts the executable scripts from a document.
   *
   * @param string $html
   *   The complete document as delivered to the browser.
   * @param string $document_url
   *   The absolute URL of the document, used to resolve relative sources.
   * @param string|list<string> $site_base_url
   *   The absolute base URL of this site, with its base path, optionally
   *   followed by other bases that serve its files (a CDN). A source under
   *   one of them is a local file; anything else is external.
   *
   * @return \Drupal\commerce_payment_page_integrity\Inventory\ExtractionResult
   *   The scripts in document order, and the count of inline event handlers.
   */
  public function extract(string $html, string $document_url, string|array $site_base_url): ExtractionResult {
    $scripts = [];
    $handlers = 0;
    if (trim($html) === '') {
      return new ExtractionResult([], 0);
    }

    $parser = new HTML5(['disable_html_ns' => TRUE, 'encoding' => 'UTF-8']);
    // The parser reports recoverable markup errors through its own error
    // list; a malformed page still yields the elements a browser would build.
    $document = $parser->loadHTML($html);

    foreach ($document->getElementsByTagName('script') as $element) {
      if (!$this->isExecutable(strtolower(trim($element->getAttribute('type'))))) {
        continue;
      }
      $src = trim($element->getAttribute('src'));
      if ($src !== '') {
        $script = $this->fromSource($src, $document_url, $site_base_url);
        if ($script) {
          $scripts[$script->key()] = $script;
        }
        continue;
      }
      $content = $element->textContent;
      if (trim($content) === '') {
        continue;
      }
      $hash = Integrity::hash($content);
      $excerpt = Redactor::text((string) preg_replace('/\s+/', ' ', trim($content)), self::EXCERPT_LENGTH);
      $script = new ObservedScript(ScriptType::Inline, $hash, $hash, $excerpt);
      $scripts[$script->key()] = $script;
    }

    // Inline event handlers and javascript: URLs are script too. A nonce-based
    // policy blocks them, so they are counted for the page check rather than
    // inventoried one by one.
    $xpath = new \DOMXPath($document);
    $lower = 'translate(%s, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")';
    $nodes = $xpath->query('//@*[starts-with(' . sprintf($lower, 'name()') . ', "on")] | //@href[starts-with(normalize-space(' . sprintf($lower, '.') . '), "javascript:")]');
    if ($nodes !== FALSE) {
      $handlers = $nodes->length;
    }

    return new ExtractionResult(array_values($scripts), $handlers);
  }

  /**
   * Builds an observed script from a src attribute.
   *
   * @param string $src
   *   The attribute value.
   * @param string $document_url
   *   The document URL.
   * @param string|list<string> $site_base_url
   *   The site base URL, or it followed by other bases that serve its files.
   */
  public function fromSource(string $src, string $document_url, string|array $site_base_url): ?ObservedScript {
    $absolute = self::resolve($src, $document_url);
    if ($absolute === NULL) {
      return NULL;
    }
    // The site's own URL first, then any host serving its files (a CDN the
    // file URL generator points at), so a rewritten local file is still the
    // same local file.
    foreach ((array) $site_base_url as $base) {
      $local_path = self::localPath($absolute, (string) $base);
      if ($local_path !== NULL) {
        return new ObservedScript(ScriptType::File, $local_path, NULL, NULL, $absolute);
      }
    }
    return new ObservedScript(ScriptType::External, self::normalizeExternal($absolute), NULL, NULL, $absolute);
  }

  /**
   * Whether a script type attribute value makes the element executable.
   *
   * @param string $type
   *   The lowercased, trimmed type attribute.
   */
  protected function isExecutable(string $type): bool {
    if ($type === '' || in_array($type, self::POLICY_GOVERNED_TYPES, TRUE)) {
      return TRUE;
    }
    // Parameters such as charset do not change the essence.
    $essence = trim(explode(';', $type, 2)[0]);
    return in_array($essence, self::JAVASCRIPT_TYPES, TRUE);
  }

  /**
   * Resolves a possibly relative URL against a base URL.
   *
   * @param string $reference
   *   The URL as written in the page.
   * @param string $base
   *   The absolute base.
   *
   * @return string|null
   *   The absolute http(s) URL, or NULL for anything else.
   */
  public static function resolve(string $reference, string $base): ?string {
    $reference = trim($reference);
    if ($reference === '' || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
      return NULL;
    }
    $base_parts = parse_url($base);
    if (!$base_parts || empty($base_parts['scheme']) || empty($base_parts['host'])) {
      return NULL;
    }
    $origin = $base_parts['scheme'] . '://' . $base_parts['host'] . (isset($base_parts['port']) ? ':' . $base_parts['port'] : '');

    if (str_starts_with($reference, '//')) {
      $absolute = $base_parts['scheme'] . ':' . $reference;
    }
    elseif (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $reference)) {
      $absolute = $reference;
    }
    elseif (str_starts_with($reference, '/')) {
      $absolute = $origin . $reference;
    }
    else {
      $base_path = $base_parts['path'] ?? '/';
      $directory = substr($base_path, 0, (int) strrpos($base_path, '/') + 1);
      $absolute = $origin . ($directory ?: '/') . $reference;
    }

    $parts = parse_url($absolute);
    if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE)) {
      return NULL;
    }
    // Collapse dot segments so /a/../b and /b are the same script.
    $path = self::removeDotSegments($parts['path'] ?? '/');
    $result = strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    if (isset($parts['query']) && $parts['query'] !== '') {
      $result .= '?' . $parts['query'];
    }
    return $result;
  }

  /**
   * Returns the web-root-relative path of a URL on this site, if it is one.
   *
   * @param string $absolute_url
   *   An absolute URL.
   * @param string $site_base_url
   *   The site base URL, including any base path.
   */
  public static function localPath(string $absolute_url, string $site_base_url): ?string {
    $url = parse_url($absolute_url);
    $site = parse_url($site_base_url);
    if (!$url || !$site || empty($url['host']) || empty($site['host'])) {
      return NULL;
    }
    $default_port = static fn (array $parts): int => (int) ($parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80));
    if (strtolower($url['host']) !== strtolower($site['host']) || $default_port($url) !== $default_port($site)) {
      return NULL;
    }
    $base_path = rtrim($site['path'] ?? '', '/') . '/';
    $path = $url['path'] ?? '/';
    if (!str_starts_with($path, $base_path)) {
      return NULL;
    }
    $relative = rawurldecode(substr($path, strlen($base_path)));
    if ($relative === '' || str_contains($relative, "\0")) {
      return NULL;
    }
    return $relative;
  }

  /**
   * Normalizes an external script URL for use as its identifier.
   *
   * The query string is kept because vendors use it to select behavior; the
   * fragment never reaches the server and is dropped.
   *
   * @param string $absolute_url
   *   An absolute URL from resolve().
   */
  public static function normalizeExternal(string $absolute_url): string {
    $hash_position = strpos($absolute_url, '#');
    return $hash_position === FALSE ? $absolute_url : substr($absolute_url, 0, $hash_position);
  }

  /**
   * Removes dot segments from a URL path (RFC 3986 section 5.2.4).
   *
   * @param string $path
   *   The path.
   */
  private static function removeDotSegments(string $path): string {
    $output = [];
    foreach (explode('/', $path) as $segment) {
      if ($segment === '.') {
        continue;
      }
      if ($segment === '..') {
        if (count($output) > 1) {
          array_pop($output);
        }
        continue;
      }
      $output[] = $segment;
    }
    $result = implode('/', $output);
    if ((str_ends_with($path, '/.') || str_ends_with($path, '/..')) && !str_ends_with($result, '/')) {
      $result .= '/';
    }
    return str_starts_with($result, '/') ? $result : '/' . $result;
  }

}
