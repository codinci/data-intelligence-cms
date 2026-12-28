<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Processing;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;

/**
 * Stores the latest processing status of each document.
 *
 * This is a table rather than a configurable field because writing a field
 * means saving the node: every pipeline callback would create a revision, could
 * publish somebody's pending draft and would fire the publication hooks again.
 */
final class ProcessingStatusRepository {

  private const string TABLE = 'nuruiq_processing_status';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Returns the status, or NotSubmitted for a document never sent.
   */
  public function get(int $nid): ProcessingStatus {
    $value = $this->database->select(self::TABLE, 's')
      ->fields('s', ['status'])
      ->condition('nid', $nid)
      ->execute()
      ->fetchField();
    return $value === FALSE ? ProcessingStatus::NotSubmitted : ProcessingStatus::from($value);
  }

  /**
   * Records a status and drops cached renderings of the document.
   */
  public function set(int $nid, int $vid, ProcessingStatus $status): void {
    $this->database->merge(self::TABLE)
      ->key('nid', $nid)
      ->fields([
        'vid' => $vid,
        'status' => $status->value,
        'changed' => $this->time->getCurrentTime(),
      ])
      ->execute();
    $this->cacheTagsInvalidator->invalidateTags(['node:' . $nid]);
  }

  /**
   * Forgets a document that is gone or that the engine no longer has.
   */
  public function delete(int $nid): void {
    $this->database->delete(self::TABLE)->condition('nid', $nid)->execute();
    $this->cacheTagsInvalidator->invalidateTags(['node:' . $nid]);
  }

}
