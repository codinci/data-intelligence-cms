<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Processing;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * Computed field exposing the processing status on document nodes.
 */
final class ProcessingStatusItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $node = $this->getEntity();
    // Only bundles that carry a file are ever processed.
    if (!$node->hasField('field_document')) {
      return;
    }
    $status = $node->isNew()
      ? ProcessingStatus::NotSubmitted
      // Field item lists are typed data and cannot receive injected services.
      : \Drupal::service(ProcessingStatusRepository::class)->get((int) $node->id());
    $this->list[0] = $this->createItem(0, $status->value);
  }

}
