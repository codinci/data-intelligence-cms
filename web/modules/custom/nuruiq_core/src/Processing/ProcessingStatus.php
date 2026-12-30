<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Processing;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Where a document is in the ingestion pipeline.
 *
 * Deliberately independent of the editorial (moderation) state.
 */
enum ProcessingStatus: string {

  case NotSubmitted = 'not_submitted';
  case Queued = 'queued';
  case Processing = 'processing';
  case NeedsReview = 'needs_review';
  case Completed = 'completed';
  case Failed = 'failed';
  // No longer published, but the engine has not confirmed the removal.
  case Removing = 'removing';

  /**
   * Returns the status in words.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::NotSubmitted => new TranslatableMarkup('Not sent'),
      self::Queued => new TranslatableMarkup('Waiting'),
      self::Processing => new TranslatableMarkup('In progress'),
      self::NeedsReview => new TranslatableMarkup('Needs review'),
      self::Completed => new TranslatableMarkup('Completed'),
      self::Failed => new TranslatableMarkup('Failed'),
      self::Removing => new TranslatableMarkup('Being removed'),
    };
  }

  /**
   * Returns the labels of all, by value.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The labels.
   */
  public static function labels(): array {
    $labels = [];
    foreach (self::cases() as $status) {
      $labels[$status->value] = $status->label();
    }
    return $labels;
  }

}
