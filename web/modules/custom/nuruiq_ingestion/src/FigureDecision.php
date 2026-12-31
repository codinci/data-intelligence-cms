<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * What a person decided about some figures.
 */
final readonly class FigureDecision {

  /**
   * Creates a decision.
   *
   * @param int $number
   *   Its place in the queue.
   * @param string $uuid
   *   Lets the engine recognise a decision that it has already.
   * @param int[] $ids
   *   The figures.
   * @param string $decision
   *   Either "confirmed" or "rejected".
   * @param string $reviewer
   *   The UUID of the user.
   */
  public function __construct(
    public int $number,
    public string $uuid,
    public array $ids,
    public string $decision,
    public string $reviewer,
  ) {}

}
