<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\Access\DocumentGrants;

/**
 * Describes a published document in the terms of the ingestion contract.
 */
final class DocumentPayload {

  /**
   * Whether the engine should have this revision.
   *
   * A reference to a deleted file does not count as a file. A file that cannot
   * be read does: a fault of the disk is not a decision to withdraw.
   */
  public static function isSendable(NodeInterface $node): bool {
    return $node->hasField('field_document')
      && self::file($node) !== NULL
      && $node->isPublished()
      && $node->isDefaultRevision();
  }

  /**
   * Returns the file of a document.
   */
  public static function file(NodeInterface $node): ?FileInterface {
    $file = $node->get('field_document')->entity;
    return $file instanceof FileInterface ? $file : NULL;
  }

  /**
   * Builds the metadata part.
   *
   * @throws \RuntimeException
   *   When the file cannot be read.
   */
  public function build(NodeInterface $node, FileInterface $file): array {
    $uri = $file->getFileUri();
    $size = is_file($uri) ? filesize($uri) : FALSE;
    $hash = $size === FALSE ? FALSE : hash_file('sha256', $uri);
    if ($size === FALSE || $hash === FALSE) {
      throw new \RuntimeException('The file of the document cannot be read.');
    }
    return [
      'schema_version' => 1,
      'document_uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'bundle' => $node->bundle(),
      'title' => $node->label(),
      // The rule that guards the page also decides what the engine is told.
      'access_level' => DocumentGrants::isPublic($node) ? 'public' : 'restricted',
      // Authors may read what they wrote. Documents of a deleted account belong
      // to the anonymous user, and so to nobody.
      'owner' => $node->getOwnerId() > 0 ? $node->getOwner()->uuid() : NULL,
      'language' => $node->get('field_document_language')->value,
      'licence' => $node->get('field_licence')->value,
      'publication_date' => $node->get('field_publication_date')->value,
      'domain' => $this->keys($node, 'field_domain')[0] ?? NULL,
      'countries' => $this->keys($node, 'field_countries'),
      'source_url' => $node->get('field_source_url')->uri,
      'file' => [
        'name' => $file->getFilename(),
        'sha256' => $hash,
        'bytes' => $size,
      ],
    ];
  }

  /**
   * Returns the stable keys of the terms in a field.
   *
   * @return string[]
   *   The keys. Terms without one are left out.
   */
  private function keys(NodeInterface $node, string $field): array {
    $keys = [];
    foreach ($node->get($field)->referencedEntities() as $term) {
      $keys[] = $term->get('field_key')->value;
    }
    return array_values(array_filter($keys, static fn (?string $key): bool => $key !== NULL && $key !== ''));
  }

}
