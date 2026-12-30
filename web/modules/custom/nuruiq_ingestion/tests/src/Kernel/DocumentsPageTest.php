<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_ingestion\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;
use Drupal\nuruiq_ingestion\Controller\DocumentsController;
use Drupal\nuruiq_ingestion\Form\ProcessAgainForm;
use Drupal\nuruiq_ingestion\Outbox;
use Drupal\nuruiq_ingestion\Phase;
use Drupal\Tests\nuruiq_core\Kernel\ExportedConfigTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests what editors see of the processing, and what they can do about it.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class DocumentsPageTest extends ExportedConfigTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('database')->truncate('nuruiq_outbox')->execute();
    $this->container->get('database')->truncate('nuruiq_processing_status')->execute();
  }

  /**
   * Creates a published document whose processing ended.
   */
  private function createDocument(string $title, ProcessingStatus $status, string $access_level = 'public', ?string $error_code = NULL, ?string $error_detail = NULL, array $warnings = []): NodeInterface {
    $uri = 'private://' . $this->randomMachineName() . '.csv';
    file_put_contents($uri, "a,b\n");
    $file = File::create(['uri' => $uri]);
    $file->save();
    $node = $this->createReport('published', $access_level, 1, ['title' => $title, 'field_document' => $file->id()]);
    $outbox = $this->container->get(Outbox::class);
    foreach ($outbox->due(50) as $item) {
      if ($item->nid === (int) $node->id()) {
        $outbox->advance($item, $error_code ? Phase::Failed : Phase::Done, status: $status, error_code: $error_code, error_detail: $error_detail, warnings: $warnings);
      }
    }
    return $node;
  }

  /**
   * Returns the page as somebody with a role sees it.
   */
  private function page(string $role, array $query = []): string {
    $this->container->get('current_user')->setAccount($this->accountWithRole($role));
    $request = Request::create('/admin/content/documents', 'GET', $query);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(DocumentsController::class);
    $build = $controller($request);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Whether somebody with a role can open a route.
   */
  private function mayOpen(string $role, string $route, array $parameters = []): bool {
    return $this->container->get('access_manager')->checkNamedRoute($route, $parameters, $this->accountWithRole($role));
  }

  /**
   * The page explains problems in words and never as markup.
   */
  public function testShowsStatusAndReasons(): void {
    $this->createDocument('Water <i>use</i>', ProcessingStatus::Completed);
    $this->createDocument('Broken report', ProcessingStatus::Failed, error_code: 'malformed_file', error_detail: 'Record 7: <b>too long</b>.');
    $this->createDocument('Doubtful report', ProcessingStatus::NeedsReview, warnings: ['shifted_text', 'from_later']);

    $page = $this->page('editor');
    $this->assertStringContainsString('Water &lt;i&gt;use&lt;/i&gt;', $page);
    $this->assertStringContainsString('The file is damaged.', $page);
    $this->assertStringContainsString('Record 7: &lt;b&gt;too long&lt;/b&gt;.', $page);
    $this->assertStringContainsString('Raised or lowered digits', $page);
    $this->assertStringContainsString('from_later', $page);
    foreach (['All (3)', 'Completed (1)', 'Failed (1)', 'Needs review (1)'] as $choice) {
      $this->assertStringContainsString($choice, $page);
    }

    $page = $this->page('editor', ['status' => 'failed']);
    $this->assertStringContainsString('Broken report', $page);
    $this->assertStringNotContainsString('Doubtful report', $page);
    // Nonsense is no filter.
    $this->assertStringContainsString('Doubtful report', $this->page('editor', ['status' => 'splendid']));
  }

  /**
   * Neither titles nor numbers tell about documents that are not for the user.
   */
  public function testRestrictedDocumentsStayHidden(): void {
    $this->createDocument('Open report', ProcessingStatus::Failed, error_code: 'no_text');
    $this->createDocument('Secret report', ProcessingStatus::Failed, 'restricted', 'no_text');

    $page = $this->page('researcher');
    $this->assertStringContainsString('Open report', $page);
    $this->assertStringContainsString('Failed (1)', $page);
    $this->assertStringNotContainsString('Secret report', $page);
    $this->assertStringContainsString('Failed (2)', $this->page('reviewer'));
  }

  /**
   * Who may only look cannot start anything.
   */
  public function testPermissions(): void {
    $node = $this->createDocument('Report', ProcessingStatus::Completed);
    $draft = $this->createReport('draft');
    foreach (['editor' => TRUE, 'reviewer' => FALSE, 'researcher' => FALSE] as $role => $may) {
      $this->assertTrue($this->mayOpen($role, 'nuruiq_ingestion.documents'));
      $this->assertSame($may, $this->mayOpen($role, 'nuruiq_ingestion.process_again', ['node' => $node->id()]));
      $this->assertSame($may, str_contains($this->page($role), 'Process again'));
    }
    $this->assertFalse($this->mayOpen('authenticated', 'nuruiq_ingestion.documents'));
    $this->assertFalse($this->mayOpen('authenticated', 'nuruiq_ingestion.process_again', ['node' => $node->id()]));
    $this->assertFalse($this->mayOpen('editor', 'nuruiq_ingestion.process_again', ['node' => $draft->id()]));
  }

  /**
   * Confirming schedules the document, and then there is nothing to offer.
   */
  public function testProcessAgain(): void {
    $node = $this->createDocument('Report', ProcessingStatus::Failed, error_code: 'timeout');
    $this->container->get('current_user')->setAccount($this->accountWithRole('editor'));
    $state = (new FormState())->addBuildInfo('args', [$node]);
    $this->container->get('form_builder')->submitForm(ProcessAgainForm::class, $state);
    $this->assertSame([], $state->getErrors());

    $due = $this->container->get(Outbox::class)->due(9);
    $this->assertSame([(int) $node->id(), Phase::Reprocess], [$due[0]->nid, $due[0]->phase]);
    $this->assertSame(ProcessingStatus::Queued, $this->container->get(ProcessingStatusRepository::class)->get((int) $node->id()));
    $page = $this->page('editor');
    $this->assertStringContainsString('Waiting (1)', $page);
    $this->assertStringNotContainsString('Process again', $page);
    $this->assertStringNotContainsString('took too long', $page);
  }

  /**
   * A removal that is not confirmed stays visible, although the node is gone.
   */
  public function testTellsAboutRemovals(): void {
    $node = $this->createDocument('Old report', ProcessingStatus::Completed);
    $this->assertStringNotContainsString('removed from the engine', $this->page('editor'));
    $node->delete();
    $page = $this->page('editor');
    $this->assertStringContainsString('One deleted document still has to be removed', $page);
    $this->assertStringNotContainsString('met a problem', $page);
    $this->assertStringNotContainsString('removed from the engine', $this->page('researcher'));
    $outbox = $this->container->get(Outbox::class);
    $outbox->advance($outbox->due(1)[0], Phase::Remove, error_code: 'unreachable');
    $page = $this->page('editor');
    $this->assertStringContainsString('met a problem', $page);
    $this->assertStringNotContainsString('Old report', $page);
  }

}
