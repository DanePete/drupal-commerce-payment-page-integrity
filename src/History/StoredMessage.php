<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\History;

use Drupal\Component\Gettext\PoItem;
use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Serialization\Json;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores a message once and shows it in each reader's language.
 *
 * Alerts, history and check results are evidence, so the words recorded at
 * the time are kept as plain English text: that is what exports, logs and
 * assessors see, and it never changes. Alongside it the untranslated
 * template and its arguments are kept, so that the admin screens and alert
 * emails can show the same message translated, as core's database log does.
 *
 * A message is a translatable markup object, a list of them (shown one after
 * the other), or a plain string, which is shown as it is everywhere.
 */
final class StoredMessage {

  /**
   * Renders a message as plain English text, as stored for evidence.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string|list<\Drupal\Core\StringTranslation\TranslatableMarkup|string> $message
   *   The message.
   */
  public static function english(TranslatableMarkup|string|array $message): string {
    if (is_array($message)) {
      return implode(' ', array_map(self::english(...), $message));
    }
    if (is_string($message)) {
      return $message;
    }
    $template = $message->getUntranslatedString();
    $arguments = self::arguments($message);
    if ($message instanceof PluralTranslatableMarkup) {
      // English has two forms: one, and everything else.
      $count = self::count($message);
      $forms = explode(PoItem::DELIMITER, $template);
      $template = $count === 1 ? $forms[0] : ($forms[1] ?? $forms[0]);
      $arguments['@count'] = (string) $count;
    }
    // Formatted without translation; @ placeholders escape HTML, which the
    // plain-text conversion turns back into the text the arguments held.
    return PlainTextOutput::renderFromHtml((string) new FormattableMarkup($template, $arguments));
  }

  /**
   * Encodes a message's template and arguments for later translation.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string|list<\Drupal\Core\StringTranslation\TranslatableMarkup|string> $message
   *   The message.
   *
   * @return string|null
   *   JSON, or NULL when nothing in the message is translatable.
   */
  public static function encode(TranslatableMarkup|string|array $message): ?string {
    $parts = [];
    foreach (is_array($message) ? $message : [$message] as $part) {
      if ($part instanceof PluralTranslatableMarkup) {
        $parts[] = ['t' => $part->getUntranslatedString(), 'a' => self::arguments($part), 'n' => self::count($part)];
      }
      elseif ($part instanceof TranslatableMarkup) {
        $parts[] = ['t' => $part->getUntranslatedString(), 'a' => self::arguments($part)];
      }
      else {
        $parts[] = ['s' => (string) $part];
      }
    }
    if (!array_filter($parts, static fn (array $part): bool => isset($part['t']))) {
      return NULL;
    }
    return Json::encode($parts);
  }

  /**
   * Rebuilds a stored message in the current, or a given, language.
   *
   * @param string|null $encoded
   *   What encode() returned, if anything.
   * @param string $english
   *   The stored English text, used when nothing was encoded or it cannot be
   *   read.
   * @param array{langcode?: string|null} $options
   *   Translation options.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup|string>
   *   The parts of the message, each safe to print: translatable markup
   *   escapes its arguments, and plain strings are escaped by the renderer.
   */
  public static function parts(?string $encoded, string $english, array $options = []): array {
    $decoded = $encoded !== NULL && $encoded !== '' ? Json::decode($encoded) : NULL;
    if (!is_array($decoded) || $decoded === []) {
      return [$english];
    }
    $options = array_filter($options, static fn ($value): bool => $value !== NULL);
    $parts = [];
    foreach ($decoded as $part) {
      if (is_array($part) && isset($part['t']) && is_string($part['t'])) {
        $arguments = [];
        foreach ((array) ($part['a'] ?? []) as $name => $value) {
          // Only the placeholder forms the template can use: anything else
          // in a stored row is ignored rather than trusted.
          if (is_string($name) && preg_match('/^[@%][a-z_]+$/', $name) && is_scalar($value)) {
            $arguments[$name] = (string) $value;
          }
        }
        if (isset($part['n']) && is_int($part['n']) && str_contains($part['t'], PoItem::DELIMITER)) {
          [$singular, $plural] = explode(PoItem::DELIMITER, $part['t'], 2);
          $parts[] = new PluralTranslatableMarkup($part['n'], $singular, $plural, $arguments, $options);
        }
        else {
          // The template was a literal where it was recorded, which is where
          // translation tools find it.
          // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
          $parts[] = new TranslatableMarkup($part['t'], $arguments, $options);
        }
      }
      elseif (is_array($part) && isset($part['s']) && is_string($part['s'])) {
        $parts[] = $part['s'];
      }
    }
    return $parts ?: [$english];
  }

  /**
   * Rebuilds a stored message as one plain-text string, for example an email.
   *
   * @param string|null $encoded
   *   What encode() returned, if anything.
   * @param string $english
   *   The stored English text.
   * @param array{langcode?: string|null} $options
   *   Translation options.
   */
  public static function text(?string $encoded, string $english, array $options = []): string {
    return implode(' ', array_map(
      static fn (TranslatableMarkup|string $part): string => $part instanceof TranslatableMarkup ? PlainTextOutput::renderFromHtml((string) $part) : $part,
      self::parts($encoded, $english, $options),
    ));
  }

  /**
   * Builds a render array of a stored message, for a table cell or page.
   *
   * @param string|null $encoded
   *   What encode() returned, if anything.
   * @param string $english
   *   The stored English text.
   *
   * @return array<int|string, mixed>
   *   A render array.
   */
  public static function build(?string $encoded, string $english): array {
    $build = [];
    foreach (self::parts($encoded, $english) as $delta => $part) {
      $build[$delta] = $part instanceof TranslatableMarkup
        ? ['#markup' => $part]
        : ['#plain_text' => $part];
      if ($delta > 0) {
        $build[$delta]['#prefix'] = ' ';
      }
    }
    return $build;
  }

  /**
   * Returns the count a plural message was built with.
   *
   * Core keeps it in a protected property with no accessor, and adds it to
   * the arguments only while rendering, which would translate the message.
   *
   * @param \Drupal\Core\StringTranslation\PluralTranslatableMarkup $message
   *   The message.
   */
  private static function count(PluralTranslatableMarkup $message): int {
    return (int) (new \ReflectionProperty(PluralTranslatableMarkup::class, 'count'))->getValue($message);
  }

  /**
   * Returns a message's arguments as strings, keyed by placeholder.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message.
   *
   * @return array<string, string>
   *   The arguments.
   */
  private static function arguments(TranslatableMarkup $message): array {
    $arguments = [];
    foreach ($message->getArguments() as $name => $value) {
      $arguments[(string) $name] = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }
    return $arguments;
  }

}
