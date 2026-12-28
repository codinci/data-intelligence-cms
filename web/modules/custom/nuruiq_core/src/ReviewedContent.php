<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core;

use Drupal\content_moderation\ModerationInformationInterface;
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
  ) {}

  /**
   * Whether saving this node claims that somebody reviewed its content.
   */
  public function isClaimed(NodeInterface $node): bool {
    return !$node->isNew()
      && $this->moderationInformation->isModeratedEntity($node)
      && in_array($node->get('moderation_state')->value, self::REVIEWED_STATES, TRUE);
  }

  /**
   * Whether the claim is true.
   *
   * It is for the newest revision, which the review steps are about, and for
   * what is online already. Any older revision needs a new review: the content
   * may have been corrected or restricted since.
   */
  public function isReviewed(NodeInterface $node): bool {
    $newest = $this->newestRevision($node);
    if ($node->getLoadedRevisionId() == $newest->getRevisionId() && !$this->differences($node, $newest)) {
      return TRUE;
    }
    $live = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
    assert($live instanceof NodeInterface);
    return $node->get('moderation_state')->value === 'published'
      && $live->isPublished()
      && !$this->differences($node, $live);
  }

  /**
   * Returns the labels of fields that differ from the newest revision.
   */
  public function changedFields(NodeInterface $node): array {
    return $this->differences($node, $this->newestRevision($node));
  }

  /**
   * Loads the newest revision, published or not.
   */
  private function newestRevision(NodeInterface $node): NodeInterface {
    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    $newest = $storage->loadRevisionUnchanged($storage->getLatestRevisionId($node->id()));
    assert($newest instanceof NodeInterface);
    return $newest;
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
