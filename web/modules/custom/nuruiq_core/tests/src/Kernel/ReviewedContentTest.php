<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\content_moderation\Form\EntityModerationForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\Entity\File;
use Drupal\node\Form\NodeRevisionRevertForm;
use Drupal\node\NodeInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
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
   * An editor cannot put an old revision back online without a review.
   */
  public function testRevertingCreatesDraft(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $this->createReport('published', 'public');
    $first = $node->getRevisionId();
    $node->set('field_access_level', 'restricted')->set('moderation_state', 'published')->setNewRevision();
    $node->save();

    $editor = $this->accountWithRole('editor');
    $this->container->get('current_user')->setAccount($editor);
    $old = $storage->loadRevision($first);
    $this->assertTrue($old->access('revert revision', $editor));
    $form_state = (new FormState())->addBuildInfo('args', [$old])->setValues(['confirm' => 1, 'op' => 'Revert']);
    $form = $this->container->get('class_resolver')->getInstanceFromDefinition(NodeRevisionRevertForm::class);
    $this->container->get('form_builder')->submitForm($form, $form_state);

    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertSame('draft', $latest->get('moderation_state')->value);
    $this->assertSame('public', $latest->get('field_access_level')->value);
    $current = $storage->loadUnchanged($node->id());
    $this->assertSame('restricted', $current->get('field_access_level')->value);
    $this->assertFalse($current->access('view', new AnonymousUserSession()));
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
    $node->setTitle('Second edition')->set('moderation_state', 'approved')->save();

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
