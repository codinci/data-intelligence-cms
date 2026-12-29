<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_ingestion\DocumentPayload;
use Drupal\nuruiq_ingestion\Outbox;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Schedules documents for processing or removing again.
 */
#[AsCommand(
  name: 'nuruiq:ingest:retry',
  description: 'Schedules failed documents and removals, or the given ones, once more.',
)]
final class RetryCommand {

  public function __construct(
    private readonly Outbox $outbox,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Schedules the documents.
   */
  public function __invoke(
    OutputInterface $output,
    #[Argument('Node IDs. Without any, all failed documents.')]
    array $nids = [],
  ): int {
    $scheduled = 0;
    foreach (array_map(intval(...), $nids ?: $this->outbox->failed()) as $nid) {
      if ($this->outbox->retry($nid)) {
        $scheduled++;
        continue;
      }
      // Published before this module was installed, or not published at all.
      $node = $this->entityTypeManager->getStorage('node')->loadUnchanged($nid);
      if ($node instanceof NodeInterface && DocumentPayload::isSendable($node)) {
        $this->outbox->add($nid, (string) $node->uuid(), (int) $node->getRevisionId(), bin2hex(random_bytes(16)));
        $scheduled++;
      }
    }
    $output->writeln(sprintf('Scheduled %d documents.', $scheduled));
    return Command::SUCCESS;
  }

}
