<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Command;

use Drupal\nuruiq_core\ReferenceData\ReferenceDataSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Seeds reference taxonomy terms.
 */
#[AsCommand(
  name: 'nuruiq:seed',
  description: 'Creates missing reference terms. Safe to run repeatedly.',
)]
final class SeedCommand {

  public function __construct(private readonly ReferenceDataSeeder $seeder) {}

  /**
   * Runs the seeder.
   */
  public function __invoke(OutputInterface $output): int {
    $output->writeln(sprintf('Created %d reference terms.', $this->seeder->seed()));
    return Command::SUCCESS;
  }

}
