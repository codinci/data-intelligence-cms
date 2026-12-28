<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Command;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\nuruiq_ingestion\Dispatcher;
use Drupal\nuruiq_ingestion\EngineClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sends published documents to the engine and updates their status.
 */
#[AsCommand(
  name: 'nuruiq:ingest',
  description: 'Sends published documents to the engine and updates their processing status.',
)]
final class DispatchCommand {

  public function __construct(
    private readonly Dispatcher $dispatcher,
    private readonly EngineClient $engine,
    #[Autowire(service: 'entity.memory_cache')]
    private readonly MemoryCacheInterface $entityCache,
  ) {}

  /**
   * Runs the dispatcher once, or repeatedly for a while.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option('Keep running for this many seconds, then stop so that a supervisor can start a fresh process.')]
    int $watch = 0,
  ): int {
    if (!$this->engine->isConfigured()) {
      $output->writeln('No engine is configured: set ENGINE_URL and INGESTION_SECRET.');
      return Command::FAILURE;
    }
    $end = time() + $watch;
    do {
      $handled = $this->dispatcher->run();
      if ($handled || !$watch) {
        $output->writeln(sprintf('Handled %d documents.', $handled));
      }
      // Other processes change content while this one runs.
      $this->entityCache->deleteAll();
      if ($watch) {
        sleep(3);
      }
    } while (time() < $end);
    return Command::SUCCESS;
  }

}
