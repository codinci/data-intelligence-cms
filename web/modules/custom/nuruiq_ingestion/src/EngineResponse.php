<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * An answer from the engine, or the lack of one.
 */
final readonly class EngineResponse {

  /**
   * Creates a response.
   *
   * @param int $code
   *   HTTP status code, or 0 when there was no answer.
   * @param array<string, mixed> $data
   *   Decoded JSON body.
   */
  public function __construct(
    public int $code,
    public array $data = [],
  ) {}

  /**
   * Whether the same request may succeed later.
   */
  public function mayPass(): bool {
    return $this->code === 0 || $this->code === 408 || $this->code === 429 || $this->code >= 500;
  }

  /**
   * Returns a short stable code that describes a refusal.
   */
  public function errorCode(): string {
    if ($this->code === 0) {
      return 'unreachable';
    }
    $type = is_string($this->data['type'] ?? NULL) ? $this->data['type'] : '';
    return preg_match('/^urn:nuruiq:problem:([a-z_]{1,64})$/D', $type, $match)
      ? $match[1]
      : 'http_' . $this->code;
  }

  /**
   * Returns what the engine says about an error, for people.
   */
  public function errorDetail(): ?string {
    $detail = $this->data['error_detail'] ?? NULL;
    return is_string($detail) && $detail !== '' ? mb_substr($detail, 0, 500) : NULL;
  }

  /**
   * Returns an answer for one that makes no sense, as a proxy may give.
   */
  public static function invalid(): self {
    return new self(502, ['type' => 'urn:nuruiq:problem:invalid_response']);
  }

  /**
   * Whether the answer counts the figures of a document by status.
   */
  public function hasCounts(): bool {
    $counts = $this->data['counts'] ?? NULL;
    return is_array($counts) && array_all(Figures::STATUSES, static fn (string $status): bool => is_int($counts[$status] ?? NULL));
  }

  /**
   * Whether the engine will never take a decision, because its figures changed.
   */
  public function isOutdated(): bool {
    return $this->code === 409 || $this->code === 422 || $this->errorCode() === 'unknown_document';
  }

  /**
   * Returns one page of figures, with what the CMS needs of them.
   *
   * @param string $asked
   *   The status that all of them have.
   * @param int $after
   *   The last figure of the page before.
   *
   * @return array[]|null
   *   The figures by ID, or nothing if the answer makes no sense.
   */
  public function figures(string $asked, int $after): ?array {
    $figures = [];
    $last = $after;
    foreach (is_array($this->data['items'] ?? NULL) ? $this->data['items'] : [NULL] as $item) {
      $id = is_array($item) ? $item['id'] ?? NULL : NULL;
      if (!is_int($id) || $id <= $last || ($item['status'] ?? NULL) !== $asked) {
        return NULL;
      }
      $last = $id;
      $conflicts = [];
      foreach (is_array($item['conflicts'] ?? NULL) ? $item['conflicts'] : [] as $conflict) {
        if (is_int($conflict['id'] ?? NULL) && is_string($conflict['document_uuid'] ?? NULL)) {
          // Only which one it is. What it says can change, and so can who may
          // see it.
          $conflicts[$conflict['document_uuid']][] = $conflict['id'];
        }
      }
      $figures[$id] = [
        'id' => $id,
        'status' => $asked,
        'headings' => array_values(array_filter(is_array($item['headings'] ?? NULL) ? $item['headings'] : [], is_string(...))),
        'doubts' => array_values(array_filter(is_array($item['doubts'] ?? NULL) ? $item['doubts'] : [], is_string(...))),
        'page' => is_int($item['page'] ?? NULL) ? $item['page'] : NULL,
        'row' => is_int($item['row'] ?? NULL) ? $item['row'] : NULL,
        'period' => is_string($item['period'] ?? NULL) ? $item['period'] : NULL,
        'place' => is_string($item['place'] ?? NULL) ? $item['place'] : NULL,
        'place_code' => is_string($item['place_code'] ?? NULL) ? $item['place_code'] : NULL,
        'conflicts' => $conflicts,
      ] + self::texts($item, ['measure', 'value', 'unit', 'quote']);
    }
    // Otherwise the same page could come forever.
    $next = $this->data['next'] ?? NULL;
    $is_last = $next === NULL && array_key_exists('next', $this->data);
    return $is_last || ($figures && $next === $last) ? $figures : NULL;
  }

  /**
   * Picks texts, and an empty one for each that is missing.
   */
  private static function texts(mixed $from, array $names): array {
    $texts = [];
    foreach ($names as $name) {
      $texts[$name] = is_array($from) && is_string($from[$name] ?? NULL) ? $from[$name] : '';
    }
    return $texts;
  }

  /**
   * Returns the codes of the warnings.
   *
   * @return string[]
   *   The codes.
   */
  public function warnings(): array {
    $warnings = is_array($this->data['warnings'] ?? NULL) ? $this->data['warnings'] : [];
    $known = array_filter($warnings, static fn (mixed $code): bool => is_string($code) && preg_match('/^[a-z_]{1,64}$/D', $code));
    return array_slice(array_values(array_unique($known)), 0, 50);
  }

}
