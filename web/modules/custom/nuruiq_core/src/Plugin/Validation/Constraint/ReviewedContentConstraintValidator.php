<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Plugin\Validation\Constraint;

use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Compares a node with the revision that was reviewed.
 */
final class ReviewedContentConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * States that vouch for the content somebody reviewed.
   */
  private const array REVIEWED_STATES = ['approved', 'published'];

  /**
   * Fields that describe the save, not the content.
   */
  private const array BOOKKEEPING = [
    'vid', 'status', 'changed', 'revision_timestamp', 'revision_uid',
    'revision_log', 'revision_default', 'revision_translation_affected',
  ];

  public function __construct(
    private readonly ModerationInformationInterface $moderationInformation,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($value instanceof NodeInterface && $constraint instanceof ReviewedContentConstraint);
    if ($value->isNew() || !$this->moderationInformation->isModeratedEntity($value)) {
      return;
    }
    $new_state = $value->get('moderation_state')->value;
    if (!in_array($new_state, self::REVIEWED_STATES, TRUE)
      || $this->moderationInformation->getOriginalState($value)->id() === $new_state) {
      return;
    }

    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    $reviewed = $storage->loadRevisionUnchanged($storage->getLatestRevisionId($value->id()));
    assert($reviewed instanceof NodeInterface);

    $changed = [];
    foreach ($value->getFields(FALSE) as $name => $items) {
      if (!in_array($name, self::BOOKKEEPING, TRUE)
        && $this->storedValues($items) !== $this->storedValues($reviewed->get($name))) {
        $changed[] = $items->getFieldDefinition()->getLabel();
      }
    }
    if ($changed) {
      $this->context->addViolation($constraint->message, ['%fields' => implode(', ', $changed)]);
    }
  }

  /**
   * Reduces a field to what it says, for comparison.
   *
   * Saving an unchanged form still turns NULL into an empty string and numbers
   * into strings, and sets the display flag of files. FieldItemList::equals()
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
      $values[] = array_map(static fn (mixed $part): mixed => is_scalar($part) ? (string) $part : $part, $value);
    }
    return $values;
  }

}
