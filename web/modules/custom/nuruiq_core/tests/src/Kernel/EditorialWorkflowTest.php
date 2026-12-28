<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the exported editorial workflow and who may drive it.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class EditorialWorkflowTest extends ExportedConfigTestBase {

  /**
   * All content types are moderated and start as drafts.
   */
  public function testEveryTypeStartsAsDraft(): void {
    foreach (array_keys(NodeType::loadMultiple()) as $type) {
      $node = Node::create(['type' => $type, 'title' => $type, 'uid' => 1]);
      $node->save();
      $this->assertSame('draft', $node->get('moderation_state')->value, $type);
      $this->assertFalse($node->isPublished(), $type);
    }
  }

  /**
   * The states can only be walked in the intended order.
   */
  public function testTransitionGraph(): void {
    $graph = [];
    foreach (Workflow::load('editorial')->getTypePlugin()->getStates() as $from => $state) {
      $graph[$from] = array_keys($state->getTransitions());
      sort($graph[$from]);
    }
    $this->assertEquals([
      'draft' => ['create_new_draft', 'submit_for_review'],
      'editorial_review' => ['approve', 'request_changes', 'submit_for_review'],
      'approved' => ['create_new_draft', 'publish'],
      'published' => ['archive', 'create_new_draft'],
      'archived' => ['restore'],
    ], $graph);
  }

  /**
   * Each role gets exactly its own transitions, so nobody works alone.
   */
  #[DataProvider('roleTransitions')]
  public function testRoleTransitions(string $role, string $state, array $expected): void {
    $transitions = array_keys($this->container
      ->get('content_moderation.state_transition_validation')
      ->getValidTransitions($this->createReport($state), $this->accountWithRole($role)));
    $this->assertEqualsCanonicalizing($expected, $transitions);
  }

  /**
   * Provides role, state and the permitted transitions.
   */
  public static function roleTransitions(): array {
    return [
      'researcher submits' => ['researcher', 'draft', ['create_new_draft', 'submit_for_review']],
      'researcher cannot approve' => ['researcher', 'editorial_review', ['submit_for_review']],
      'researcher cannot publish' => ['researcher', 'approved', ['create_new_draft']],
      'reviewer decides' => ['reviewer', 'editorial_review', ['approve', 'request_changes']],
      'reviewer cannot publish' => ['reviewer', 'approved', []],
      'editor cannot approve' => ['editor', 'editorial_review', ['submit_for_review']],
      'editor publishes' => ['editor', 'approved', ['create_new_draft', 'publish']],
      'editor archives' => ['editor', 'published', ['archive', 'create_new_draft']],
      'editor restores' => ['editor', 'archived', ['restore']],
      'public does nothing' => ['authenticated', 'draft', []],
    ];
  }

  /**
   * A new draft leaves the published revision online.
   */
  public function testDraftDoesNotReplacePublishedRevision(): void {
    $node = $this->createReport('published');
    $published_vid = $node->getRevisionId();
    $node->setTitle('Second edition')->set('moderation_state', 'draft')->save();

    $live = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertTrue($live->isPublished());
    $this->assertEquals($published_vid, $live->getRevisionId());
    $this->assertSame('Test report', $live->label());
  }

}
