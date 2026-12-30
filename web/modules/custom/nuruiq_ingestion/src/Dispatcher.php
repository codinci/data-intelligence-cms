<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Works through the outbox: sends documents, then asks how they are doing.
 *
 * Delivery is at least once. The engine recognises repeats, so a crash between
 * sending and recording is harmless.
 */
final class Dispatcher {

  private const int MAX_SEND_ATTEMPTS = 10;
  private const string LOCK = 'nuruiq_ingestion.dispatcher';
  // Longer than two requests may take, including their timeouts.
  private const float LOCK_SECONDS = 150.0;

  public function __construct(
    private readonly Outbox $outbox,
    private readonly EngineClient $engine,
    private readonly DocumentPayload $payload,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
    #[Autowire(service: 'logger.channel.default')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Handles everything that is due.
   *
   * @return int
   *   How many documents were handled.
   */
  public function run(int $limit = 50): int {
    $handled = 0;
    if (!$this->engine->isConfigured() || !$this->lock->acquire(self::LOCK, self::LOCK_SECONDS)) {
      return $handled;
    }
    try {
      foreach ($this->outbox->due($limit) as $item) {
        // Extend the lock. Stop if it expired and somebody else has it now.
        if (!$this->lock->acquire(self::LOCK, self::LOCK_SECONDS)) {
          break;
        }
        $this->handle($item);
        $handled++;
      }
    }
    finally {
      $this->lock->release(self::LOCK);
    }
    return $handled;
  }

  /**
   * Takes the next step for one document.
   */
  private function handle(OutboxItem $item): void {
    try {
      $node = $this->entityTypeManager->getStorage('node')->loadUnchanged($item->nid);
      // Check again now: the row may describe a state that has passed.
      if (!$node instanceof NodeInterface || !DocumentPayload::isSendable($node)) {
        $item->phase === Phase::Remove
          ? $this->withdraw($item, $item->vid)
          : $this->outbox->withdraw($item->nid, $item->vid, $item->correlationId, !$node, $item->token);
        return;
      }
      if ($item->phase === Phase::Remove || (int) $node->getRevisionId() !== $item->vid) {
        $this->outbox->add($item->nid, (string) $node->uuid(), (int) $node->getRevisionId(), $item->correlationId, $item->token);
        return;
      }
      if ($item->withdrawnVid !== NULL) {
        $this->withdraw($item, $item->withdrawnVid);
        return;
      }
      match ($item->phase) {
        Phase::Send => $this->send($item, $node),
        Phase::Reprocess => $this->reprocess($item, $node),
        default => $this->poll($item, $node),
      };
    }
    catch (\Exception $exception) {
      // One broken document must not hold up the others.
      $this->logger->error('Dispatching document @nid failed: @message', [
        '@nid' => $item->nid,
        '@message' => $exception->getMessage(),
      ]);
      $this->retryOrFail($item, 'dispatch_error');
    }
  }

  /**
   * Has the engine delete a document up to a revision.
   */
  private function withdraw(OutboxItem $item, int $vid): void {
    $response = $this->engine->remove($item->uuid, $vid, $item->correlationId);
    if ($response->code !== 204) {
      $this->retryOrFail($item, $response->errorCode());
    }
    elseif ($item->phase === Phase::Remove) {
      $this->outbox->forget($item);
    }
    else {
      $this->outbox->withdrawn($item);
    }
  }

  /**
   * Sends a document.
   */
  private function send(OutboxItem $item, NodeInterface $node): void {
    $response = $this->register($item, $node);
    if ($response->code === 200 || $response->code === 202) {
      $this->follow($item, $node, $response, 0);
    }
    elseif ($response->mayPass()) {
      $this->retryOrFail($item, $response->errorCode());
    }
    else {
      $this->fail($item, $response->errorCode());
    }
  }

  /**
   * Gives a document and its file to the engine.
   */
  private function register(OutboxItem $item, NodeInterface $node): EngineResponse {
    $file = DocumentPayload::file($node) ?? throw new \LogicException('Sendable documents have a file.');
    return $this->engine->register($this->payload->build($node, $file), $file->getFileUri(), $item->correlationId);
  }

  /**
   * Has the engine read a document again.
   *
   * If the engine lacks the document or its file, it gets both. A document that
   * it knew is not read then, so the question stays open.
   */
  private function reprocess(OutboxItem $item, NodeInterface $node): void {
    $response = $this->engine->reprocess((string) $node->uuid(), $item->vid, $item->correlationId);
    if ($response->errorCode() === 'unknown_document') {
      $response = $this->register($item, $node);
      if ($response->code === 200) {
        $item->attempts + 1 < self::MAX_SEND_ATTEMPTS
          ? $this->outbox->advance($item, Phase::Reprocess, $item->attempts + 1)
          : $this->fail($item, 'unknown_document');
        return;
      }
    }
    if ($response->code === 200 || $response->code === 202) {
      $this->follow($item, $node, $response, 0);
    }
    elseif ($response->mayPass()) {
      $this->retryOrFail($item, $response->errorCode());
    }
    else {
      // Sending it would change nothing: the engine returns the old result.
      $this->fail($item, $response->code === 404 ? 'engine_outdated' : $response->errorCode());
    }
  }

  /**
   * Asks for the state of a document that was sent.
   */
  private function poll(OutboxItem $item, NodeInterface $node): void {
    $response = $this->engine->status((string) $node->uuid(), $item->correlationId);
    if ($response->code === 200) {
      $this->follow($item, $node, $response, $item->attempts + 1);
    }
    elseif ($response->code === 404) {
      // The engine lost it, for example after restoring a backup.
      $this->outbox->advance($item, Phase::Send, status: ProcessingStatus::Queued);
    }
    elseif ($response->mayPass()) {
      $this->retryOrFail($item, $response->errorCode());
    }
    else {
      $this->fail($item, $response->errorCode());
    }
  }

  /**
   * Records the state that the engine reported.
   */
  private function follow(OutboxItem $item, NodeInterface $node, EngineResponse $response, int $attempts): void {
    $revision = $response->data['revision_id'] ?? NULL;
    $status = is_string($response->data['status'] ?? NULL) ? ProcessingStatus::tryFrom($response->data['status']) : NULL;
    if (($response->data['document_uuid'] ?? NULL) !== $node->uuid()
      || !is_int($revision)
      // Only the CMS uses these two.
      || !$status || $status === ProcessingStatus::NotSubmitted || $status === ProcessingStatus::Removing) {
      $this->fail($item, 'invalid_response');
      return;
    }
    if ($revision < $item->vid) {
      $this->outbox->advance($item, Phase::Send, status: ProcessingStatus::Queued);
      return;
    }
    if ($revision > $item->vid) {
      $this->fail($item, 'revision_outdated');
      return;
    }
    match ($status) {
      ProcessingStatus::Failed => $this->fail($item, is_string($response->data['error_code'] ?? NULL) ? $response->data['error_code'] : 'unknown', $response->errorDetail()),
      ProcessingStatus::Completed, ProcessingStatus::NeedsReview => $this->outbox->advance($item, Phase::Done, status: $status, warnings: $response->warnings()),
      default => $this->outbox->advance($item, Phase::Poll, $attempts, $this->pollDelay($attempts), $status),
    };
  }

  /**
   * Schedules another attempt. Gives up on sending after many.
   *
   * Never gives up on a removal: the engine would keep what nobody may see.
   */
  private function retryOrFail(OutboxItem $item, string $error_code): void {
    $attempts = $item->attempts + 1;
    if ($item->phase === Phase::Poll) {
      // The engine has the document, so not reaching it is no verdict on it.
      $this->outbox->advance($item, Phase::Poll, $attempts, $this->pollDelay($attempts), error_code: $error_code);
      return;
    }
    if ($item->withdrawnVid !== NULL) {
      $this->logger->error('The engine may still have document @nid up to revision @vid, which was withdrawn: @code (@correlation_id)', [
        '@nid' => $item->nid,
        '@vid' => $item->withdrawnVid,
        '@code' => $error_code,
        '@correlation_id' => $item->correlationId,
      ]);
    }
    elseif ($attempts >= self::MAX_SEND_ATTEMPTS) {
      $this->fail($item, $error_code);
      return;
    }
    // From half a minute up to an hour. Random, so that documents which failed
    // together do not all return together.
    $delay = min(30 * 2 ** ($attempts - 1), 3600);
    $this->outbox->advance($item, $item->phase, $attempts, random_int(intdiv($delay, 2), $delay), error_code: $error_code);
  }

  /**
   * Gives up until a person asks for a retry or publishes a new revision.
   */
  private function fail(OutboxItem $item, string $error_code, ?string $error_detail = NULL): void {
    if (!$this->outbox->advance($item, Phase::Failed, $item->attempts, status: ProcessingStatus::Failed, error_code: $error_code, error_detail: $error_detail)) {
      return;
    }
    $this->logger->error('Processing document @nid, revision @vid, failed: @code (@correlation_id)', [
      '@nid' => $item->nid,
      '@vid' => $item->vid,
      '@code' => $error_code,
      '@correlation_id' => $item->correlationId,
    ]);
  }

  /**
   * Asks often at first, then once every five minutes.
   */
  private function pollDelay(int $attempts): int {
    return min(5 * 2 ** min($attempts, 6), 300);
  }

}
