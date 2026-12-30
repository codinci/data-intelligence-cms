<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\Access\DocumentGrants;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusItemList;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;

/**
 * Hook implementations for NuruIQ Core.
 */
final class NuruiqCoreHooks {

  public function __construct(
    private readonly ProcessingStatusRepository $processingStatus,
  ) {}

  /**
   * Implements hook_node_access_records().
   */
  #[Hook('node_access_records')]
  public function nodeAccessRecords(NodeInterface $node): array {
    return DocumentGrants::records($node);
  }

  /**
   * Implements hook_node_grants().
   */
  #[Hook('node_grants')]
  public function nodeGrants(AccountInterface $account, string $operation): array {
    return DocumentGrants::forAccount($account, $operation);
  }

  /**
   * Implements hook_entity_base_field_info().
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'node') {
      return [];
    }
    return [
      'processing_status' => BaseFieldDefinition::create('list_string')
        ->setLabel(new TranslatableMarkup('Processing status'))
        ->setDescription(new TranslatableMarkup('Set by the ingestion pipeline, never by editors.'))
        ->setSetting('allowed_values', ProcessingStatus::labels())
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setClass(ProcessingStatusItemList::class)
        ->setDisplayConfigurable('view', TRUE),
    ];
  }

  /**
   * Implements hook_entity_field_access().
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account): AccessResultInterface {
    if ($field_definition->getName() !== 'processing_status' || $field_definition->getTargetEntityTypeId() !== 'node') {
      return AccessResult::neutral();
    }
    if ($operation === 'edit') {
      return AccessResult::forbidden('Processing status is set by the pipeline.');
    }
    return AccessResult::forbiddenIf(!$account->hasPermission('view document processing status'))
      ->cachePerPermissions();
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for nodes.
   */
  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    $this->processingStatus->delete((int) $node->id());
  }

}
