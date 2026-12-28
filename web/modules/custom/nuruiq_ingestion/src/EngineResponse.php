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

}
