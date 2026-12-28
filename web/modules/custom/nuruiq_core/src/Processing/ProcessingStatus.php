<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Processing;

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

}
