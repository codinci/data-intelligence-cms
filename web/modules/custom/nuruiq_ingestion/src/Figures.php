<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Serialization\Json;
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
  // What a person decided counts, also before the engine knows it.
  private const string STATUS = 'COALESCE([f].[decision], [f].[status])';

  public function __construct(
    private readonly Connection $database,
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
      $lost = (int) $this->database->select(self::TABLE, 'f')->condition('nid', $nid)->isNotNull('decision')->countQuery()->execute()->fetchField();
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
   * Writes down what a person decided, for the worker to pass on.
   *
   * @return int
   *   How many figures there were. Others may have changed in the meantime.
   */
  public function decide(int $nid, int $vid, array $ids, string $decision, string $reviewer): int {
    return $ids ? (int) $this->database->update(self::TABLE)
      ->fields(['decision' => $decision, 'reviewer' => $reviewer])
      ->condition('nid', $nid)
      ->condition('vid', $vid)
      ->condition('id', $ids, 'IN')
      ->execute() : 0;
  }

  /**
   * Returns the decisions that the engine has not heard of.
   *
   * @return array<int, array{int[], string, string}>
   *   IDs of up to 100 figures, the decision and the UUID of the user.
   */
  public function pending(int $nid): array {
    $groups = [];
    $rows = $this->database->select(self::TABLE, 'f')
      ->fields('f', ['id', 'decision', 'reviewer'])
      ->condition('nid', $nid)
      ->isNotNull('decision')
      ->orderBy('id')
      ->execute();
    foreach ($rows as $row) {
      $groups[$row->decision . $row->reviewer][] = $row;
    }
    $decisions = [];
    foreach ($groups as $group) {
      foreach (array_chunk($group, 100) as $chunk) {
        $decisions[] = [
          array_map(static fn (\stdClass $row): int => (int) $row->id, $chunk),
          $chunk[0]->decision,
          $chunk[0]->reviewer,
        ];
      }
    }
    return $decisions;
  }

  /**
   * Records that the engine knows a decision, unless there is another by now.
   */
  public function decided(int $nid, array $ids, string $decision, string $reviewer): void {
    $this->database->update(self::TABLE)
      ->fields(['status' => $decision, 'decision' => NULL, 'reviewer' => NULL])
      ->condition('nid', $nid)
      ->condition('id', $ids, 'IN')
      ->condition('decision', $decision)
      ->condition('reviewer', $reviewer)
      ->execute();
  }

}
