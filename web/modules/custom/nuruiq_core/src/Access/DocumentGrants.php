<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Maps document visibility to node access grants.
 *
 * The database applies grants inside entity queries. hook_node_access() only
 * runs on loaded nodes, so with it lists, counts and pagers would still reveal
 * that a restricted document exists.
 */
final class DocumentGrants {

  public const string PUBLIC_LEVEL = 'public';
  public const string VIEW_RESTRICTED = 'view restricted documents';

  private const string REALM_PUBLIC = 'nuruiq_public';
  private const string REALM_RESTRICTED = 'nuruiq_restricted';
  private const string REALM_UNPUBLISHED = 'nuruiq_unpublished';
  private const string REALM_AUTHOR = 'nuruiq_author';

  /**
   * Returns the realms that may view a node.
   */
  public static function records(NodeInterface $node): array {
    $records = [];
    if (!$node->isPublished()) {
      $records[] = self::viewRecord(self::REALM_UNPUBLISHED);
    }
    elseif (self::isPublic($node)) {
      $records[] = self::viewRecord(self::REALM_PUBLIC);
    }
    else {
      $records[] = self::viewRecord(self::REALM_RESTRICTED);
    }
    // Never for uid 0, or every anonymous visitor would be "the author".
    if ($node->getOwnerId() > 0) {
      $records[] = self::viewRecord(self::REALM_AUTHOR, (int) $node->getOwnerId());
    }
    return $records;
  }

  /**
   * Returns the realms an account belongs to.
   */
  public static function forAccount(AccountInterface $account, string $operation): array {
    if ($operation !== 'view') {
      return [];
    }
    $grants = [self::REALM_PUBLIC => [1]];
    if ($account->hasPermission(self::VIEW_RESTRICTED)) {
      $grants[self::REALM_RESTRICTED] = [1];
    }
    if ($account->hasPermission('view any unpublished content')) {
      $grants[self::REALM_UNPUBLISHED] = [1];
    }
    if ($account->isAuthenticated()) {
      $grants[self::REALM_AUTHOR] = [(int) $account->id()];
    }
    return $grants;
  }

  /**
   * Decides whether a node is public. Fails closed.
   *
   * Types without the field (organisations, projects) are public. On types with
   * it, anything but an explicit "public", including no value, is restricted.
   */
  private static function isPublic(NodeInterface $node): bool {
    return !$node->hasField('field_access_level')
      || $node->get('field_access_level')->value === self::PUBLIC_LEVEL;
  }

  /**
   * Builds a view-only grant record.
   */
  private static function viewRecord(string $realm, int $gid = 1): array {
    return [
      'realm' => $realm,
      'gid' => $gid,
      'grant_view' => 1,
      // Update and delete stay with the ordinary content type permissions.
      'grant_update' => 0,
      'grant_delete' => 0,
    ];
  }

}
