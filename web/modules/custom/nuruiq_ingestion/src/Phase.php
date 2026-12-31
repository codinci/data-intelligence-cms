<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * What the dispatcher has to do next for a document.
 */
enum Phase: string {

  case Send = 'send';
  // The engine should have the document. If not, it is sent.
  case Reprocess = 'reprocess';
  case Poll = 'poll';
  // The document is done. What follows is about the figures in it.
  case Figures = 'figures';
  case Review = 'review';
  case Done = 'done';
  case Failed = 'failed';
  case Remove = 'remove';

}
