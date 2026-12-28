<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_ingestion\DocumentPayload;
use Drupal\nuruiq_ingestion\Outbox;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Notices publications and removals.
 *
 * Only writes to the outbox: no HTTP during a request.
 */
final class NuruiqIngestionHooks {

  public function __construct(
    private readonly Outbox $outbox,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() and _update() for nodes.
   */
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function nodeSaved(NodeInterface $node): void {
    // A new draft of a published document changes nothing for readers.
    if (!$node->hasField('field_document') || !$node->isDefaultRevision()) {
      return;
    }
    if (DocumentPayload::isSendable($node)) {
      $this->outbox->add((int) $node->id(), (string) $node->uuid(), (int) $node->getRevisionId(), $this->correlationId());
    }
    else {
      $this->outbox->withdraw((int) $node->id(), (int) $node->getRevisionId(), $this->correlationId());
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for nodes.
   */
  #[Hook('node_delete')]
  public function nodeDeleted(NodeInterface $node): void {
    $this->outbox->withdraw((int) $node->id(), (int) $node->getRevisionId(), $this->correlationId(), deleted: TRUE);
  }

  /**
   * Links the later work to the request that caused it.
   */
  private function correlationId(): string {
    $given = $this->requestStack->getCurrentRequest()?->headers->get('X-Correlation-ID') ?? '';
    return preg_match('/^[0-9A-Za-z-]{8,64}$/D', $given) ? $given : bin2hex(random_bytes(16));
  }

}
