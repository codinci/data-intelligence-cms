<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

/**
 * What the dispatcher has to do next for a document.
 */
enum Phase: string {

  case Send = 'send';
  case Poll = 'poll';
  case Done = 'done';
  case Failed = 'failed';
  case Remove = 'remove';

}
