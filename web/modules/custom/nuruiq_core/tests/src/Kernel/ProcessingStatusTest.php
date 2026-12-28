<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\Entity\Node;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that processing status stays separate from editorial status.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class ProcessingStatusTest extends ExportedConfigTestBase {

  /**
   * Recording a status touches neither revisions nor moderation.
   */
  public function testStatusIsIndependentOfRevisions(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $repository = $this->container->get(ProcessingStatusRepository::class);
    $node = $this->createReport('published');
    $nid = (int) $node->id();
    $vid = (int) $node->getRevisionId();
    $this->assertSame('not_submitted', $node->get('processing_status')->value);

    $cache = $this->container->get('cache.default');
    $cache->set('rendered', 'stale', tags: ['node:' . $nid]);
    $repository->set($nid, $vid, ProcessingStatus::Failed);

    $this->assertFalse($cache->get('rendered'));
    $reloaded = $storage->loadUnchanged($nid);
    $this->assertSame('failed', $reloaded->get('processing_status')->value);
    $this->assertSame('published', $reloaded->get('moderation_state')->value);
    $this->assertEquals($vid, $storage->getLatestRevisionId($nid));

    $reloaded->delete();
    $this->assertSame(ProcessingStatus::NotSubmitted, $repository->get($nid));
  }

  /**
   * Staff may read the status, the public may not and nobody may edit it.
   */
  public function testFieldAccess(): void {
    $field = $this->createReport('published')->get('processing_status');
    $this->assertTrue($field->access('view', $this->accountWithRole('researcher')));
    $this->assertFalse($field->access('view', new AnonymousUserSession()));
    $this->assertFalse($field->access('edit', $this->accountWithRole('administrator')));
  }

  /**
   * Types without a file have no processing status.
   */
  public function testOnlyDocumentsHaveStatus(): void {
    $this->assertTrue(Node::create(['type' => 'project'])->get('processing_status')->isEmpty());
  }

}
