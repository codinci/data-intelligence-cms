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
