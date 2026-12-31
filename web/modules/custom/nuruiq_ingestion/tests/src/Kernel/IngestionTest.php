<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_ingestion\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Site\Settings;
use Drupal\file\Entity\File;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_core\Processing\ProcessingStatusRepository;
use Drupal\nuruiq_ingestion\DocumentPayload;
use Drupal\nuruiq_ingestion\Command\RetryCommand;
use Drupal\nuruiq_ingestion\Dispatcher;
use Drupal\nuruiq_ingestion\Outbox;
use Drupal\nuruiq_ingestion\Phase;
use Drupal\nuruiq_ingestion\RequestSigner;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\nuruiq_core\Kernel\ExportedConfigTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Tests what the engine is told about documents, and when.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class IngestionTest extends ExportedConfigTestBase {

  private const string SECRET = 'test-secret-0123456789abcdef0123';
  private const string CSV = "name,value\nA,1\n";

  /**
   * Prepared answers of the engine.
   */
  private MockHandler $engine;

  /**
   * Requests that were sent.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: mixed, options: array<mixed>}>
   */
  private array $sent = [];

  /**
   * The time, which only changes when a test says so.
   */
  private int $now = 1767225600;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('nuruiq_engine', [
      'url' => 'http://engine.test:8000/',
      'key_id' => 'k1',
      'secret' => self::SECRET,
    ]);
    $this->engine = new MockHandler();
    $stack = HandlerStack::create($this->engine);
    $stack->push(Middleware::history($this->sent));
    $this->container->set('http_client', new Client(['handler' => $stack]));

    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $this->container->set('datetime.time', $time);
    // The environment is shared, so rows of other tests may still be there.
    $this->container->get('database')->truncate('nuruiq_outbox')->execute();
  }

  /**
   * Creates a document with a CSV file.
   */
  private function createDocument(string $state = 'published', ?string $access_level = 'public', array $values = []): NodeInterface {
    $uri = 'private://' . $this->randomMachineName() . '.csv';
    file_put_contents($uri, self::CSV);
    $file = File::create(['uri' => $uri, 'filename' => 'Übersicht "1".csv']);
    $file->save();
    return $this->createReport($state, $access_level, 1, $values + ['field_document' => $file->id()]);
  }

  /**
   * Returns a request that was sent.
   */
  private function request(int $index): RequestInterface {
    return $this->sent[$index]['request'];
  }

  /**
   * Returns the methods of all requests that were sent.
   */
  private function sentMethods(): array {
    return array_map(static fn (array $sent): string => $sent['request']->getMethod(), $this->sent);
  }

  /**
   * Runs the dispatcher after some time has passed.
   */
  private function dispatch(int $later = 0): int {
    $this->now += $later;
    return $this->container->get(Dispatcher::class)->run();
  }

  /**
   * Prepares an answer about a document.
   */
  private function answer(NodeInterface $node, string $status, int $code = 200, array $more = []): void {
    $this->engine->append(new Response($code, [], Json::encode($more + [
      'document_uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'status' => $status,
    ])));
  }

  /**
   * Queues the answer of an engine that lacks a document or its file.
   */
  private function answerUnknown(): void {
    $this->engine->append(new Response(404, [], Json::encode(['type' => 'urn:nuruiq:problem:unknown_document'])));
  }

  /**
   * Asserts the recorded status of a document.
   */
  private function assertStatus(string $expected, NodeInterface $node): void {
    $this->assertSame($expected, $this->container->get(ProcessingStatusRepository::class)->get((int) $node->id())->value);
  }

  /**
   * Both services compute the same signature for the same request.
   */
  public function testSignatureMatchesTheSharedVector(): void {
    $vector = Json::decode((string) file_get_contents(__DIR__ . '/../../fixtures/signature_vector.json'));
    $expected = $vector['signature'];
    unset($vector['signature']);
    $this->assertSame($expected, RequestSigner::signature(...$vector));
  }

  /**
   * A published document is sent, followed and completed.
   */
  public function testPublishedDocumentIsProcessed(): void {
    $domain = Term::create(['vid' => 'domain', 'name' => 'Energy', 'field_key' => 'energy']);
    $domain->save();
    $country = Term::create(['vid' => 'country', 'name' => 'Kenya', 'field_key' => 'KE']);
    $country->save();
    $node = $this->createDocument(values: [
      'field_domain' => $domain->id(),
      'field_countries' => [$country->id()],
      'field_publication_date' => '2025-06-01',
    ]);
    $this->assertStatus('queued', $node);

    $this->answer($node, 'queued', 202);
    $this->assertSame(1, $this->dispatch());
    $request = $this->request(0);
    $this->assertSame('POST http://engine.test:8000/v1/documents', $request->getMethod() . ' ' . $request->getUri());

    $body = (string) $request->getBody();
    $this->assertSame(hash('sha256', $body), $request->getHeaderLine('X-Nuruiq-Content-SHA256'));
    $this->assertSame(RequestSigner::signature(
      self::SECRET, 'POST', '/v1/documents', 'k1',
      $request->getHeaderLine('X-Nuruiq-Timestamp'),
      $request->getHeaderLine('X-Nuruiq-Nonce'),
      hash('sha256', $body),
    ), $request->getHeaderLine('X-Nuruiq-Signature'));

    $this->assertStringContainsString("\r\n\r\n" . self::CSV . "\r\n", $body);
    $this->assertSame(1, preg_match('/^\{.*\}\r$/m', $body, $match));
    $this->assertSame([
      'schema_version' => 1,
      'document_uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'bundle' => 'research_report',
      'title' => 'Test report',
      'access_level' => 'public',
      'owner' => User::load(1)?->uuid(),
      'language' => $node->get('field_document_language')->value,
      'licence' => 'unknown',
      'publication_date' => '2025-06-01',
      'domain' => 'energy',
      'countries' => ['KE'],
      'source_url' => NULL,
      'file' => [
        'name' => 'Übersicht "1".csv',
        'sha256' => hash('sha256', self::CSV),
        'bytes' => strlen(self::CSV),
      ],
    ], Json::decode($match[0]));

    // Not asked again until some time has passed.
    $this->assertSame(0, $this->dispatch());
    $this->answer($node, 'processing');
    $this->dispatch(10);
    $this->assertStatus('processing', $node);
    $this->answer($node, 'completed');
    $this->dispatch(60);
    $this->assertStatus('completed', $node);
    $this->assertStringEndsWith('/v1/documents/' . $node->uuid() . '/status', (string) $this->request(2)->getUri());
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * The engine learns whose a document is, also when only that changes.
   */
  public function testOwner(): void {
    $author = $this->accountWithRole('researcher');
    $node = $this->createDocument('published', 'restricted', ['uid' => $author->id()]);
    $this->sendAndFinish($node);
    $this->assertSame([$author->uuid()], $this->owners());

    // After an update of the site, for documents from before.
    require_once $this->root . '/modules/custom/nuruiq_ingestion/nuruiq_ingestion.install';
    nuruiq_ingestion_update_11004();
    $this->sendAndFinish($node);

    // One that waits to be read again, as after a longer jump, still is.
    $this->container->get(Outbox::class)->retry((int) $node->id());
    nuruiq_ingestion_update_11004();
    $this->answer($node, 'completed');
    $this->sendAndFinish($node);
    $this->assertStringEndsWith('/reprocess', (string) $this->request(3)->getUri());

    // No new revision, as when an account is cancelled and its content kept.
    $node->setNewRevision(FALSE);
    $node->setOwnerId(0)->save();
    $this->sendAndFinish($node);
    $this->assertSame([$author->uuid(), $author->uuid(), $author->uuid(), NULL], $this->owners());
  }

  /**
   * Sends a document that the engine has read already or reads at once.
   */
  private function sendAndFinish(NodeInterface $node): void {
    $this->answer($node, 'completed');
    $this->assertSame(1, $this->dispatch());
  }

  /**
   * Returns the owner in each registration that was sent.
   */
  private function owners(): array {
    $owners = [];
    foreach ($this->sent as $sent) {
      if (preg_match('/^\{.*\}\r$/m', (string) $sent['request']->getBody(), $match)) {
        $owners[] = Json::decode($match[0])['owner'];
      }
    }
    return $owners;
  }

  /**
   * Nothing leaves the CMS before publication.
   */
  public function testUnpublishedContentIsNotSent(): void {
    foreach (['draft', 'editorial_review', 'approved'] as $state) {
      $this->createDocument($state);
    }
    $this->createReport('published');
    $this->assertSame(0, $this->dispatch());

    $this->assertSame([], $this->sent);
  }

  /**
   * The engine is told when a document is archived, and only then forgotten.
   */
  public function testArchivedDocumentIsRemoved(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->set('moderation_state', 'archived')->save();
    $this->assertStatus('removing', $node);

    $this->engine->append(new Response(204));
    $this->assertSame(1, $this->dispatch());
    $request = $this->request(1);
    $path = '/v1/documents/' . $node->uuid() . '/revisions/' . $node->getRevisionId();
    $this->assertSame("DELETE http://engine.test:8000$path", $request->getMethod() . ' ' . $request->getUri());
    $this->assertSame(RequestSigner::signature(
      self::SECRET, 'DELETE', $path, 'k1',
      $request->getHeaderLine('X-Nuruiq-Timestamp'),
      $request->getHeaderLine('X-Nuruiq-Nonce'),
      hash('sha256', ''),
    ), $request->getHeaderLine('X-Nuruiq-Signature'));
    $this->assertStatus('not_submitted', $node);

    // Later edits of a hidden document are of no interest.
    $node->set('moderation_state', 'draft')->save();
    $this->assertSame(0, $this->dispatch(86400));
    $this->assertStatus('not_submitted', $node);
  }

  /**
   * A deleted document is removed too, although the node is gone.
   */
  public function testDeletedDocumentIsRemoved(): void {
    $node = $this->createDocument();
    $this->answer($node, 'processing', 202);
    $this->dispatch();
    $node->delete();
    $this->assertStatus('not_submitted', $node);
    $this->engine->append(new Response(204));
    $this->assertSame(1, $this->dispatch());
    $this->assertStringEndsWith('/v1/documents/' . $node->uuid() . '/revisions/' . $node->getRevisionId(), (string) $this->request(1)->getUri());
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * Taking the file away withdraws it as well.
   */
  public function testDocumentWithoutFileIsRemoved(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $this->publishChanges($node->set('field_document', NULL));
    $this->engine->append(new Response(204));
    $this->dispatch();
    $this->assertSame(['POST', 'DELETE'], $this->sentMethods());
  }

  /**
   * A removal is tried for as long as it takes, whatever the answer is.
   */
  public function testRemovalIsNeverGivenUp(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->set('moderation_state', 'archived')->save();
    foreach ([0, 500, 401, 404, 405, 200, 503, 0, 500, 500, 401, 500] as $code) {
      $this->engine->append($code ? new Response($code) : new ConnectException('no route', new Request('DELETE', '/')));
      $this->assertSame(1, $this->dispatch(3600));
      $this->assertStatus('removing', $node);
    }
    $this->assertSame(0, $this->dispatch());

    // A person can ask for the next attempt at once.
    $this->container->get('class_resolver')->getInstanceFromDefinition(RetryCommand::class)(new NullOutput());
    $this->assertStatus('removing', $node);
    $this->engine->append(new Response(204));
    $this->assertSame(1, $this->dispatch());
    $this->assertStatus('not_submitted', $node);
  }

  /**
   * Publishing again replaces a removal, even one that is under way.
   */
  public function testPublicationDuringRemoval(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->set('moderation_state', 'archived')->save();
    $this->engine->append(function () use ($node): Response {
      $this->publishChanges($node);
      return new Response(204);
    });
    $this->dispatch();
    $this->assertStatus('queued', $node);
    // The answer was about the past, so the removal is repeated first.
    $this->engine->append(new Response(204));
    $this->dispatch();
    $this->answer($node, 'completed');
    $this->dispatch();
    $this->assertSame(['POST', 'DELETE', 'DELETE', 'POST'], $this->sentMethods());
    $this->assertStatus('completed', $node);
  }

  /**
   * Publishing again does not cancel a removal that is still due.
   */
  public function testRemovalSurvivesNewPublication(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->set('moderation_state', 'archived')->save();
    $this->engine->append(new Response(503));
    $this->dispatch();
    $this->publishChanges($node->set('field_access_level', 'restricted'));
    $this->assertStatus('queued', $node);

    // Not even an engine that stays away for long ends it.
    for ($i = 0; $i < 12; $i++) {
      $this->engine->append(new Response(500));
      $this->assertSame(1, $this->dispatch(3600));
    }
    $this->engine->append(new Response(204));
    $this->dispatch(3600);
    $this->assertSame('DELETE', $this->request(14)->getMethod());
    // Everything before the new edition, which includes its drafts.
    $before = (int) $node->getRevisionId() - 1;
    $this->assertStringEndsWith("/revisions/$before", (string) $this->request(14)->getUri());

    // Then the new edition follows, with all its attempts, and may fail.
    $this->engine->append(new Response(422, [], Json::encode(['type' => 'urn:nuruiq:problem:invalid_metadata'])));
    $this->dispatch();
    $this->assertSame('POST', $this->request(15)->getMethod());
    $this->assertStatus('failed', $node);
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * A worker that was stuck does not weaken a withdrawal it has not seen.
   */
  public function testLateRepairDoesNotWeakenWithdrawal(): void {
    $node = $this->createDocument();
    $nid = (int) $node->id();
    $vid = (int) $node->getRevisionId();
    $outbox = $this->container->get(Outbox::class);
    $seen = $outbox->due(1)[0]->token;
    File::load($node->get('field_document')->target_id)?->delete();

    $outbox->add($nid, (string) $node->uuid(), $vid, 'late-worker', $seen);
    $item = $outbox->due(1)[0];
    $this->assertSame([Phase::Remove, $vid], [$item->phase, $item->withdrawnVid]);
    // Nor does it bring back a row that is no longer needed.
    $outbox->forget($item);
    $outbox->add($nid, (string) $node->uuid(), $vid, 'late-worker', $seen);
    $this->assertSame([], $outbox->due(1));
  }

  /**
   * Deleting the file withdraws the documents that show it.
   */
  public function testDeletedFileIsRemoved(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->get('field_document')->entity->delete();
    $this->assertStatus('removing', $node);
    $this->engine->append(new Response(204));
    $this->assertSame(1, $this->dispatch());
    $this->assertSame(['POST', 'DELETE'], $this->sentMethods());
    $this->assertStatus('not_submitted', $node);
  }

  /**
   * A file that cannot be read is a failure and not a withdrawal.
   */
  public function testUnreadableFileIsNotRemoved(): void {
    $node = $this->createDocument();
    unlink((string) File::load($node->get('field_document')->target_id)?->getFileUri());
    $this->dispatch();
    $this->assertSame([], $this->sent);
    $this->assertStatus('queued', $node);
  }

  /**
   * Removals do not wait behind other documents.
   */
  public function testRemovalsComeFirst(): void {
    $removed = $this->createDocument();
    $this->answer($removed, 'completed');
    $this->dispatch();
    $waiting = $this->createDocument();
    $this->now += 60;
    $removed->set('moderation_state', 'archived')->save();
    $due = $this->container->get(Outbox::class)->due(9);
    $this->assertSame([(int) $removed->id(), (int) $waiting->id()], array_column($due, 'nid'));
  }

  /**
   * Somebody who holds an old copy still removes everything that was sent.
   */
  public function testRemovalCoversTheNewestRevision(): void {
    $node = $this->createDocument();
    $outbox = $this->container->get(Outbox::class);
    $outbox->withdraw((int) $node->id(), 1, 'late-request', deleted: TRUE);
    $this->assertSame((int) $node->getRevisionId(), $outbox->due(1)[0]->vid);
    // The document is online, so the worker repairs this. It withdraws only
    // what came before.
    $this->dispatch();
    $this->assertSame([], $this->sent);
    $this->assertStatus('queued', $node);
    $this->assertSame((int) $node->getRevisionId() - 1, $outbox->due(1)[0]->withdrawnVid);
  }

  /**
   * The update adds the UUID of every document and sends it again.
   *
   * @param bool $interrupted
   *   Whether an earlier run stopped right after it had added the column.
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testUpdateFromFirstVersion(bool $interrupted): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $database = $this->container->get('database');
    $database->schema()->dropField('nuruiq_outbox', 'uuid');
    $database->schema()->dropField('nuruiq_outbox', 'withdrawn_vid');
    $database->schema()->dropField('nuruiq_outbox', 'error_detail');
    $database->schema()->dropField('nuruiq_outbox', 'warnings');
    if ($interrupted) {
      $database->schema()->addField('nuruiq_outbox', 'uuid', ['type' => 'varchar_ascii', 'length' => 128]);
    }
    $this->container->get('module_handler')->loadInclude('nuruiq_ingestion', 'install');
    nuruiq_ingestion_update_11001();
    // Drupal repeats an update that was interrupted.
    nuruiq_ingestion_update_11001();
    nuruiq_ingestion_update_11002();
    $due = $this->container->get(Outbox::class)->due(1);
    // The engine has nothing left, so it will ask for the file.
    $this->assertSame([$node->uuid(), Phase::Reprocess], [$due[0]->uuid, $due[0]->phase]);
    $this->assertStatus('queued', $node);
    $this->expectException(IntegrityConstraintViolationException::class);
    $database->update('nuruiq_outbox')->fields(['uuid' => NULL])->execute();
  }

  /**
   * A draft of a published document does not cause another round.
   */
  public function testNewDraftIsNotSent(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $node->set('title', 'Secret plans')->set('moderation_state', 'draft')->save();
    $this->assertSame(0, $this->dispatch(86400));
    $this->assertStatus('completed', $node);
  }

  /**
   * Anything but an explicit "public" is announced as restricted.
   */
  public function testAccessLevelFailsClosed(): void {
    foreach (['restricted', NULL] as $level) {
      $this->answer($this->createDocument(access_level: $level), 'queued', 202);
      $this->dispatch();
      $body = (string) end($this->sent)['request']->getBody();
      $this->assertStringContainsString('"access_level":"restricted"', $body);
    }
  }

  /**
   * Problems that may pass are retried, with a fresh signature each time.
   */
  public function testRetriesWithGrowingDelay(): void {
    $node = $this->createDocument();
    $this->engine->append(
      new ConnectException('no route', new Request('POST', '/')),
      new Response(503),
    );
    $this->dispatch();
    $this->assertStatus('queued', $node);
    $this->assertSame(0, $this->dispatch(14));
    $this->assertSame(1, $this->dispatch(16));
    $this->assertSame(0, $this->dispatch(29));
    $this->answer($node, 'queued', 202);
    $this->assertSame(1, $this->dispatch(31));

    $nonces = array_map(static fn (array $sent): string => $sent['request']->getHeaderLine('X-Nuruiq-Nonce'), $this->sent);
    $this->assertCount(3, array_unique($nonces));
  }

  /**
   * An engine that stays away ends in a visible failure and a manual retry.
   */
  public function testGivesUpAndCanBeRetried(): void {
    $node = $this->createDocument();
    for ($i = 0; $i < 10; $i++) {
      $this->engine->append(new Response(500));
      $this->assertSame(1, $this->dispatch(3600));
    }
    $this->assertStatus('failed', $node);
    $this->assertSame(0, $this->dispatch(86400));

    $this->container->get('class_resolver')->getInstanceFromDefinition(RetryCommand::class)(new NullOutput());
    $this->assertStatus('queued', $node);
    // The engine never got it.
    $this->answer($node, 'queued', 202);
    $this->dispatch();
    $this->assertStatus('queued', $node);
    $this->answer($node, 'completed');
    $this->dispatch(10);
    $this->assertStatus('completed', $node);
    $this->assertStringEndsWith('/v1/documents', (string) $this->request(10)->getUri());
  }

  /**
   * A document that the engine has is announced and then read again.
   */
  public function testProcessesAgain(): void {
    $node = $this->createDocument();
    $this->answer($node, 'failed', 200, [
      'error_code' => 'malformed_file',
      'error_detail' => 'Record 7: too long.',
      'warnings' => [],
    ]);
    $this->dispatch();
    $outcome = fn (): array => array_values((array) $this->container->get('database')
      ->query('SELECT phase, error_code, error_detail, warnings FROM {nuruiq_outbox}')->fetchAssoc());
    $this->assertSame(['failed', 'malformed_file', 'Record 7: too long.', ''], $outcome());

    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->assertSame(['reprocess', NULL, NULL, ''], $outcome());
    $this->answer($node, 'failed');
    $this->answer($node, 'queued', 202);
    $this->dispatch();
    $request = $this->request(2);
    $path = '/v1/documents/' . $node->uuid() . '/revisions/' . $node->getRevisionId() . '/reprocess';
    $this->assertSame("POST http://engine.test:8000$path", $request->getMethod() . ' ' . $request->getUri());
    $this->assertSame('', (string) $request->getBody());
    // Only codes are stored, and each one once.
    $warnings = ['shifted_text', 'x,<b>', 7, 'shifted_text', 'hidden_text'];
    $this->answer($node, 'needs_review', 200, ['warnings' => $warnings]);
    $this->dispatch(10);
    $this->assertStatus('needs_review', $node);
    $this->assertSame(['done', NULL, NULL, 'shifted_text,hidden_text,figures_not_searched'], $outcome());
  }

  /**
   * The engine reads its own copy if the file is gone here.
   */
  public function testProcessesAgainWithoutFile(): void {
    $node = $this->createDocument();
    $this->sendAndFinish($node);
    unlink(DocumentPayload::file($node)->getFileUri());
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer($node, 'queued', 202);
    $this->assertSame(1, $this->dispatch());
    $this->assertStringEndsWith('/reprocess', (string) $this->request(1)->getUri());
    $this->assertStatus('queued', $node);
  }

  /**
   * If the engine still misses something, it is asked again, but not for ever.
   */
  public function testLostFile(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $this->container->get(Outbox::class)->retry((int) $node->id());
    // The old result is no answer.
    $this->answer($node, 'completed');
    $this->answerUnknown();
    $this->dispatch();
    $this->assertStatus('queued', $node);
    $this->answer($node, 'completed');
    $this->answer($node, 'queued', 202);
    $this->dispatch();
    $this->answer($node, 'needs_review');
    $this->dispatch(10);
    $this->assertStatus('needs_review', $node);
    $paths = array_map(static fn (array $sent): string => basename($sent['request']->getUri()->getPath()), $this->sent);
    $this->assertSame(['documents', 'documents', 'reprocess', 'documents', 'reprocess', 'status'], $paths);

    $this->container->get(Outbox::class)->retry((int) $node->id());
    for ($i = 0; $i < 10; $i++) {
      $this->answer($node, 'completed');
      $this->answerUnknown();
      $this->assertSame(1, $this->dispatch());
    }
    $this->assertStatus('failed', $node);
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * An engine without that function does not count as one without the document.
   */
  public function testOutdatedEngine(): void {
    $node = $this->createDocument();
    $this->answer($node, 'completed');
    $this->dispatch();
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer($node, 'completed');
    $this->engine->append(new Response(404, [], '{"detail":"Not Found"}'));
    $this->dispatch();
    $this->assertStatus('failed', $node);
    $this->assertSame('engine_outdated', $this->container->get('database')->query('SELECT error_code FROM {nuruiq_outbox}')->fetchField());
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * Refusals and failed jobs are final.
   */
  #[DataProvider('finalAnswers')]
  public function testFinalFailures(int $code, array $body, string $expected): void {
    $node = $this->createDocument();
    $this->answer($node, 'failed', $code, $body);
    $this->dispatch();
    $this->assertStatus('failed', $node);
    $this->assertSame($expected, $this->container->get('database')->query('SELECT error_code FROM {nuruiq_outbox}')->fetchField());
    $this->assertSame(0, $this->dispatch(86400));
  }

  /**
   * Provides answers that a retry cannot change.
   */
  public static function finalAnswers(): iterable {
    yield 'job failed' => [200, ['error_code' => 'malformed_file'], 'malformed_file'];
    yield 'refused' => [422, ['type' => 'urn:nuruiq:problem:invalid_metadata'], 'invalid_metadata'];
    yield 'unknown refusal' => [418, [], 'http_418'];
    yield 'not what was agreed' => [200, ['status' => 'splendid'], 'invalid_response'];
    yield 'not a state of the engine' => [200, ['status' => 'not_submitted'], 'invalid_response'];
    yield 'another state of the CMS' => [200, ['status' => 'removing'], 'invalid_response'];
    yield 'about another document' => [200, ['document_uuid' => 'other'], 'invalid_response'];
    yield 'newer known' => [200, ['revision_id' => 99999], 'revision_outdated'];
  }

  /**
   * An engine that forgot a document gets it again.
   */
  public function testSendsAgainWhenTheEngineForgot(): void {
    $node = $this->createDocument();
    $this->answer($node, 'queued', 202);
    $this->dispatch();
    $this->engine->append(new Response(404));
    $this->dispatch(10);
    $this->assertStatus('queued', $node);
    $this->answer($node, 'queued', 202);
    $this->dispatch();
    $this->assertSame('POST', $this->request(2)->getMethod());
  }

  /**
   * Losing contact while waiting is not a failure of the document.
   */
  public function testPollingOutlivesAnOutage(): void {
    $node = $this->createDocument();
    $this->answer($node, 'processing', 202);
    $this->dispatch();
    for ($i = 0; $i < 20; $i++) {
      $this->engine->append(new Response(503));
      $this->dispatch(300);
    }
    $this->assertStatus('processing', $node);
    $this->answer($node, 'completed');
    $this->dispatch(300);
    $this->assertStatus('completed', $node);
  }

  /**
   * An answer about an old revision does not hide that a new one is waiting.
   */
  public function testPublicationDuringRequest(): void {
    $node = $this->createDocument();
    $old = (int) $node->getRevisionId();
    $this->engine->append(function () use ($node, $old): Response {
      $node->set('moderation_state', 'published')->setNewRevision();
      $node->save();
      return new Response(200, [], Json::encode([
        'document_uuid' => $node->uuid(),
        'revision_id' => $old,
        'status' => 'completed',
      ]));
    });
    $this->dispatch();
    $this->assertGreaterThan($old, (int) $node->getRevisionId());
    $this->assertStatus('queued', $node);
    $this->answer($node, 'completed');
    $this->assertSame(1, $this->dispatch());
    $this->assertStatus('completed', $node);
  }

  /**
   * An answer to an earlier question does not undo a manual retry.
   */
  public function testRetryDuringRequest(): void {
    $node = $this->createDocument();
    $this->answer($node, 'processing', 202);
    $this->dispatch();
    $this->engine->append(function () use ($node): Response {
      $this->container->get(Outbox::class)->retry((int) $node->id());
      return new Response(200, [], Json::encode([
        'document_uuid' => $node->uuid(),
        'revision_id' => (int) $node->getRevisionId(),
        'status' => 'failed',
      ]));
    });
    $this->dispatch(10);
    $this->assertStatus('queued', $node);
    $this->answer($node, 'queued', 202);
    $this->assertSame(1, $this->dispatch());
    $this->assertSame(['POST', 'GET', 'POST'], $this->sentMethods());
  }

  /**
   * Being refused while waiting is visible, unlike an outage.
   */
  public function testRefusalWhilePollingIsVisible(): void {
    $node = $this->createDocument();
    $this->answer($node, 'processing', 202);
    $this->dispatch();
    $this->engine->append(new Response(401, [], Json::encode(['type' => 'urn:nuruiq:problem:invalid_signature'])));
    $this->dispatch(10);
    $this->assertStatus('failed', $node);
  }

  /**
   * Somebody who loaded an old revision cannot replace a newer one.
   */
  public function testOldRevisionCannotReplaceNewer(): void {
    $node = $this->createDocument();
    $nid = (int) $node->id();
    $old = (int) $node->getRevisionId();
    $token = $this->container->get(Outbox::class)->due(1)[0]->token;
    $this->publishChanges($node->set('field_access_level', 'restricted'));
    $outbox = $this->container->get(Outbox::class);

    $outbox->add($nid, (string) $node->uuid(), $old, 'late-request');
    $this->assertSame((int) $node->getRevisionId(), $outbox->due(1)[0]->vid);
    // A retry repeats what is in the outbox, whatever that is by now.
    $this->assertTrue($outbox->retry($nid));
    $this->assertSame((int) $node->getRevisionId(), $outbox->due(1)[0]->vid);
    // An outdated removal does not remove it either.
    $outbox->withdraw($nid, $old, 'late-request', token: $token);
    $this->assertSame(Phase::Reprocess, $outbox->due(1)[0]->phase);
  }

  /**
   * The worker repairs a row that names an old revision or a hidden document.
   */
  public function testWorkerRepairsOutdatedRows(): void {
    $database = $this->container->get('database');
    $node = $this->createDocument();
    $database->update('nuruiq_outbox')->fields(['vid' => 0])->execute();
    $this->dispatch();
    $this->assertSame([], $this->sentMethods());
    $this->assertStatus('queued', $node);
    $this->answer($node, 'completed');
    $this->dispatch();
    $this->assertStatus('completed', $node);

    $row = $database->query('SELECT * FROM {nuruiq_outbox}')->fetchAssoc();
    $node->set('moderation_state', 'archived')->save();
    $database->update('nuruiq_outbox')->fields(['phase' => 'send'] + $row)->execute();
    $this->dispatch();
    $this->assertSame(['POST'], $this->sentMethods());
    $this->engine->append(new Response(204));
    $this->dispatch();
    $this->assertSame(['POST', 'DELETE'], $this->sentMethods());
    $this->assertStatus('not_submitted', $node);
  }

  /**
   * Documents published before the module existed can be sent by hand.
   */
  public function testRetryFindsForgottenDocuments(): void {
    $published = $this->createDocument();
    $draft = $this->createDocument('draft');
    $this->container->get('database')->truncate('nuruiq_outbox')->execute();
    $command = $this->container->get('class_resolver')->getInstanceFromDefinition(RetryCommand::class);
    $command(new NullOutput(), [(string) $published->id(), (string) $draft->id(), '99999']);
    $due = $this->container->get(Outbox::class)->due(9);
    $this->assertSame([(int) $published->id()], array_column($due, 'nid'));
  }

  /**
   * A publication that is rolled back is never announced.
   */
  public function testRollbackLeavesNothingBehind(): void {
    $transaction = $this->container->get('database')->startTransaction();
    $this->createDocument();
    $transaction->rollBack();
    $this->assertSame(0, $this->dispatch());
  }

  /**
   * A site without an engine keeps documents waiting.
   */
  public function testWithoutEngineDocumentsWait(): void {
    $node = $this->createDocument();
    $this->setSetting('nuruiq_engine', []);
    $this->assertSame([], Settings::get('nuruiq_engine'));
    $this->assertSame(0, $this->dispatch());
    $this->assertStatus(ProcessingStatus::Queued->value, $node);
  }

}
