<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\Entity\File;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that restricted and unpublished documents never leak.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class DocumentAccessTest extends ExportedConfigTestBase {

  /**
   * Direct access and listings must always give the same answer.
   */
  #[DataProvider('visibility')]
  public function testVisibility(string $state, ?string $level, array $can_view): void {
    $node = $this->createReport($state, $level);
    $accounts = ['anonymous' => new AnonymousUserSession()];
    foreach (['authenticated', 'researcher', 'reviewer', 'editor', 'administrator'] as $role) {
      $accounts[$role] = $this->accountWithRole($role);
    }
    foreach ($accounts as $role => $account) {
      $expected = in_array($role, $can_view, TRUE);
      $this->assertSame($expected, $node->access('view', $account), "$role: direct access");
      $this->assertSame($expected, $this->isListed($node, $account), "$role: entity query");
    }
  }

  /**
   * Provides state, access level and the roles that may view the document.
   */
  public static function visibility(): array {
    $staff = ['reviewer', 'editor', 'administrator'];
    $everyone = ['anonymous', 'authenticated', 'researcher', ...$staff];
    return [
      'published public' => ['published', 'public', $everyone],
      'published restricted' => ['published', 'restricted', $staff],
      'published without a level fails closed' => ['published', NULL, $staff],
      'draft' => ['draft', 'public', $staff],
      'approved is not yet public' => ['approved', 'public', $staff],
      'archived' => ['archived', 'public', $staff],
    ];
  }

  /**
   * Installing the module closes the grant that opens every published node.
   *
   * Kernel tests start without that grant, so this recreates it as the
   * installer leaves it.
   */
  public function testInstallationRemovesDefaultGrant(): void {
    $anonymous = new AnonymousUserSession();
    $node = $this->createReport('published', 'restricted');
    $this->container->get('node.grant_storage')->writeDefault();
    $access = $this->container->get('entity_type.manager')->getAccessControlHandler('node');
    $access->resetCache();
    $this->assertTrue($node->access('view', $anonymous), 'The default grant exposes the document.');

    $this->container->get('module_handler')->invokeAll('modules_installed', [['nuruiq_core'], FALSE]);
    $access->resetCache();
    $this->assertFalse($node->access('view', $anonymous));
    $this->assertFalse($this->isListed($node, $anonymous));
  }

  /**
   * Authors keep sight of their own work.
   */
  public function testAuthorSeesOwnDocuments(): void {
    $author = $this->accountWithRole('researcher');
    $other = $this->accountWithRole('researcher');
    foreach (['draft', 'published'] as $state) {
      $node = $this->createReport($state, 'restricted', (int) $author->id());
      $this->assertTrue($node->access('view', $author), $state);
      $this->assertTrue($this->isListed($node, $author), $state);
      $this->assertFalse($node->access('view', $other), $state);
      $this->assertFalse($node->access('update', $other), $state);
    }
  }

  /**
   * A document owned by uid 0 does not make every visitor its author.
   */
  public function testAnonymousOwnershipGrantsNothing(): void {
    $node = $this->createReport('published', 'restricted', 0);
    $this->assertFalse($node->access('view', new AnonymousUserSession()));
    $this->assertFalse($this->isListed($node, new AnonymousUserSession()));
  }

  /**
   * Restricting a public document takes effect as soon as it is published.
   */
  public function testRestrictingPublishedDocument(): void {
    $anonymous = new AnonymousUserSession();
    $node = $this->createReport('published');
    $this->assertTrue($this->isListed($node, $anonymous));

    $this->publishChanges($node->set('field_access_level', 'restricted'));
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertFalse($node->access('view', $anonymous));
    $this->assertFalse($this->isListed($node, $anonymous));
  }

  /**
   * The file inherits the visibility of the document that holds it.
   */
  public function testFileFollowsDocument(): void {
    $anonymous = new AnonymousUserSession();
    foreach (['public' => TRUE, 'restricted' => FALSE] as $level => $expected) {
      $file = File::create(['uri' => "private://documents/$level.pdf", 'filename' => "$level.pdf", 'uid' => 1]);
      $file->setPermanent();
      $file->save();
      $this->createReport('published', $level, 1, ['field_document' => $file]);
      $this->assertSame($expected, $file->access('download', $anonymous), $level);
    }
  }

  /**
   * Types without an access level, such as organisations, are public.
   */
  public function testOrganisationIsPublicOncePublished(): void {
    $node = Node::create([
      'type' => 'organisation',
      'title' => 'Org',
      'uid' => 1,
      'moderation_state' => 'published',
    ]);
    $node->save();
    $this->assertTrue($node->access('view', new AnonymousUserSession()));
  }

  /**
   * Tells whether an access-checked entity query returns the node.
   */
  private function isListed(NodeInterface $node, AccountInterface $account): bool {
    $this->container->get('current_user')->setAccount($account);
    return (bool) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('nid', $node->id())
      ->execute();
  }

}
