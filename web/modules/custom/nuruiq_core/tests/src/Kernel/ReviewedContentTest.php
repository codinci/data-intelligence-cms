<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\content_moderation\Form\EntityModerationForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\Entity\File;
use Drupal\node\Form\NodeRevisionRevertForm;
use Drupal\node\Form\NodeRevisionRevertTranslationForm;
use Drupal\node\NodeInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that only reviewed content can be approved and published.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class ReviewedContentTest extends ExportedConfigTestBase {

  /**
   * Nobody can put an old revision back online without a review.
   *
   * Core has several ways that copy a revision without validating it.
   */
  #[DataProvider('waysToSaveAnOldRevision')]
  public function testOldRevisionBecomesDraft(string $role, string $way): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $account = $this->accountWithRole($role);
    $node = $this->createReport('published', 'public', (int) $account->id());
    $first = $node->getRevisionId();
    $this->publishChanges($node->set('field_access_level', 'restricted'));

    $this->container->get('current_user')->setAccount($account);
    $old = $storage->loadRevision($first);
    if ($way === 'bulk action') {
      $action = $this->container->get('plugin.manager.action')->createInstance('entity:save_action:node');
      $this->assertTrue($action->access($old, $account));
      $action->execute($old);
    }
    else {
      $this->assertTrue($old->access('revert revision', $account));
      [$class, $arguments] = $way === 'translation'
        ? [NodeRevisionRevertTranslationForm::class, [$old, 'en']]
        : [NodeRevisionRevertForm::class, [$old]];
      $form_state = (new FormState())->addBuildInfo('args', $arguments)->setValues(['confirm' => 1, 'op' => 'Revert']);
      $form = $this->container->get('class_resolver')->getInstanceFromDefinition($class);
      $this->container->get('form_builder')->submitForm($form, $form_state);
      $this->assertSame([], $form_state->getErrors());
    }

    $latest = $this->reload($node);
    $this->assertGreaterThan($node->getRevisionId(), $latest->getRevisionId());
    $this->assertSame('draft', $latest->get('moderation_state')->value);
    $this->assertSame('public', $latest->get('field_access_level')->value);
    $current = $storage->loadUnchanged($node->id());
    $this->assertSame('restricted', $current->get('field_access_level')->value);
    $this->assertFalse($current->access('view', new AnonymousUserSession()));
  }

  /**
   * Provides a role and what it can do with an old revision.
   */
  public static function waysToSaveAnOldRevision(): iterable {
    yield 'revert form' => ['editor', 'revert'];
    yield 'revert form for a translation' => ['editor', 'translation'];
    yield 'bulk action by an editor' => ['editor', 'bulk action'];
    yield 'bulk action by the author' => ['researcher', 'bulk action'];
  }

  /**
   * Code that saves without validating cannot publish a change either.
   */
  public function testUnvalidatedChangeBecomesDraft(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    foreach (['approved', 'published'] as $state) {
      $node = $this->createReport($state, 'restricted');
      $this->reload($node)->set('field_access_level', 'public')->set('moderation_state', 'published')->save();
      $this->assertSame('draft', $this->reload($node)->get('moderation_state')->value, $state);
      $this->assertFalse($storage->loadUnchanged($node->id())->access('view', new AnonymousUserSession()), $state);
    }

    // Saving reviewed content as it is changes nothing.
    $node = $this->createReport('published');
    $this->reload($node)->save();
    $this->assertSame('published', $this->reload($node)->get('moderation_state')->value);
  }

  /**
   * Cancelling an account keeps its content, and online what was online.
   *
   * Core saves every revision of the account again, the oldest first.
   */
  public function testCancelledAccount(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $account = $this->accountWithRole('researcher');
    $node = $this->createReport('published', 'public', (int) $account->id());
    $this->publishChanges($node->set('field_access_level', 'restricted'));
    $node->setTitle('Next edition')->set('moderation_state', 'draft')->save();

    $this->container->get('module_handler')->invokeAll('user_cancel', [[], $account, 'user_cancel_reassign']);
    $account->delete();

    $current = $storage->loadUnchanged($node->id());
    $this->assertNotNull($current);
    $this->assertSame(0, (int) $current->getOwnerId());
    $this->assertTrue($current->isPublished());
    $this->assertSame('Test report', $current->label());
    $this->assertSame('restricted', $current->get('field_access_level')->value);
    $this->assertSame('Next edition', $this->reload($node)->label());
    $this->assertSame('draft', $this->reload($node)->get('moderation_state')->value);
    // The old public revision was not online in between either.
    $public = $storage->getQuery()->allRevisions()->accessCheck(FALSE)
      ->condition('nid', $node->id())
      ->condition('uid', 0)
      ->condition('status', 1)
      ->condition('field_access_level', 'public')
      ->execute();
    $this->assertSame([], $public);
  }

  /**
   * An old archived revision cannot take a restored document offline.
   */
  public function testCancelledAccountOfArchivedRevision(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $account = $this->accountWithRole('researcher');
    $node = $this->createReport('published', 'public', (int) $account->id());
    $node->set('moderation_state', 'archived')->save();
    $this->assertFalse($storage->loadUnchanged($node->id())->isPublished());
    $archived = $storage->loadRevision($node->getRevisionId());

    $owner = $this->accountWithRole('researcher');
    $this->publishChanges($node->setOwner($owner)->setTitle('Restored'));
    $archived->save();
    $this->container->get('module_handler')->invokeAll('user_cancel', [[], $account, 'user_cancel_reassign']);
    $account->delete();

    $current = $storage->loadUnchanged($node->id());
    $this->assertTrue($current->isPublished());
    $this->assertSame('Restored', $current->label());
    $this->assertSame($owner->id(), $current->getOwnerId());
  }

  /**
   * What an earlier check remembered does not decide a later save.
   */
  public function testOutdatedCacheIsIgnored(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $this->createReport('published');
    $first = $node->getRevisionId();
    $this->publishChanges($node->set('field_access_level', 'restricted'));
    // As if another process had published after this one looked.
    $this->container->get('entity.memory_cache')->set(
      'latest_revision_id:node:' . $node->id(),
      [LanguageInterface::LANGCODE_DEFAULT => $first],
    );
    $this->assertEquals($first, $storage->getLatestRevisionId($node->id()));
    $storage->loadRevision($first)->save();
    $this->assertFalse($storage->loadUnchanged($node->id())->access('view', new AnonymousUserSession()));
  }

  /**
   * An editor may publish approved content, but not alter it on the way.
   */
  public function testPublishingCannotChangeContent(): void {
    $this->container->get('current_user')->setAccount($this->accountWithRole('editor'));

    $node = $this->reload($this->createReport('approved'));
    $node->set('moderation_state', 'published')->setRevisionLogMessage('Going live');
    $this->assertSame([], $this->violations($node));

    $node->setTitle('Not what was approved');
    $this->assertStringContainsString('Title', implode($this->violations($node)));

    // Widening access is a change like any other.
    $node = $this->reload($this->createReport('approved', 'restricted'));
    $node->set('field_access_level', 'public')->set('moderation_state', 'published');
    $this->assertStringContainsString('Access level', implode($this->violations($node)));
  }

  /**
   * Values that a browser form normalises do not count as changes.
   */
  public function testFormNormalisationIsNoChange(): void {
    $this->container->get('current_user')->setAccount($this->accountWithRole('editor'));
    $file = File::create(['uri' => 'private://a.csv', 'filename' => 'a.csv', 'uid' => 1]);
    $file->save();
    $node = $this->reload($this->createReport('approved', values: [
      'field_document' => $file,
      'field_source_url' => 'https://example.org/',
    ]));
    $node->set('moderation_state', 'published');
    $node->set('field_document', [['target_id' => (string) $file->id(), 'display' => '1', 'description' => '']]);
    $node->set('field_source_url', [['uri' => 'https://example.org/', 'title' => '', 'options' => []]]);
    $node->set('field_summary', '');
    $this->assertSame([], $this->violations($node));

    $node->set('field_source_url', 'https://example.org/other');
    $this->assertStringContainsString('Source URL', implode($this->violations($node)));
  }

  /**
   * The comparison is with the approved revision, not with the live one.
   */
  public function testSecondEdition(): void {
    $this->container->get('current_user')->setAccount($this->accountWithRole('editor'));
    $node = $this->createReport('published');
    $node->setTitle('Second edition')->set('moderation_state', 'draft')->save();
    $node->set('moderation_state', 'approved')->save();

    $edition = $this->reload($node);
    $edition->set('moderation_state', 'published');
    $this->assertSame([], $this->violations($edition));
  }

  /**
   * Content stays editable in steps that do not vouch for it.
   */
  public function testDraftsStayEditable(): void {
    $this->container->get('current_user')->setAccount($this->accountWithRole('editor'));
    foreach (['draft', 'approved'] as $state) {
      $node = $this->reload($this->createReport($state));
      $node->setTitle('Reworked')->set('moderation_state', 'draft');
      $this->assertSame([], $this->violations($node), $state);
    }
  }

  /**
   * A reviewer cannot approve a revision saved after opening the page.
   */
  public function testStaleApprovalIsRefused(): void {
    $this->container->get('current_user')->setAccount($this->accountWithRole('reviewer'));
    $node = $this->createReport('editorial_review');
    $seen = $node->getRevisionId();
    $node->setTitle('Changed while the reviewer was reading')->setNewRevision();
    $node->save();

    $this->assertNotEmpty($this->approve($node, $seen)->getErrors());
    $this->assertSame('editorial_review', $this->reload($node)->get('moderation_state')->value);

    $this->assertSame([], $this->approve($node, $node->getRevisionId())->getErrors());
    $this->assertSame('approved', $this->reload($node)->get('moderation_state')->value);
  }

  /**
   * Submits the moderation form as a page showing a given revision would.
   */
  private function approve(NodeInterface $node, int|string $seen_revision): FormStateInterface {
    $form_state = (new FormState())
      ->setValues(['new_state' => 'approved', 'reviewed_revision' => $seen_revision])
      ->addBuildInfo('args', [$this->reload($node)]);
    $this->container->get('form_builder')->submitForm(EntityModerationForm::class, $form_state);
    return $form_state;
  }

  /**
   * Loads the newest revision, as the edit form does.
   */
  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->loadRevision($storage->getLatestRevisionId($node->id()));
  }

  /**
   * Returns the validation messages of a node.
   */
  private function violations(NodeInterface $node): array {
    return array_map(static fn ($violation) => strip_tags((string) $violation->getMessage()), iterator_to_array($node->validate()));
  }

}
