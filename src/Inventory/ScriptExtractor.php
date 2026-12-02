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
   * How many srcdoc frames deep scripts are looked for.
   */
  private const int MAX_SRCDOC_DEPTH = 3;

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
    return $this->extractDocument($html, $document_url, $site_base_url, 0);
  }

  /**
   * Extracts the executable scripts from a document or a srcdoc frame.
   *
   * @param string $html
   *   The markup.
   * @param string $document_url
   *   The URL relative sources resolve against when no base element says
   *   otherwise.
   * @param string|list<string> $site_base_url
   *   The site base URL, or it followed by other bases that serve its files.
   * @param int $depth
   *   How many srcdoc frames deep this document is.
   */
  protected function extractDocument(string $html, string $document_url, string|array $site_base_url, int $depth): ExtractionResult {
    $scripts = [];
    $handlers = 0;
    if (trim($html) === '') {
      return new ExtractionResult([], 0);
    }

    $parser = new HTML5(['disable_html_ns' => TRUE, 'encoding' => 'UTF-8']);
    // The parser reports recoverable markup errors through its own error
    // list; a malformed page still yields the elements a browser would build.
    $document = $parser->loadHTML($html);

    // The first base element with an href sets what every relative source
    // resolves against, so one injected <base> would move all of Drupal's
    // root-relative scripts to another host.
    foreach ($document->getElementsByTagName('base') as $base) {
      if ($base->hasAttribute('href')) {
        $document_url = self::resolve($base->getAttribute('href'), $document_url) ?? $document_url;
        break;
      }
    }

    foreach ($document->getElementsByTagName('script') as $element) {
      $script = $this->fromElement($element, $document_url, $site_base_url);
      if ($script) {
        $scripts[$script->key()] = $script;
      }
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

    // A srcdoc frame is a document of this origin that inherits this page's
    // policy, and its scripts can reach the payment form in this one.
    if ($depth < self::MAX_SRCDOC_DEPTH) {
      foreach ($document->getElementsByTagName('iframe') as $frame) {
        if ($frame->hasAttribute('srcdoc')) {
          $nested = $this->extractDocument($frame->getAttribute('srcdoc'), $document_url, $site_base_url, $depth + 1);
          foreach ($nested->scripts as $script) {
            $scripts[$script->key()] ??= $script;
          }
          $handlers += $nested->inlineHandlers;
        }
      }
    }

    return new ExtractionResult(array_values($scripts), $handlers);
  }

  /**
   * Builds an observed script from a script element, if a browser runs it.
   *
   * @param \DOMElement $element
   *   The script element.
   * @param string $document_url
   *   The URL relative sources resolve against.
   * @param string|list<string> $site_base_url
   *   The site base URL, or it followed by other bases that serve its files.
   */
  public function fromElement(\DOMElement $element, string $document_url, string|array $site_base_url): ?ObservedScript {
    if (!$this->isExecutable(strtolower(trim($element->getAttribute('type'))))) {
      return NULL;
    }
    // An SVG script loads its source from href (or the older xlink:href) and
    // ignores src.
    $src = self::inSvg($element)
      ? (trim($element->getAttribute('href')) ?: trim($element->getAttribute('xlink:href')))
      : trim($element->getAttribute('src'));
    if ($src !== '') {
      return $this->fromSource($src, $document_url, $site_base_url) ?? self::fromDataUrl($src);
    }
    $content = $element->textContent;
    if (trim($content) === '') {
      return NULL;
    }
    $hash = Integrity::hash($content);
    $excerpt = Redactor::text((string) preg_replace('/\s+/', ' ', trim($content)), self::EXCERPT_LENGTH);
    return new ObservedScript(ScriptType::Inline, $hash, $hash, $excerpt);
  }

  /**
   * Whether a script element is inside SVG content.
   *
   * @param \DOMElement $element
   *   The script element.
   */
  protected static function inSvg(\DOMElement $element): bool {
    for ($node = $element->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
      $name = strtolower($node->localName ?? $node->nodeName);
      if ($name === 'foreignobject') {
        return FALSE;
      }
      if ($name === 'svg') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds an observed script from a data: URL source.
   *
   * The script's whole code is in its address, so it is inventoried like an
   * inline script: by the hash of the code, with a redacted excerpt.
   *
   * @param string $src
   *   The src attribute.
   */
  protected static function fromDataUrl(string $src): ?ObservedScript {
    $src = str_replace(["\t", "\n", "\r"], '', trim($src, "\x00..\x20"));
    if (!preg_match('/^data:([^,]*),(.*)$/is', $src, $matches)) {
      return NULL;
    }
    $content = rawurldecode($matches[2]);
    if (str_ends_with(strtolower(trim($matches[1])), ';base64')) {
      $decoded = base64_decode((string) preg_replace('/[\t\n\f\r ]+/', '', $content), TRUE);
      $content = $decoded === FALSE ? $content : $decoded;
    }
    $hash = Integrity::hash($content);
    $excerpt = Redactor::text('src=data: ' . preg_replace('/\s+/', ' ', trim($content)), self::EXCERPT_LENGTH);
    return new ObservedScript(ScriptType::Inline, $hash, $hash, $excerpt);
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
    // As a browser's URL parser does: leading and trailing control
    // characters and spaces go, tabs and new lines go wherever they are, and
    // any other control character is percent-encoded. Refusing such a URL
    // instead would let a script hide by splitting its address.
    $reference = str_replace(["\t", "\n", "\r"], '', trim($reference, "\x00..\x20"));
    if ($reference === '') {
      return NULL;
    }
    $reference = (string) preg_replace_callback('/[\x00-\x1F\x7F]/', static fn (array $match): string => rawurlencode($match[0]), $reference);
    // In an http(s) URL a backslash before the query is a slash, so
    // "/\host/x.js" is another host's script. URLs of other schemes are
    // refused below anyway.
    $query_at = strcspn($reference, '?#');
    $reference = str_replace('\\', '/', substr($reference, 0, $query_at)) . substr($reference, $query_at);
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
