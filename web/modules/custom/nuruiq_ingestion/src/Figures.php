<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;

/**
 * Holds a copy of the figures that the engine found, and what people decided.
 *
 * The engine is the authority. The copy lets pages show figures and take
 * decisions without calling it. The worker brings both sides together.
 */
final class Figures {

  /**
   * More are not copied from one document. What a person has to check is first.
   */
  public const int MAX = 2000;

  /**
   * What the engine or a person thinks of a figure. The first need a person.
   */
  public const array STATUSES = ['needs_review', 'accepted', 'confirmed', 'rejected'];

  private const string TABLE = 'nuruiq_figure';
  private const string DECISIONS = 'nuruiq_figure_decision';
  // The engine takes no more in one request.
  private const int BATCH = 100;
  // What a person decided counts, also before the engine knows it.
  private const string STATUS = 'COALESCE([f].[decision], [f].[status])';

  public function __construct(
    private readonly Connection $database,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Replaces the figures of a document.
   *
   * @param int $nid
   *   The node ID.
   * @param int $vid
   *   The revision whose file they are from.
   * @param array[] $figures
   *   The figures as the engine describes them.
   *
   * @return bool
   *   FALSE if this dropped decisions that the engine has not heard of.
   */
  public function replace(int $nid, int $vid, array $figures): bool {
    $transaction = $this->database->startTransaction();
    try {
      $lost = $this->database->delete(self::DECISIONS)->condition('nid', $nid)->execute();
      $this->database->delete(self::TABLE)->condition('nid', $nid)->execute();
      foreach (array_chunk($figures, 200) as $chunk) {
        $insert = $this->database->insert(self::TABLE)->fields(['nid', 'id', 'vid', 'status', 'data']);
        foreach ($chunk as $figure) {
          $insert->values([$nid, $figure['id'], $vid, $figure['status'], Json::encode($figure)]);
        }
        $insert->execute();
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return !$lost;
  }

  /**
   * Counts the figures of documents by status.
   *
   * @param int[] $nids
   *   Node IDs.
   *
   * @return array<int, array<string, int>>
   *   The numbers by node ID and status.
   */
  public function counts(array $nids): array {
    if (!$nids) {
      return [];
    }
    $query = $this->database->select(self::TABLE, 'f')->fields('f', ['nid'])->condition('f.nid', $nids, 'IN');
    // Not those of an edition that was replaced.
    $query->join('nuruiq_outbox', 'o', '[o].[nid] = [f].[nid] AND [o].[vid] = [f].[vid]');
    $query->addExpression(self::STATUS, 'state');
    $query->addExpression('COUNT(*)', 'number');
    $counts = [];
    foreach ($query->groupBy('f.nid')->groupBy('state')->execute() as $row) {
      $counts[(int) $row->nid][$row->state] = (int) $row->number;
    }
    return $counts;
  }

  /**
   * Returns one page of the figures of a document, in their order.
   *
   * @return array<int, array<string, mixed>>
   *   The figures by ID. "is_pending" says that the engine has not heard of a
   *   decision yet.
   */
  public function page(int $nid, ?string $status, int $limit): array {
    $query = $this->database->select(self::TABLE, 'f')->fields('f', ['id', 'decision', 'data'])->condition('f.nid', $nid);
    $query->join('nuruiq_outbox', 'o', '[o].[nid] = [f].[nid] AND [o].[vid] = [f].[vid]');
    $query->addExpression(self::STATUS, 'state');
    if ($status) {
      $query->where(self::STATUS . ' = :state', [':state' => $status]);
    }
    $query = $query->orderBy('f.id')->extend(PagerSelectExtender::class);
    assert($query instanceof PagerSelectExtender);
    $figures = [];
    foreach ($query->limit($limit)->execute() as $row) {
      $figures[(int) $row->id] = ['status' => $row->state, 'is_pending' => $row->decision !== NULL] + Json::decode($row->data);
    }
    return $figures;
  }

  /**
   * Returns the figures that contradict others, as they are now.
   *
   * A copied conflict can be about a figure that somebody rejected since, or
   * that a newer edition no longer has. So only their IDs are used.
   *
   * @param int $nid
   *   The document with those figures.
   * @param int $vid
   *   Its published revision. There is nothing if they are from another one.
   * @param int[] $ids
   *   The IDs of the figures.
   *
   * @return array[]
   *   The figures that nobody rejected.
   */
  public function current(int $nid, int $vid, array $ids): array {
    if (!$ids) {
      return [];
    }
    $query = $this->database->select(self::TABLE, 'f')->fields('f', ['data'])
      ->condition('f.nid', $nid)
      ->condition('f.vid', $vid)
      ->condition('f.id', $ids, 'IN')
      ->where(self::STATUS . " <> 'rejected'");
    $query->join('nuruiq_outbox', 'o', '[o].[nid] = [f].[nid] AND [o].[vid] = [f].[vid]');
    return array_map(Json::decode(...), $query->orderBy('f.id')->execute()->fetchCol());
  }

  /**
   * Writes down what a person decided, for the worker to pass on.
   *
   * An earlier decision stays in the queue: the engine keeps all of them.
   *
   * @return int
   *   How many figures there were. Others may have changed in the meantime.
   */
  public function decide(int $nid, int $vid, array $ids, string $decision, string $reviewer): int {
    $known = $ids ? $this->database->select(self::TABLE, 'f')->fields('f', ['id'])
      ->condition('nid', $nid)
      ->condition('vid', $vid)
      ->condition('id', $ids, 'IN')
      ->orderBy('id')
      ->execute()
      ->fetchCol() : [];
    foreach (array_chunk(array_map(intval(...), $known), self::BATCH) as $chunk) {
      $number = $this->database->insert(self::DECISIONS)->fields([
        'uuid' => $this->uuid->generate(),
        'nid' => $nid,
        'figures' => Json::encode($chunk),
        'decision' => $decision,
        'reviewer' => $reviewer,
      ])->execute();
      $this->database->update(self::TABLE)
        ->fields(['decision' => $decision, 'decision_number' => $number])
        ->condition('nid', $nid)
        ->condition('id', $chunk, 'IN')
        ->execute();
    }
    return count($known);
  }

  /**
   * Returns the decisions that the engine can still take, oldest first.
   *
   * @return \Drupal\nuruiq_ingestion\FigureDecision[]
   *   The decisions.
   */
  public function pending(int $nid): array {
    $rows = $this->database->select(self::DECISIONS, 'd')
      ->fields('d', ['number', 'uuid', 'figures', 'decision', 'reviewer'])
      ->condition('nid', $nid)
      ->condition('is_outdated', 0)
      ->orderBy('number')
      ->execute();
    $decisions = [];
    foreach ($rows as $row) {
      $decisions[] = new FigureDecision((int) $row->number, $row->uuid, Json::decode($row->figures), $row->decision, $row->reviewer);
    }
    return $decisions;
  }

  /**
   * Records that the engine no longer has the figures of a decision.
   */
  public function outdate(FigureDecision $decision): void {
    $this->database->update(self::DECISIONS)->fields(['is_outdated' => 1])->condition('number', $decision->number)->execute();
  }

  /**
   * Whether the engine no longer has some figures that people decided about.
   */
  public function areOutdated(int $nid): bool {
    return (bool) $this->database->select(self::DECISIONS, 'd')->condition('nid', $nid)->condition('is_outdated', 1)->countQuery()->execute()->fetchField();
  }

  /**
   * Records that the engine knows a decision. There can be a later one.
   */
  public function decided(int $nid, FigureDecision $decision): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->update(self::TABLE)
        ->fields(['status' => $decision->decision])
        ->condition('nid', $nid)
        ->condition('id', $decision->ids, 'IN')
        ->execute();
      $this->database->update(self::TABLE)
        ->fields(['decision' => NULL, 'decision_number' => NULL])
        ->condition('nid', $nid)
        ->condition('decision_number', $decision->number)
        ->execute();
      $this->database->delete(self::DECISIONS)->condition('number', $decision->number)->execute();
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

}
