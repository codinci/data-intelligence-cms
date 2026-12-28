<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core;

use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\node\NodeInterface;

/**
 * Tells whether the content of a node is what somebody reviewed.
 */
final class ReviewedContent {

  /**
   * States that vouch for the content somebody reviewed.
   */
  private const array REVIEWED_STATES = ['approved', 'published'];

  /**
   * Fields that describe the save, not the content.
   *
   * Only administrators can change the owner. It has to follow when an account
   * is cancelled: core deletes what the account still owns after that.
   */
  private const array BOOKKEEPING = [
    'vid', 'uid', 'status', 'changed', 'revision_timestamp', 'revision_uid',
    'revision_log', 'revision_default', 'revision_translation_affected',
  ];

  public function __construct(
    private readonly ModerationInformationInterface $moderationInformation,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
  ) {}

  /**
   * Whether saving this node claims that somebody reviewed its content.
   */
  public function isClaimed(NodeInterface $node): bool {
    return $this->isModerated($node)
      && in_array($node->get('moderation_state')->value, self::REVIEWED_STATES, TRUE);
  }

  /**
   * Whether a node may be saved in its state.
   *
   * Matters for states that vouch for the content or replace what is online.
   * They are for the newest revision, which the review steps are about, and for
   * the live one, which may be saved again or archived. An older revision may
   * have been corrected or restricted since.
   *
   * Call it in the transaction that saves the node. It locks the document, so
   * that nobody can publish another revision between this check and the save.
   */
  public function maySave(NodeInterface $node): bool {
    $archives = $this->isModerated($node) && $node->get('moderation_state')->value === 'archived';
    if (!$archives && !$this->isClaimed($node)) {
      return TRUE;
    }
    // Straight from the table: entity caches may be older than the lock.
    $query = $this->database->select('node', 'n')
      ->fields('n', ['vid'])
      ->condition('nid', $node->id());
    $query->forUpdate();
    $live_id = (int) $query->execute()->fetchField();
    $live = $this->loadRevision($live_id);
    $newest = $this->newestRevision($node);
    $loaded_id = (int) $node->getLoadedRevisionId();
    if ($archives) {
      return !$live->isPublished() || $loaded_id === $live_id || $loaded_id === (int) $newest->getRevisionId();
    }
    if ($loaded_id === (int) $newest->getRevisionId() && !$this->differences($node, $newest)) {
      return TRUE;
    }
    return $node->get('moderation_state')->value === 'published'
      && $live->isPublished()
      && $loaded_id === $live_id
      && !$this->differences($node, $live);
  }

  /**
   * Returns the labels of fields that differ from the newest revision.
   */
  public function changedFields(NodeInterface $node): array {
    return $this->differences($node, $this->newestRevision($node));
  }

  /**
   * Whether the node exists and goes through review steps.
   */
  private function isModerated(NodeInterface $node): bool {
    return !$node->isNew() && $this->moderationInformation->isModeratedEntity($node);
  }

  /**
   * Loads the newest revision, published or not.
   */
  private function newestRevision(NodeInterface $node): NodeInterface {
    // Not NodeStorage::getLatestRevisionId(), which remembers its answer.
    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->latestRevision()
      ->accessCheck(FALSE)
      ->condition('nid', $node->id())
      ->execute();
    return $this->loadRevision((int) key($ids));
  }

  /**
   * Loads a revision as it is stored.
   */
  private function loadRevision(int $vid): NodeInterface {
    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    $revision = $storage->loadRevisionUnchanged($vid);
    assert($revision instanceof NodeInterface);
    return $revision;
  }

  /**
   * Returns the labels of fields that differ between two revisions.
   */
  private function differences(NodeInterface $node, NodeInterface $reviewed): array {
    $changed = [];
    foreach ($node->getFields(FALSE) as $name => $items) {
      if (!in_array($name, self::BOOKKEEPING, TRUE)
        && $this->storedValues($items) !== $this->storedValues($reviewed->get($name))) {
        $changed[] = (string) $items->getFieldDefinition()->getLabel();
      }
    }
    return $changed;
  }

  /**
   * Reduces a field to what it says, for comparison.
   *
   * Saving an unchanged form still turns NULL into an empty string and numbers
   * into strings, and sets the display flag of files. An object that was just
   * saved holds FALSE where the database returns '0'. FieldItemList::equals()
   * reports all of these as changes.
   */
  private function storedValues(FieldItemListInterface $items): array {
    $columns = array_keys($items->getFieldDefinition()->getFieldStorageDefinition()->getColumns());
    $values = [];
    foreach ($items as $item) {
      if ($item->isEmpty()) {
        continue;
      }
      $value = array_intersect_key($item->getValue(), array_flip($columns));
      if ($items->getFieldDefinition()->getType() === 'file') {
        unset($value['display']);
      }
      $value = array_filter($value, static fn (mixed $part): bool => !in_array($part, [NULL, '', []], TRUE));
      ksort($value);
      $values[] = array_map(static fn (mixed $part): mixed => match (TRUE) {
        is_bool($part) => (string) (int) $part,
        is_scalar($part) => (string) $part,
        default => $part,
      }, $value);
    }
    return $values;
  }

}
