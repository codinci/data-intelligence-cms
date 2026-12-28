<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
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
   *
   * Does nothing if a newer revision is known: callers may have loaded the
   * document before somebody else published it again.
   */
  public function add(int $nid, int $vid, string $correlation_id): void {
    $transaction = $this->database->startTransaction();
    try {
      $fields = [
        'vid' => $vid,
        'token' => $this->newToken(),
        'phase' => Phase::Send->value,
        'attempts' => 0,
        'next_attempt' => $this->time->getCurrentTime(),
        'error_code' => NULL,
        'correlation_id' => $correlation_id,
      ];
      // The insert fails if a row exists: a newer one, or one that somebody
      // else inserted a moment ago and that may be older. So look once more.
      $scheduled = $this->replaceOlder($nid, $vid, $fields) || $this->insert($nid, $fields);
      if (!$scheduled) {
        $scheduled = $this->replaceOlder($nid, $vid, $fields);
      }
      if ($scheduled) {
        $this->status->set($nid, $vid, ProcessingStatus::Queued);
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Schedules the revision that is already in the outbox once more.
   *
   * @return bool
   *   FALSE if the outbox does not know the document.
   */
  public function retry(int $nid): bool {
    $transaction = $this->database->startTransaction();
    try {
      $known = $this->database->update(self::TABLE)
        ->fields([
          'token' => $this->newToken(),
          'phase' => Phase::Send->value,
          'attempts' => 0,
          'next_attempt' => $this->time->getCurrentTime(),
          'error_code' => NULL,
        ])
        ->condition('nid', $nid)
        ->execute();
      if ($known) {
        // The update locked the row, so the revision cannot change now.
        $vid = $this->database->select(self::TABLE, 'o')->fields('o', ['vid'])->condition('nid', $nid)->execute()->fetchField();
        $this->status->set($nid, (int) $vid, ProcessingStatus::Queued);
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return (bool) $known;
  }

  /**
   * Forgets a document that is gone or no longer published.
   *
   * @param int $nid
   *   The node ID.
   * @param string|null $token
   *   Only forget it if nobody changed the row since this token was read.
   */
  public function remove(int $nid, ?string $token = NULL): void {
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->delete(self::TABLE)->condition('nid', $nid);
      if ($token !== NULL) {
        $query->condition('token', $token);
      }
      if ($query->execute()) {
        $this->status->delete($nid);
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Returns documents whose next step is due, longest waiting first.
   *
   * @return \Drupal\nuruiq_ingestion\OutboxItem[]
   *   The items.
   */
  public function due(int $limit): array {
    $rows = $this->database->select(self::TABLE, 'o')
      ->fields('o', ['nid', 'vid', 'token', 'phase', 'attempts', 'correlation_id'])
      ->condition('phase', [Phase::Send->value, Phase::Poll->value], 'IN')
      ->condition('next_attempt', $this->time->getCurrentTime(), '<=')
      ->orderBy('next_attempt')
      ->orderBy('nid')
      ->range(0, $limit)
      ->execute();
    $items = [];
    foreach ($rows as $row) {
      $items[] = new OutboxItem((int) $row->nid, (int) $row->vid, $row->token, Phase::from($row->phase), (int) $row->attempts, $row->correlation_id);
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
   *   FALSE if the item was replaced or scheduled again in the meantime. Then
   *   nothing is recorded.
   */
  public function advance(OutboxItem $item, Phase $phase, int $attempts = 0, int $delay = 0, ?ProcessingStatus $status = NULL, ?string $error_code = NULL): bool {
    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update(self::TABLE)
        ->fields([
          'token' => $this->newToken(),
          'phase' => $phase->value,
          'attempts' => $attempts,
          'next_attempt' => $this->time->getCurrentTime() + $delay,
          'error_code' => $error_code === NULL ? NULL : substr($error_code, 0, 64),
        ])
        ->condition('nid', $item->nid)
        ->condition('token', $item->token)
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

  /**
   * Overwrites the row of a document unless it is about a newer revision.
   */
  private function replaceOlder(int $nid, int $vid, array $fields): bool {
    return (bool) $this->database->update(self::TABLE)
      ->fields($fields)
      ->condition('nid', $nid)
      ->condition('vid', $vid, '<=')
      ->execute();
  }

  /**
   * Adds a row unless the document has one.
   */
  private function insert(int $nid, array $fields): bool {
    try {
      $this->database->insert(self::TABLE)->fields(['nid' => $nid] + $fields)->execute();
    }
    catch (IntegrityConstraintViolationException) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Returns a value that no other write uses.
   */
  private function newToken(): string {
    return bin2hex(random_bytes(16));
  }

}
