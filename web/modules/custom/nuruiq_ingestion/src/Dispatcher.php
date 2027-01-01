<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Core\Database\Connection;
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
  // Many more than the figures that are copied fill.
  private const int MAX_PAGES = 100;
  private const string LOCK = 'nuruiq_ingestion.dispatcher';
  // Longer than two requests may take, including their timeouts.
  private const float LOCK_SECONDS = 150.0;

  public function __construct(
    private readonly Outbox $outbox,
    private readonly EngineClient $engine,
    private readonly DocumentPayload $payload,
    private readonly Figures $figures,
    private readonly Connection $database,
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
      if ($item->phase === Phase::Send || $item->phase === Phase::Reprocess) {
        // While the engine still has the figures that they are about. If they
        // are outdated already, the page asks people to look again.
        $response = $this->passOn($item, $node);
        if ($response && !$response->isOutdated()) {
          // Decisions can wait for as long as it takes. This does not count as
          // an attempt to send the document.
          $response->mayPass()
            ? $this->outbox->advance($item, $item->phase, $item->attempts, $this->pollDelay(self::MAX_SEND_ATTEMPTS), error_code: $response->errorCode(), warnings: $item->warnings)
            : $this->fail($item, $response->errorCode());
          return;
        }
      }
      match ($item->phase) {
        Phase::Send => $this->send($item, $node),
        Phase::Reprocess => $this->reprocess($item, $node),
        Phase::Figures => $this->fetch($item, $node),
        Phase::Review => $this->review($item, $node),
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
   * It gets the document first, in case it lacks it or its file, or the owner
   * changed. That alone has nothing read again that it knew. If the file is
   * gone here, the engine may still have it.
   */
  private function reprocess(OutboxItem $item, NodeInterface $node): void {
    $response = is_readable((string) DocumentPayload::file($node)?->getFileUri()) ? $this->register($item, $node) : NULL;
    if (!$response || $response->code === 200) {
      $response = $this->engine->reprocess((string) $node->uuid(), $item->vid, $item->correlationId);
      if ($response->errorCode() === 'unknown_document') {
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
    $warnings = $response->warnings();
    $searched = is_array($response->data['observations'] ?? NULL);
    if (!$searched && !in_array('domain_unsupported', $warnings, TRUE)) {
      // An engine that is older than the figures does not say so.
      $warnings[] = 'figures_not_searched';
    }
    match ($status) {
      ProcessingStatus::Failed => $this->fail($item, is_string($response->data['error_code'] ?? NULL) ? $response->data['error_code'] : 'unknown', $response->errorDetail()),
      ProcessingStatus::Completed, ProcessingStatus::NeedsReview => $searched
        ? $this->outbox->advance($item, Phase::Figures, $attempts, status: $status, warnings: $warnings)
        : $this->finish($item, [], $warnings, $status),
      default => $this->outbox->advance($item, Phase::Poll, $attempts, $this->pollDelay($attempts), $status),
    };
  }

  /**
   * Copies the figures of a document, so that pages need not ask the engine.
   */
  private function fetch(OutboxItem $item, NodeInterface $node): void {
    $figures = [];
    $pages = 0;
    $counts = NULL;
    $warnings = $item->warnings;
    // If there are too many, those are missing that need nobody.
    foreach (Figures::STATUSES as $status) {
      $after = 0;
      $number = 0;
      do {
        // One document can take more requests than the lock allows for.
        if (!$this->lock->acquire(self::LOCK, self::LOCK_SECONDS)) {
          return;
        }
        $response = $this->engine->figures((string) $node->uuid(), $status, $after, $item->correlationId);
        if ($response->code !== 200) {
          $this->withoutFigures($item, $response);
          return;
        }
        $found = $response->figures($status, $after);
        $after = $response->data['next'] ?? NULL;
        $number += count($found ?? []);
        $is_right = $found !== NULL
          && ($response->data['document_uuid'] ?? NULL) === $node->uuid()
          // The engine has just said that it is done with this one.
          && ($response->data['revision_id'] ?? NULL) === $item->vid
          && !array_intersect_key($figures, $found)
          && $response->hasCounts()
          && $response->data['counts'] == ($counts ??= $response->data['counts'])
          && ($after !== NULL || $number === $counts[$status])
          && ++$pages <= self::MAX_PAGES;
        if (!$is_right) {
          // Asking again would give the same. A person can start over.
          $this->finish($item, [], [...$item->warnings, 'figures_unavailable']);
          return;
        }
        $figures += $found;
        if (count($figures) > Figures::MAX || ($after !== NULL && count($figures) === Figures::MAX)) {
          $figures = array_slice($figures, 0, Figures::MAX);
          $warnings[] = 'figures_truncated';
          break 2;
        }
      } while ($after !== NULL);
    }
    $this->finish($item, $figures, $warnings);
  }

  /**
   * Passes decisions on, and starts over if they were about something else.
   */
  private function review(OutboxItem $item, NodeInterface $node): void {
    $response = $this->passOn($item, $node);
    $warnings = array_diff($item->warnings, ['decisions_refused']);
    if (!$response) {
      $this->outbox->advance($item, Phase::Done, warnings: $warnings);
    }
    elseif ($response->isOutdated()) {
      // If the engine lost the whole document, it is sent again after that.
      $this->outbox->advance($item, Phase::Figures, warnings: $warnings);
    }
    elseif ($response->mayPass()) {
      $this->retryOrFail($item, $response->errorCode());
    }
    else {
      // As with a wrong key. The decisions stay until somebody starts over.
      $warnings[] = 'decisions_refused';
      $this->outbox->advance($item, Phase::Done, error_code: $response->errorCode(), warnings: $warnings);
    }
  }

  /**
   * Tells the engine what people decided, in the order in which they did.
   *
   * @return \Drupal\nuruiq_ingestion\EngineResponse|null
   *   The answer if one was not a success.
   */
  private function passOn(OutboxItem $item, NodeInterface $node): ?EngineResponse {
    foreach ($this->figures->pending($item->nid) as $decision) {
      if (!$this->lock->acquire(self::LOCK, self::LOCK_SECONDS)) {
        return new EngineResponse(0);
      }
      $response = $this->engine->review((string) $node->uuid(), $decision, $item->correlationId);
      if ($response->isOutdated()) {
        // The others can be about figures that are still there.
        $this->figures->outdate($decision);
        continue;
      }
      if ($response->code !== 200) {
        return $response;
      }
      if (!$response->hasCounts()) {
        return EngineResponse::invalid();
      }
      $this->figures->decided($item->nid, $decision);
    }
    // Perhaps since an earlier attempt that was interrupted.
    return $this->figures->areOutdated($item->nid) ? new EngineResponse(409) : NULL;
  }

  /**
   * Handles an answer without figures. The document itself is done.
   */
  private function withoutFigures(OutboxItem $item, EngineResponse $response): void {
    if ($response->mayPass()) {
      $this->retryOrFail($item, $response->errorCode());
    }
    elseif ($response->errorCode() === 'unknown_document') {
      $this->outbox->advance($item, Phase::Send, status: ProcessingStatus::Queued);
    }
    else {
      $this->finish($item, [], [...$item->warnings, 'figures_unavailable']);
    }
  }

  /**
   * Stores the figures of a document, and has nothing more to do for it.
   */
  private function finish(OutboxItem $item, array $figures, array $warnings, ?ProcessingStatus $status = NULL): bool {
    $transaction = $this->database->startTransaction();
    try {
      // First, because it locks the row and shows whether this is outdated.
      if (!$this->outbox->advance($item, Phase::Done, status: $status, warnings: $warnings)) {
        return FALSE;
      }
      if (!$this->figures->replace($item->nid, $item->vid, $figures)) {
        $this->outbox->warn($item->nid, 'decisions_lost');
      }
    }
    catch (\Exception $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return TRUE;
  }

  /**
   * Schedules another attempt. Gives up on sending after many.
   *
   * Never gives up on a removal: the engine would keep what nobody may see.
   */
  private function retryOrFail(OutboxItem $item, string $error_code): void {
    $attempts = $item->attempts + 1;
    if (in_array($item->phase, [Phase::Poll, Phase::Figures, Phase::Review], TRUE)) {
      // The engine has the document, so not reaching it is no verdict on it.
      $this->outbox->advance($item, $item->phase, $attempts, $this->pollDelay($attempts), error_code: $error_code, warnings: $item->warnings);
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
    $this->outbox->advance($item, $item->phase, $attempts, random_int(intdiv($delay, 2), $delay), error_code: $error_code, warnings: $item->warnings);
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
   * Asks often at first, then every five minutes at most.
   *
   * Random, like the delay after a failure.
   */
  private function pollDelay(int $attempts): int {
    $delay = min(5 * 2 ** min($attempts, 6), 300);
    return random_int(intdiv($delay, 2), $delay);
  }

}
