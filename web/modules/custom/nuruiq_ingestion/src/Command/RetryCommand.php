<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\nuruiq_ingestion\Hook\NuruiqIngestionHooks;
use Drupal\nuruiq_ingestion\Outbox;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Schedules documents for sending again.
 */
#[AsCommand(
  name: 'nuruiq:ingest:retry',
  description: 'Schedules failed documents, or the given ones, for sending again.',
)]
final class RetryCommand {

  public function __construct(
    private readonly Outbox $outbox,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NuruiqIngestionHooks $hooks,
  ) {}

  /**
   * Schedules the documents.
   */
  public function __invoke(
    OutputInterface $output,
    #[Argument('Node IDs. Without any, all failed documents.')]
    array $nids = [],
  ): int {
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids ?: $this->outbox->failed());
    foreach ($nodes as $node) {
      // Same rules as for a save: unpublished documents are never scheduled.
      $this->hooks->nodeSaved($node);
    }
    $output->writeln(sprintf('Checked %d documents.', count($nodes)));
    return Command::SUCCESS;
  }

}
