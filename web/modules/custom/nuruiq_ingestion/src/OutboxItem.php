<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * A document that waits for the dispatcher.
 */
final readonly class OutboxItem {

  public function __construct(
    public int $nid,
    public string $uuid,
    public int $vid,
    public string $token,
    public Phase $phase,
    public int $attempts,
    public string $correlationId,
    // Set while the engine has not confirmed that it forgot everything up to
    // this revision. Then this comes before the next step.
    public ?int $withdrawnVid,
    /**
     * Codes of what a person should know about the result.
     *
     * @var string[]
     */
    public array $warnings = [],
  ) {}

}
