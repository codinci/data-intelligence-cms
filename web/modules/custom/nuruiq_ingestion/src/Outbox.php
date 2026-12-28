<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;

/**
 * Remembers which documents the engine has to hear about.
 *
 * Written in the transaction that saves the node, so a publication is never
 * lost and never announced when the save fails. Unlike Drupal's queue it holds
 * one row per document: a newer revision replaces the older one.
 */
final class Outbox {

  private const string TABLE = 'nuruiq_outbox';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ProcessingStatusRepository $status,
  ) {}

  /**
   * Schedules a published revision for sending.
   */
  public function add(int $nid, int $vid, string $correlation_id): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->merge(self::TABLE)
        ->key('nid', $nid)
        ->fields([
          'vid' => $vid,
          'phase' => Phase::Send->value,
          'attempts' => 0,
          'next_attempt' => $this->time->getCurrentTime(),
          'error_code' => NULL,
          'correlation_id' => $correlation_id,
        ])
        ->execute();
      $this->status->set($nid, $vid, ProcessingStatus::Queued);
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Forgets a document that is gone or no longer published.
   */
  public function remove(int $nid): void {
    $this->database->delete(self::TABLE)->condition('nid', $nid)->execute();
    $this->status->delete($nid);
  }

  /**
   * Returns documents whose next step is due, longest waiting first.
   *
   * @return \Drupal\nuruiq_ingestion\OutboxItem[]
   *   The items.
   */
  public function due(int $limit): array {
    $rows = $this->database->select(self::TABLE, 'o')
      ->fields('o', ['nid', 'vid', 'phase', 'attempts', 'correlation_id'])
      ->condition('phase', [Phase::Send->value, Phase::Poll->value], 'IN')
      ->condition('next_attempt', $this->time->getCurrentTime(), '<=')
      ->orderBy('next_attempt')
      ->orderBy('nid')
      ->range(0, $limit)
      ->execute();
    $items = [];
    foreach ($rows as $row) {
      $items[] = new OutboxItem((int) $row->nid, (int) $row->vid, Phase::from($row->phase), (int) $row->attempts, $row->correlation_id);
    }
    return $items;
  }

  /**
   * Returns the documents that need a person to look at them.
   *
   * @return int[]
   *   Node IDs.
   */
  public function failed(): array {
    return array_map(intval(...), $this->database->select(self::TABLE, 'o')
      ->fields('o', ['nid'])
      ->condition('phase', Phase::Failed->value)
      ->execute()
      ->fetchCol());
  }

  /**
   * Records the outcome of a step.
   *
   * @return bool
   *   FALSE if a newer revision replaced the item in the meantime. Then nothing
   *   is recorded.
   */
  public function advance(OutboxItem $item, Phase $phase, int $attempts = 0, int $delay = 0, ?ProcessingStatus $status = NULL, ?string $error_code = NULL): bool {
    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update(self::TABLE)
        ->fields([
          'phase' => $phase->value,
          'attempts' => $attempts,
          'next_attempt' => $this->time->getCurrentTime() + $delay,
          'error_code' => $error_code === NULL ? NULL : substr($error_code, 0, 64),
        ])
        ->condition('nid', $item->nid)
        ->condition('vid', $item->vid)
        ->execute();
      // The row stays locked until the commit, so a publication that happens
      // now writes its "queued" after this status and not before it.
      if ($updated && $status) {
        $this->status->set($item->nid, $item->vid, $status);
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return (bool) $updated;
  }

}
