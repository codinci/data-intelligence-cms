<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * Signs requests to the engine. The API contract calls this "request signing".
 */
final class RequestSigner {

  /**
   * Returns the signature headers for one request.
   *
   * Call it again for a retry: the engine accepts each nonce once.
   */
  public static function headers(string $secret, string $key_id, string $method, string $path, string $content_sha256, int $timestamp): array {
    $nonce = bin2hex(random_bytes(16));
    return [
      'X-Nuruiq-Key-Id' => $key_id,
      'X-Nuruiq-Timestamp' => (string) $timestamp,
      'X-Nuruiq-Nonce' => $nonce,
      'X-Nuruiq-Content-SHA256' => $content_sha256,
      'X-Nuruiq-Signature' => self::signature($secret, $method, $path, $key_id, (string) $timestamp, $nonce, $content_sha256),
    ];
  }

  /**
   * Computes the signature.
   */
  public static function signature(string $secret, string $method, string $path, string $key_id, string $timestamp, string $nonce, string $content_sha256): string {
    return hash_hmac('sha256', implode("\n", [$method, $path, $key_id, $timestamp, $nonce, $content_sha256]), $secret);
  }

}
