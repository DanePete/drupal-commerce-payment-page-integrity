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
   * Elements whose content a browser reads as text in HTML content.
   */
  private const array RAW_TEXT_ELEMENTS = [
    'iframe',
    'noembed',
    'noframes',
    'noscript',
    'style',
    'textarea',
    'title',
    'xmp',
  ];

  /**
   * Attributes whose javascript: URL runs as script.
   */
  private const array URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'data', 'xlink:href'];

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

    $elements = $document->getElementsByTagName('script');
    foreach ($elements as $element) {
      foreach ($this->scriptsFromElement($element, $document_url, $site_base_url) as $script) {
        $scripts[$script->key()] = $script;
      }
    }
    $unparsed = self::unparsedScripts($html, $elements);

    // Inline event handlers and javascript: URLs are script too. A nonce-based
    // policy blocks them, so they are counted for the page check rather than
    // inventoried one by one. A browser drops leading controls and spaces and
    // every tab and new line from a URL before reading its scheme.
    $attributes = (new \DOMXPath($document))->query('//@*');
    foreach ($attributes ?: [] as $attribute) {
      $name = strtolower($attribute->nodeName);
      if (str_starts_with($name, 'on')) {
        $handlers++;
      }
      elseif (in_array($name, self::URL_ATTRIBUTES, TRUE)) {
        $value = str_replace(["\t", "\n", "\r"], '', ltrim((string) $attribute->nodeValue, "\x00..\x20"));
        if (strncasecmp($value, 'javascript:', 11) === 0) {
          $handlers++;
        }
      }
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
          $unparsed += $nested->unparsedScripts;
        }
      }
    }

    return new ExtractionResult(array_values($scripts), $handlers, $unparsed);
  }

  /**
   * Counts the scripts a browser builds that the parser did not build alike.
   *
   * The HTML5 parser used here does not build every document exactly as a
   * browser does: it reads noscript as markup, where a browser with scripting
   * reads raw text; it keeps SVG's style element raw; it ends some raw text
   * and comments elsewhere. Each difference can hide a script a browser runs.
   * So the markup is also read with the HTML tokenizer's own rules for where
   * comments, raw text and script content end, and every script start tag
   * found that way must match a script element the parser built: the same
   * type, sources and content. One that matches none is a script the
   * inventory has not seen as the browser will run it.
   *
   * Comments (a commented-out script, an old conditional comment) and the
   * content of raw text elements (a script tag shown in a textarea) hold no
   * scripts, as in a browser. After an svg, math or select element the
   * insertion mode, which this reading does not follow, can decide whether
   * an element's content is raw text, so from there on such content is read
   * as possible markup: that can only find more scripts, never fewer.
   *
   * @param string $markup
   *   The markup as delivered.
   * @param iterable<\DOMNode|\DOMNameSpaceNode> $elements
   *   The script elements the parser built from it.
   */
  public static function unparsedScripts(string $markup, iterable $elements): int {
    if (stripos($markup, '<script') === FALSE) {
      return 0;
    }
    $built = [];
    foreach ($elements as $element) {
      if ($element instanceof \DOMElement) {
        $key = self::scriptSignature($element->getAttribute('type'), $element->getAttribute('src'), $element->getAttribute('href'), $element->getAttribute('xlink:href'), $element->textContent);
        $built[$key] = ($built[$key] ?? 0) + 1;
      }
    }
    $unparsed = 0;
    foreach (self::browserScripts($markup) as $script) {
      $key = self::scriptSignature(...$script);
      if (($built[$key] ?? 0) > 0) {
        $built[$key]--;
      }
      else {
        $unparsed++;
      }
    }
    return $unparsed;
  }

  /**
   * Identifies a script by what decides what it runs.
   *
   * @param string $type
   *   The type attribute.
   * @param string $src
   *   The src attribute.
   * @param string $href
   *   The href attribute.
   * @param string $xlink_href
   *   The xlink:href attribute.
   * @param string $content
   *   The content.
   */
  private static function scriptSignature(string $type, string $src, string $href, string $xlink_href, string $content): string {
    // A browser reads a NUL in script content as the replacement character.
    $content = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\xEF\xBF\xBD"], $content);
    return hash('sha256', serialize([$type, $src, $href, $xlink_href, $content]));
  }

  /**
   * Finds the script start tags of markup as a browser's tokenizer does.
   *
   * @param string $markup
   *   The markup.
   *
   * @return list<array{string, string, string, string, string}>
   *   Per script: type, src, href and xlink:href attributes, and content.
   *
   * @see https://html.spec.whatwg.org/multipage/parsing.html#tokenization
   */
  private static function browserScripts(string $markup): array {
    $m = str_replace(["\r\n", "\r"], "\n", $markup);
    $length = strlen($m);
    $scripts = [];
    // After svg or math, script content may be markup; after those or
    // select, raw text elements may be markup.
    $foreign = FALSE;
    $select = FALSE;
    // Up to here some reading of the markup may differ from the HTML one, so
    // nothing is skipped: every construct is read and may extend the range.
    $unsure = 0;
    $pos = 0;
    while ($pos < $length && ($pos = strpos($m, '<', $pos)) !== FALSE) {
      $certain = $pos >= $unsure;
      $next = $m[$pos + 1] ?? '';

      if (self::isAsciiAlpha($next)) {
        [$name, $attributes, $end, $closed] = self::readTag($m, $pos + 1);
        if (!$closed && $certain) {
          // End of input inside a tag: no element, nothing after it.
          break;
        }
        $foreign = $foreign || $name === 'svg' || $name === 'math';
        $select = $select || $name === 'select';
        if ($name === 'script') {
          $region_end = $closed ? self::scriptEnd($m, $end) : $length;
          $scripts[] = [
            $attributes['type'] ?? '',
            $attributes['src'] ?? '',
            $attributes['href'] ?? '',
            $attributes['xlink:href'] ?? '',
            substr($m, $end, $region_end - $end),
          ];
          $ambiguous = $foreign;
        }
        elseif (in_array($name, self::RAW_TEXT_ELEMENTS, TRUE)) {
          $region_end = $closed ? self::rawTextEnd($m, $end, $name) : $length;
          $ambiguous = $foreign || $select;
        }
        elseif ($name === 'plaintext') {
          $region_end = $length;
          $ambiguous = $foreign || $select;
        }
        else {
          $region_end = $end;
          $ambiguous = FALSE;
        }
        if ($certain && !$ambiguous) {
          $pos = $region_end;
          continue;
        }
        $unsure = max($unsure, $region_end);
        $pos = $certain ? $end : $pos + 1;
        continue;
      }

      if (substr($m, $pos, 4) === '<!--') {
        $comment_end = self::commentEnd($m, $pos);
        if ($certain) {
          $pos = $comment_end;
          continue;
        }
        $unsure = max($unsure, $comment_end);
        $pos++;
        continue;
      }

      if ($next === '/' && self::isAsciiAlpha($m[$pos + 2] ?? '')) {
        // An end tag; its attributes are read as a start tag's are.
        [, , $end, $closed] = self::readTag($m, $pos + 2);
        if (!$closed && $certain) {
          break;
        }
        if ($certain) {
          $pos = $end;
          continue;
        }
        $unsure = max($unsure, $end);
        $pos++;
        continue;
      }

      if ($next === '!' || $next === '?' || $next === '/') {
        if (substr($m, $pos, 3) === '</>') {
          $pos += 3;
          continue;
        }
        // A bogus comment, a doctype, or CDATA, which outside foreign content
        // is a bogus comment too: up to the first ">".
        $gt = strpos($m, '>', $pos + 2);
        $bogus_end = $gt === FALSE ? $length : $gt + 1;
        if ($foreign && substr($m, $pos, 9) === '<![CDATA[') {
          // In foreign content, text up to "]]>".
          $close = strpos($m, ']]>', $pos + 9);
          $unsure = max($unsure, $close === FALSE ? $length : $close + 3);
          $pos++;
          continue;
        }
        if ($certain) {
          $pos = $bogus_end;
          continue;
        }
        $unsure = max($unsure, $bogus_end);
        $pos++;
        continue;
      }

      $pos++;
    }
    return $scripts;
  }

  /**
   * Reads a start or end tag's name and attributes.
   *
   * @param string $m
   *   The markup.
   * @param int $i
   *   The offset of the tag name's first letter.
   *
   * @return array{string, array<string, string>, int, bool}
   *   The lowercased name, the attributes (the first of each name, with
   *   character references decoded), the offset after the tag, and whether
   *   the tag was closed before the end of input.
   */
  private static function readTag(string $m, int $i): array {
    $length = strlen($m);
    $name_end = $i + strcspn($m, "\t\n\f />", $i);
    $name = strtolower(substr($m, $i, $name_end - $i));
    $i = $name_end;
    $attributes = [];
    while (TRUE) {
      $i += strspn($m, "\t\n\f ", $i);
      if ($i >= $length) {
        return [$name, $attributes, $length, FALSE];
      }
      if ($m[$i] === '>') {
        return [$name, $attributes, $i + 1, TRUE];
      }
      if ($m[$i] === '/') {
        $i++;
        continue;
      }
      // An attribute name may start with "=".
      $start = $i++;
      $i += strcspn($m, "\t\n\f />=", $i);
      $attribute = strtolower(substr($m, $start, $i - $start));
      $i += strspn($m, "\t\n\f ", $i);
      $value = '';
      if (($m[$i] ?? '') === '=') {
        $i++;
        $i += strspn($m, "\t\n\f ", $i);
        $quote = $m[$i] ?? '';
        if ($quote === '"' || $quote === "'") {
          $close = strpos($m, $quote, $i + 1);
          if ($close === FALSE) {
            return [$name, $attributes, $length, FALSE];
          }
          $value = substr($m, $i + 1, $close - $i - 1);
          $i = $close + 1;
        }
        elseif ($quote !== '>') {
          $value_end = $i + strcspn($m, "\t\n\f >", $i);
          $value = substr($m, $i, $value_end - $i);
          $i = $value_end;
        }
      }
      $attributes[$attribute] ??= html_entity_decode($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
  }

  /**
   * Returns where a comment that starts at an offset ends.
   *
   * "<!-->" and "<!--->" are complete; otherwise the first "-->" or "--!>"
   * ends it, or the end of input.
   *
   * @param string $m
   *   The markup.
   * @param int $pos
   *   The offset of "<!--".
   */
  private static function commentEnd(string $m, int $pos): int {
    $i = $pos + 4;
    if (($m[$i] ?? '') === '>') {
      return $i + 1;
    }
    if (substr($m, $i, 2) === '->') {
      return $i + 2;
    }
    $dashes = strpos($m, '-->', $i);
    $bang = strpos($m, '--!>', $i);
    if ($dashes !== FALSE && ($bang === FALSE || $dashes <= $bang)) {
      return $dashes + 3;
    }
    return $bang !== FALSE ? $bang + 4 : strlen($m);
  }

  /**
   * Returns where the content of a script element ends.
   *
   * Follows the script data states, including the escaped ("<!--") and
   * double escaped ("<!--<script>") ones, in which an end tag does not end
   * the script.
   *
   * @param string $m
   *   The markup.
   * @param int $i
   *   The offset after the start tag.
   *
   * @return int
   *   The offset of the end tag, or the end of input.
   */
  private static function scriptEnd(string $m, int $i): int {
    $length = strlen($m);
    // 0: script data; 1: escaped; 2: double escaped.
    $state = 0;
    while ($i < $length) {
      $i += strcspn($m, $state === 0 ? '<' : '<-', $i);
      if ($i >= $length) {
        break;
      }
      if ($m[$i] === '-') {
        $dashes = strspn($m, '-', $i);
        $i += $dashes;
        if ($dashes >= 2 && ($m[$i] ?? '') === '>') {
          $state = 0;
          $i++;
        }
        continue;
      }
      if (self::isTagOf($m, $i, '</script')) {
        if ($state !== 2) {
          return $i;
        }
        $state = 1;
        $i += 8;
        continue;
      }
      if ($state === 0 && substr($m, $i, 4) === '<!--') {
        $i += 4;
        $dashes = strspn($m, '-', $i);
        $i += $dashes;
        if (($m[$i] ?? '') === '>') {
          $i++;
        }
        else {
          $state = 1;
        }
        continue;
      }
      if ($state === 1 && self::isTagOf($m, $i, '<script')) {
        $state = 2;
        $i += 7;
        continue;
      }
      $i++;
    }
    return $length;
  }

  /**
   * Returns where the content of a raw text or escapable raw text element ends.
   *
   * @param string $m
   *   The markup.
   * @param int $i
   *   The offset after the start tag.
   * @param string $name
   *   The element name.
   *
   * @return int
   *   The offset of the end tag, or the end of input.
   */
  private static function rawTextEnd(string $m, int $i, string $name): int {
    while (($i = stripos($m, '</' . $name, $i)) !== FALSE) {
      if (self::isTagOf($m, $i, '</' . $name)) {
        return $i;
      }
      $i++;
    }
    return strlen($m);
  }

  /**
   * Whether a tag of a name starts at an offset.
   *
   * @param string $m
   *   The markup.
   * @param int $i
   *   The offset.
   * @param string $opening
   *   The opening, "<name" or "</name", matched without regard to case.
   */
  private static function isTagOf(string $m, int $i, string $opening): bool {
    $after = $m[$i + strlen($opening)] ?? '';
    return $after !== '' && str_contains("\t\n\f />", $after) && strcasecmp(substr($m, $i, strlen($opening)), $opening) === 0;
  }

  /**
   * Whether a character is an ASCII letter.
   *
   * @param string $c
   *   One byte, or ''.
   */
  private static function isAsciiAlpha(string $c): bool {
    return $c !== '' && (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z'));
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
    return $this->scriptsFromElement($element, $document_url, $site_base_url)[0] ?? NULL;
  }

  /**
   * Builds the observed scripts a script element can be, if a browser runs it.
   *
   * An HTML script runs its src, or its content without one; an SVG script
   * runs its href (or the older xlink:href), or its content without one. A
   * browser leaves SVG content at an HTML element such as <p> and treats
   * <desc> and <title> as HTML, which the parser here does not, so a script
   * it places in SVG may be an HTML one: it is inventoried as both.
   *
   * @param \DOMElement $element
   *   The script element.
   * @param string $document_url
   *   The URL relative sources resolve against.
   * @param string|list<string> $site_base_url
   *   The site base URL, or it followed by other bases that serve its files.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   *   The scripts, none if a browser would not run the element.
   */
  public function scriptsFromElement(\DOMElement $element, string $document_url, string|array $site_base_url): array {
    if (!$this->isExecutable(strtolower(trim($element->getAttribute('type'))))) {
      return [];
    }
    $sources = [trim($element->getAttribute('src'))];
    if (self::inSvg($element)) {
      $sources[] = trim($element->getAttribute('href')) ?: trim($element->getAttribute('xlink:href'));
    }
    $scripts = [];
    $inline = FALSE;
    foreach ($sources as $src) {
      if ($src === '') {
        $inline = TRUE;
        continue;
      }
      $script = $this->fromSource($src, $document_url, $site_base_url) ?? self::fromDataUrl($src);
      if ($script !== NULL) {
        $scripts[] = $script;
      }
    }
    $content = $element->textContent;
    if ($inline && trim($content) !== '') {
      $hash = Integrity::hash($content);
      $excerpt = Redactor::text((string) preg_replace('/\s+/', ' ', trim($content)), self::EXCERPT_LENGTH);
      $scripts[] = new ObservedScript(ScriptType::Inline, $hash, $hash, $excerpt);
    }
    return $scripts;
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
  public static function fromDataUrl(string $src): ?ObservedScript {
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
