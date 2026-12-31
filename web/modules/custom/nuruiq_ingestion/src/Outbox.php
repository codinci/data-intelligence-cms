<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remembers which documents the engine has to hear about.
 *
 * Written in the transaction that saves the node, so a publication is never
 * lost and never announced when the save fails. Unlike Drupal's queue it holds
 * one row per document: a newer revision replaces the older one.
 */
final class Outbox {

  private const string TABLE = 'nuruiq_outbox';
  // What the last step told about the document.
  private const array NO_OUTCOME = ['error_code' => NULL, 'error_detail' => NULL, 'warnings' => ''];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ProcessingStatusRepository $status,
    private readonly Figures $figures,
    #[Autowire(service: 'logger.channel.default')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Schedules a published revision for sending.
   *
   * Does nothing if a newer revision is known: callers may have loaded the
   * document before somebody else published it again.
   *
   * A withdrawal that the engine has not confirmed stays in the row. Otherwise
   * the engine would keep the older revisions, and if it refused the new one,
   * it would even go on treating them as current.
   *
   * @param int $nid
   *   The node ID.
   * @param string $uuid
   *   The node UUID.
   * @param int $vid
   *   The published revision.
   * @param string $correlation_id
   *   Links the work to the request that caused it.
   * @param string|null $token
   *   Only schedule it if nobody changed the row since this token was read.
   */
  public function add(int $nid, string $uuid, int $vid, string $correlation_id, ?string $token = NULL): void {
    $transaction = $this->database->startTransaction();
    try {
      $fields = [
        'uuid' => $uuid,
        'vid' => $vid,
        'token' => $this->newToken(),
        'phase' => Phase::Send->value,
        'attempts' => 0,
        'next_attempt' => $this->time->getCurrentTime(),
        'correlation_id' => $correlation_id,
      ] + self::NO_OUTCOME;
      $scheduled = $this->replaceOlder($nid, $vid, $fields, $token);
      if (!$scheduled && $token === NULL) {
        // The insert fails if a row exists: a newer one, or one that somebody
        // else inserted a moment ago and that may be older. So look once more.
        $scheduled = $this->insert($nid, $fields) || $this->replaceOlder($nid, $vid, $fields);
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
   * Schedules what is already in the outbox once more, without waiting.
   *
   * The engine reads a document again that it has, even if that went well.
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
          'attempts' => 0,
          'next_attempt' => $this->time->getCurrentTime(),
        ] + self::NO_OUTCOME)
        // A removal stays a removal.
        ->expression('phase', 'CASE WHEN phase = :remove THEN phase ELSE :again END', [
          ':remove' => Phase::Remove->value,
          ':again' => Phase::Reprocess->value,
        ])
        ->condition('nid', $nid)
        ->execute();
      if ($known) {
        // The update locked the row, so the revision cannot change now.
        $row = $this->database->select(self::TABLE, 'o')->fields('o', ['vid', 'phase'])->condition('nid', $nid)->execute()->fetchAssoc();
        if ($row && $row['phase'] === Phase::Reprocess->value) {
          $this->status->set($nid, (int) $row['vid'], ProcessingStatus::Queued);
        }
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return (bool) $known;
  }

  /**
   * Schedules the removal of a document that is gone or no longer published.
   *
   * Does nothing for a document that was never in the outbox: the engine does
   * not have it.
   *
   * @param int $nid
   *   The node ID.
   * @param int $vid
   *   The engine forgets this revision and all before it.
   * @param string $correlation_id
   *   Links the removal to the request that caused it.
   * @param bool $deleted
   *   Whether the node is gone, so that there is nothing to show a status for.
   * @param string|null $token
   *   Only schedule it if nobody changed the row since this token was read.
   */
  public function withdraw(int $nid, int $vid, string $correlation_id, bool $deleted = FALSE, ?string $token = NULL): void {
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->update(self::TABLE)
        ->fields([
          'token' => $this->newToken(),
          'phase' => Phase::Remove->value,
          'attempts' => 0,
          'next_attempt' => $this->time->getCurrentTime(),
          'correlation_id' => $correlation_id,
        ] + self::NO_OUTCOME)
        // The caller may hold an older copy than the one that was sent.
        ->expression('vid', 'CASE WHEN vid < :older THEN :newer ELSE vid END', [':older' => $vid, ':newer' => $vid])
        // The same again, because databases differ in whether "vid" has its new
        // value here.
        ->expression('withdrawn_vid', 'CASE WHEN vid < :older2 THEN :newer2 ELSE vid END', [
          ':older2' => $vid,
          ':newer2' => $vid,
        ])
        ->condition('nid', $nid);
      if ($token !== NULL) {
        $query->condition('token', $token);
      }
      if ($query->execute()) {
        // What was found in it is withdrawn as well.
        if (!$this->figures->replace($nid, $vid, [])) {
          $this->warn($nid, 'decisions_lost');
          // Soon nothing here remembers the document.
          $this->logger->warning('Document @nid was withdrawn before the engine heard what people decided about its figures. These decisions are lost.', ['@nid' => $nid]);
        }
        if (!$deleted) {
          $this->status->set($nid, $vid, ProcessingStatus::Removing);
        }
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Records that the engine has forgotten the withdrawn revisions.
   *
   * What remains is to send the publication that followed.
   */
  public function withdrawn(OutboxItem $item): void {
    $this->database->update(self::TABLE)
      ->fields([
        'token' => $this->newToken(),
        'withdrawn_vid' => NULL,
        'attempts' => 0,
      ] + self::NO_OUTCOME)
      ->condition('nid', $item->nid)
      ->condition('token', $item->token)
      ->execute();
  }

  /**
   * Forgets a document that the engine has removed.
   *
   * Does nothing if the document was published again in the meantime.
   */
  public function forget(OutboxItem $item): void {
    $transaction = $this->database->startTransaction();
    try {
      $forgotten = $this->database->delete(self::TABLE)
        ->condition('nid', $item->nid)
        ->condition('token', $item->token)
        ->execute();
      if ($forgotten) {
        $this->status->delete($item->nid);
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Returns documents whose next step is due.
   *
   * Removals come first, then whatever has waited longest.
   *
   * @return \Drupal\nuruiq_ingestion\OutboxItem[]
   *   The items.
   */
  public function due(int $limit): array {
    $query = $this->database->select(self::TABLE, 'o')
      ->fields('o', ['nid', 'uuid', 'vid', 'token', 'phase', 'attempts', 'correlation_id', 'withdrawn_vid', 'warnings']);
    $query->addExpression('CASE WHEN withdrawn_vid IS NULL THEN 1 ELSE 0 END', 'turn');
    $rows = $query
      ->condition('phase', [Phase::Done->value, Phase::Failed->value], 'NOT IN')
      ->condition('next_attempt', $this->time->getCurrentTime(), '<=')
      ->orderBy('turn')
      ->orderBy('next_attempt')
      ->orderBy('nid')
      ->range(0, $limit)
      ->execute();
    $items = [];
    foreach ($rows as $row) {
      $items[] = new OutboxItem((int) $row->nid, $row->uuid, (int) $row->vid, $row->token, Phase::from($row->phase), (int) $row->attempts, $row->correlation_id, $row->withdrawn_vid === NULL ? NULL : (int) $row->withdrawn_vid, $this->split($row->warnings));
    }
    return $items;
  }

  /**
   * Returns the documents that need a person to look at them.
   *
   * Removals are never given up, but one that meets a problem is included.
   *
   * @return int[]
   *   Node IDs.
   */
  public function failed(): array {
    $query = $this->database->select(self::TABLE, 'o')->fields('o', ['nid']);
    $stuck = $query->andConditionGroup()
      ->isNotNull('withdrawn_vid')
      ->isNotNull('error_code');
    $query->condition($query->orConditionGroup()->condition('phase', Phase::Failed->value)->condition($stuck));
    return array_map(intval(...), $query->execute()->fetchCol());
  }

  /**
   * Counts documents that no longer exist here but still do in the engine.
   *
   * @return array{int, int}
   *   How many there are, and how many of them met a problem.
   */
  public function deleted(): array {
    $query = $this->database->select(self::TABLE, 'o');
    $query->leftJoin('node', 'n', '[n].[nid] = [o].[nid]');
    $query->isNull('n.nid');
    $query->addExpression('COUNT(*)', 'waiting');
    $query->addExpression('COUNT([o].[error_code])', 'stuck');
    $row = $query->execute()->fetchAssoc();
    return [(int) $row['waiting'], (int) $row['stuck']];
  }

  /**
   * Records the outcome of a step.
   *
   * @param \Drupal\nuruiq_ingestion\OutboxItem $item
   *   The item, as it was before the step.
   * @param \Drupal\nuruiq_ingestion\Phase $phase
   *   What comes next.
   * @param int $attempts
   *   How often the next step was tried.
   * @param int $delay
   *   Seconds until the next step.
   * @param \Drupal\nuruiq_core\Processing\ProcessingStatus|null $status
   *   The new status, if it changed.
   * @param string|null $error_code
   *   What went wrong.
   * @param string|null $error_detail
   *   The same in words, from the engine.
   * @param string[] $warnings
   *   Codes of what a person should know about the result.
   *
   * @return bool
   *   FALSE if the item was replaced or scheduled again in the meantime. Then
   *   nothing is recorded.
   */
  public function advance(OutboxItem $item, Phase $phase, int $attempts = 0, int $delay = 0, ?ProcessingStatus $status = NULL, ?string $error_code = NULL, ?string $error_detail = NULL, array $warnings = []): bool {
    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update(self::TABLE)
        ->fields([
          'token' => $this->newToken(),
          'phase' => $phase->value,
          'attempts' => $attempts,
          'next_attempt' => $this->time->getCurrentTime() + $delay,
          'error_code' => $error_code === NULL ? NULL : substr($error_code, 0, 64),
          'error_detail' => $error_detail,
          'warnings' => implode(',', $warnings),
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
   * Writes down what a person decided about figures, and has it passed on.
   *
   * If the engine refused an earlier decision, this one waits behind it until
   * somebody starts over: the same request would be refused again.
   *
   * @param int $nid
   *   The node ID.
   * @param int $vid
   *   The revision that the person looked at.
   * @param int[] $ids
   *   The figures.
   * @param string $decision
   *   Either "confirmed" or "rejected".
   * @param string $reviewer
   *   The UUID of the user.
   *
   * @return int
   *   For how many figures it counts. None if the document is read again.
   */
  public function review(int $nid, int $vid, array $ids, string $decision, string $reviewer): int {
    $transaction = $this->database->startTransaction();
    try {
      $is_open = $this->database->update(self::TABLE)
        ->fields([
          'token' => $this->newToken(),
          'phase' => Phase::Review->value,
          'attempts' => 0,
          'next_attempt' => $this->time->getCurrentTime(),
        ])
        ->condition('nid', $nid)
        ->condition('vid', $vid)
        ->condition('phase', [Phase::Done->value, Phase::Review->value], 'IN')
        ->execute();
      // The update locked the row, so the warnings cannot change now.
      if ($is_open && in_array('decisions_refused', $this->warnings($nid), TRUE)) {
        $this->database->update(self::TABLE)->fields(['phase' => Phase::Done->value])->condition('nid', $nid)->execute();
      }
      return $is_open ? $this->figures->decide($nid, $vid, $ids, $decision, $reviewer) : 0;
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Adds a warning to the result for a document.
   */
  public function warn(int $nid, string $code): void {
    $this->database->update(self::TABLE)
      ->fields(['warnings' => implode(',', array_unique([...$this->warnings($nid), $code]))])
      ->condition('nid', $nid)
      ->execute();
  }

  /**
   * Whether people can decide about the figures of a document now.
   */
  public function mayReview(int $nid): bool {
    return in_array($this->field($nid, 'phase'), [Phase::Done->value, Phase::Review->value], TRUE);
  }

  /**
   * Returns the codes of what to know about the result for a document.
   *
   * @return string[]
   *   The codes.
   */
  public function warnings(int $nid): array {
    return $this->split($this->field($nid, 'warnings') ?? '');
  }

  /**
   * Reads one column of the row of a document.
   */
  private function field(int $nid, string $name): ?string {
    $value = $this->database->select(self::TABLE, 'o')->fields('o', [$name])->condition('nid', $nid)->execute()->fetchField();
    return is_string($value) ? $value : NULL;
  }

  /**
   * Reads a list of codes.
   *
   * @return string[]
   *   The codes.
   */
  private function split(string $codes): array {
    return array_values(array_filter(explode(',', $codes)));
  }

  /**
   * Overwrites the row of a document unless it is about a newer revision.
   */
  private function replaceOlder(int $nid, int $vid, array $fields, ?string $token = NULL): bool {
    $query = $this->database->update(self::TABLE)
      ->fields($fields)
      // Only what came before this revision was withdrawn. There is nothing
      // before the first one.
      ->expression('withdrawn_vid', 'CASE WHEN withdrawn_vid >= :current THEN :previous ELSE withdrawn_vid END', [
        ':current' => $vid,
        ':previous' => $vid > 1 ? $vid - 1 : NULL,
      ])
      ->condition('nid', $nid)
      ->condition('vid', $vid, '<=');
    if ($token !== NULL) {
      $query->condition('token', $token);
    }
    return (bool) $query->execute();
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
