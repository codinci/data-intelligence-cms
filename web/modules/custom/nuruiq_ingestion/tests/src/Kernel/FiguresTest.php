<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_ingestion\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_ingestion\Controller\DocumentsController;
use Drupal\nuruiq_ingestion\Dispatcher;
use Drupal\nuruiq_ingestion\Figures;
use Drupal\nuruiq_ingestion\Form\FiguresForm;
use Drupal\nuruiq_ingestion\Outbox;
use Drupal\Tests\nuruiq_core\Kernel\ExportedConfigTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests how figures reach people, and how decisions reach the engine.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class FiguresTest extends ExportedConfigTestBase {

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
      'secret' => 'test-secret-0123456789abcdef0123',
    ]);
    $this->engine = new MockHandler();
    $stack = HandlerStack::create($this->engine);
    $stack->push(Middleware::history($this->sent));
    $this->container->set('http_client', new Client(['handler' => $stack]));
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $this->container->set('datetime.time', $time);
    foreach (['nuruiq_outbox', 'nuruiq_figure', 'nuruiq_processing_status'] as $table) {
      $this->container->get('database')->truncate($table)->execute();
    }
  }

  /**
   * Creates a document with a file.
   */
  private function createDocument(string $title = 'Report', string $access_level = 'public'): NodeInterface {
    $uri = 'private://' . $this->randomMachineName() . '.csv';
    file_put_contents($uri, "a,b\n");
    $file = File::create(['uri' => $uri]);
    $file->save();
    return $this->createReport('published', $access_level, 1, ['title' => $title, 'field_document' => $file->id()]);
  }

  /**
   * Describes a figure as the engine does.
   */
  private static function figure(int $id, string $status = 'needs_review', array $more = []): array {
    return $more + [
      'id' => $id,
      'indicator_key' => 'rain',
      'measure' => 'Annual rainfall',
      'value' => (string) (1000 + $id),
      'unit' => 'mm',
      'quote' => 'Rainfall was ' . (1000 + $id) . ' mm.',
      'period' => '2020',
      'place' => 'Kenya',
      'place_code' => 'KE',
      'page' => 7,
      'row' => NULL,
      'headings' => ['Climate'],
      'doubts' => $status === 'needs_review' ? ['approximate'] : [],
      'status' => $status,
      'conflicts' => [],
    ];
  }

  /**
   * Queues an answer of the engine.
   */
  private function answer(array $data, int $code = 200): void {
    $this->engine->append(new Response($code, [], Json::encode($data)));
  }

  /**
   * Queues the news that a document is done.
   */
  private function answerDone(NodeInterface $node, bool $searched = TRUE, array $warnings = []): void {
    $this->answer([
      'document_uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'status' => 'completed',
      'warnings' => $warnings,
      'observations' => $searched ? ['needs_review' => 1] : NULL,
    ]);
  }

  /**
   * Queues the figures of a document, one page for each status.
   */
  private function answerFigures(NodeInterface $node, array $figures): void {
    foreach (Figures::STATUSES as $status) {
      $this->answer([
        'document_uuid' => $node->uuid(),
        'revision_id' => (int) $node->getRevisionId(),
        'items' => array_values(array_filter($figures, static fn (array $figure): bool => $figure['status'] === $status)),
        'next' => NULL,
      ]);
    }
  }

  /**
   * Creates a document whose figures were fetched.
   */
  private function createWithFigures(array $figures, string $title = 'Report', string $access_level = 'public'): NodeInterface {
    $node = $this->createDocument($title, $access_level);
    $this->answerDone($node);
    $this->answerFigures($node, $figures);
    $this->dispatch();
    $this->dispatch();
    $this->assertCount(0, $this->engine);
    return $node;
  }

  /**
   * Runs the dispatcher after some time has passed.
   */
  private function dispatch(int $later = 0): void {
    $this->now += $later;
    $this->container->get(Dispatcher::class)->run();
  }

  /**
   * Returns the numbers of figures by status.
   */
  private function counts(NodeInterface $node): array {
    $counts = $this->container->get(Figures::class)->counts([(int) $node->id()])[(int) $node->id()] ?? [];
    ksort($counts);
    return $counts;
  }

  /**
   * Returns the warnings about a document.
   */
  private function warnings(NodeInterface $node): array {
    return $this->container->get(Outbox::class)->warnings((int) $node->id());
  }

  /**
   * Makes somebody look at an address.
   */
  private function visit(UserInterface $account, string $path, array $query = []): Request {
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create($path, 'GET', $query);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    return $request;
  }

  /**
   * Returns the page with the figures as somebody with a role sees it.
   */
  private function page(string $role, NodeInterface $node, array $query = []): string {
    $this->visit($this->accountWithRole($role), '/node/' . $node->id() . '/figures', $query);
    $build = $this->container->get('form_builder')->getForm(FiguresForm::class, $node);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Sends the form with some figures ticked.
   */
  private function decide(UserInterface $account, NodeInterface $node, array $ids, string $decision, ?callable $meanwhile = NULL): FormStateInterface {
    $this->visit($account, '/node/' . $node->id() . '/figures');
    $state = (new FormState())->addBuildInfo('args', [$node]);
    $builder = $this->container->get('form_builder');
    $form = $builder->buildForm(FiguresForm::class, $state);
    $state->setValue('figures', array_combine($ids, $ids));
    $state->setTriggeringElement(['#name' => $decision]);
    if ($meanwhile) {
      $meanwhile();
    }
    $object = $state->getFormObject();
    $object->validateForm($form, $state);
    if (!$state->getErrors()) {
      $object->submitForm($form, $state);
    }
    return $state;
  }

  /**
   * Returns the bodies of requests to an address.
   */
  private function bodies(string $end): array {
    $bodies = [];
    foreach ($this->sent as ['request' => $request]) {
      if (str_ends_with($request->getUri()->getPath(), $end)) {
        $bodies[] = Json::decode((string) $request->getBody());
      }
    }
    return $bodies;
  }

  /**
   * All pages of all statuses are copied, and shown with what to check.
   */
  public function testFiguresAreCopiedAndShown(): void {
    $node = $this->createDocument();
    $this->answerDone($node, warnings: ['figures_incomplete']);
    $page = ['document_uuid' => $node->uuid(), 'revision_id' => (int) $node->getRevisionId()];
    $this->answer($page + ['items' => [self::figure(3)], 'next' => 3]);
    $hostile = self::figure(8, more: ['quote' => '<b>8</b>', 'period' => NULL]);
    $this->answer($page + ['items' => [$hostile], 'next' => NULL]);
    $large = self::figure(6, 'accepted', ['value' => '12345678.0125']);
    $this->answer($page + ['items' => [self::figure(5, 'accepted'), $large], 'next' => NULL]);
    $this->answer($page + ['items' => [], 'next' => NULL]);
    $this->answer($page + ['items' => [], 'next' => NULL]);
    $this->dispatch();
    $this->dispatch();

    $this->assertSame([0, 3, 0, 0, 0], array_column($this->bodies('/search'), 'after'));
    $this->assertSame(['accepted' => 2, 'needs_review' => 2], $this->counts($node));
    $html = $this->page('editor', $node);
    $this->assertStringContainsString('1,003 mm', $html);
    $this->assertStringContainsString('&lt;b&gt;8&lt;/b&gt;', $html);
    $this->assertStringContainsString('No period', $html);
    $this->assertStringContainsString('Update 1,003 mm, 2020', $html);
    $this->assertStringContainsString('The value is approximate.', $html);
    $this->assertStringContainsString('Not the whole text was searched', $html);
    // Those that wait for a person come alone at first.
    $this->assertStringNotContainsString('1,005 mm', $html);
    $this->assertStringContainsString('1,005 mm', $this->page('editor', $node, ['show' => 'all']));
    $html = $this->page('editor', $node, ['show' => 'accepted']);
    $this->assertStringContainsString('1,005 mm', $html);
    $this->assertStringContainsString('12,345,678.0125 mm', $html);

    $request = $this->visit($this->accountWithRole('editor'), '/admin/content/documents');
    $build = $this->container->get('class_resolver')->getInstanceFromDefinition(DocumentsController::class)($request);
    $this->assertStringContainsString('2 to check', (string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * A decision counts at once here, and the engine hears of it later.
   */
  public function testDecisionsReachTheEngine(): void {
    $node = $this->createWithFigures([self::figure(1), self::figure(2), self::figure(3, 'accepted')]);
    $editor = $this->accountWithRole('editor');
    $reviewer = $this->accountWithRole('reviewer');
    $sent = count($this->sent);
    $this->decide($editor, $node, [1], 'confirmed');
    $this->decide($reviewer, $node, [2, 3], 'rejected');
    $this->assertCount($sent, $this->sent);
    $this->assertSame(['confirmed' => 1, 'rejected' => 2], $this->counts($node));
    $this->assertStringContainsString('Being saved', $this->page('editor', $node));

    $this->answer(['counts' => []]);
    $this->answer(['counts' => []]);
    $this->dispatch();
    $this->assertSame([
      ['ids' => [1], 'decision' => 'confirmed', 'reviewer' => $editor->uuid()],
      ['ids' => [2, 3], 'decision' => 'rejected', 'reviewer' => $reviewer->uuid()],
    ], $this->bodies('/review'));
    $this->assertSame(['confirmed' => 1, 'rejected' => 2], $this->counts($node));
    $this->assertStringNotContainsString('Being saved', $this->page('editor', $node));
    $this->dispatch(86400);
    $this->assertCount(0, $this->engine);
  }

  /**
   * A decision waits for an engine that is away.
   */
  public function testDecisionsSurviveAnOutage(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'confirmed');
    $this->answer([], 503);
    $this->dispatch();
    $this->assertSame(['confirmed' => 1], $this->counts($node));
    $this->answer(['counts' => []]);
    $this->dispatch(3600);
    $this->assertCount(2, $this->bodies('/review'));
    $this->assertStringNotContainsString('Being saved', $this->page('editor', $node));
  }

  /**
   * People are told when the engine no longer has what they decided about.
   */
  public function testOutdatedDecisionsAreReported(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'confirmed');
    $this->answer(['type' => 'urn:nuruiq:problem:observations_changed'], 409);
    $this->dispatch();
    $this->answerFigures($node, [self::figure(9)]);
    $this->dispatch();
    $this->assertSame(['needs_review' => 1], $this->counts($node));
    $this->assertStringContainsString('Some decisions about figures were lost', $this->page('editor', $node));
  }

  /**
   * Decisions are passed on before a document is read again.
   */
  public function testDecisionsGoBeforeReadingAgain(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'rejected');
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer(['counts' => []]);
    $this->answerDone($node);
    $this->dispatch();
    $this->answerFigures($node, [self::figure(4, 'rejected')]);
    $this->dispatch();
    $this->assertSame(['rejected' => 1], $this->counts($node));
    $this->assertSame([], $this->warnings($node));
  }

  /**
   * Nobody decides about what they did not see.
   */
  public function testDecisionAboutAnotherReadingIsRefused(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $state = $this->decide($this->accountWithRole('editor'), $node, [1], 'confirmed', fn () => $this->container->get(Outbox::class)->retry((int) $node->id()));
    $this->assertSame([], $state->getErrors());
    $this->assertSame(['needs_review' => 1], $this->counts($node));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
    $this->assertStringContainsString('The document is being read.', $this->page('editor', $node));
    $this->assertNotSame([], $this->decide($this->accountWithRole('editor'), $node, [], 'confirmed')->getErrors());
  }

  /**
   * Another document only shows up for those who may see it.
   */
  public function testConflictsKeepSecrets(): void {
    $open = $this->createDocument('Open report');
    $secret = $this->createDocument('Secret report', 'restricted');
    $this->container->get('database')->truncate('nuruiq_outbox')->execute();
    $node = $this->createWithFigures([
      self::figure(1, more: [
        'conflicts' => [
          ['document_uuid' => $open->uuid(), 'value' => '555', 'unit' => 'mm'],
          ['document_uuid' => $open->uuid(), 'value' => '555', 'unit' => 'mm'],
          ['document_uuid' => $secret->uuid(), 'value' => '777', 'unit' => 'mm'],
          ['document_uuid' => '00000000-0000-4000-8000-000000000000', 'value' => '888', 'unit' => 'mm'],
        ],
      ]),
    ]);
    $html = $this->page('researcher', $node);
    $this->assertSame(1, substr_count($html, '555'));
    $this->assertStringContainsString('Open report', $html);
    foreach (['777', 'Secret report', '888'] as $hidden) {
      $this->assertStringNotContainsString($hidden, $html);
    }
    $html = $this->page('reviewer', $node);
    $this->assertStringContainsString('Secret report', $html);
    $this->assertStringNotContainsString('888', $html);
  }

  /**
   * Only some may look, and fewer may decide.
   */
  public function testPermissions(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $secret = $this->createDocument('Secret', 'restricted');
    $draft = $this->createReport('draft');
    $may = fn (string $role, NodeInterface $node): bool => $this->container->get('access_manager')->checkNamedRoute('nuruiq_ingestion.figures', ['node' => $node->id()], $this->accountWithRole($role));
    foreach (['editor' => TRUE, 'reviewer' => TRUE, 'researcher' => FALSE] as $role => $decides) {
      $this->assertTrue($may($role, $node));
      $this->assertSame($decides, str_contains($this->page($role, $node), 'value="Confirm"'));
    }
    $this->assertFalse($may('authenticated', $node));
    $this->assertFalse($may('researcher', $secret));
    $this->assertFalse($may('editor', $draft));
  }

  /**
   * Figures of a withdrawn or replaced publication disappear at once.
   */
  public function testFiguresGoWithTheDocument(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->publishChanges($node);
    $this->assertSame([], $this->counts($node));

    $other = $this->createWithFiguresAfter($node);
    $other->set('moderation_state', 'archived')->save();
    $this->assertSame([], $this->counts($other));
    $this->assertSame(0, (int) $this->container->get('database')->select('nuruiq_figure')->condition('nid', $other->id())->countQuery()->execute()->fetchField());
  }

  /**
   * Creates another document once the outbox is empty.
   */
  private function createWithFiguresAfter(NodeInterface $node): NodeInterface {
    $this->container->get('database')->delete('nuruiq_outbox')->condition('nid', $node->id())->execute();
    return $this->createWithFigures([self::figure(2)]);
  }

  /**
   * What cannot be shown is said, and the document stays done.
   */
  public function testMissingFiguresAreExplained(): void {
    $node = $this->createDocument();
    $this->answerDone($node);
    $this->dispatch();
    $this->answer(['type' => 'urn:nuruiq:problem:invalid_request'], 422);
    $this->dispatch();
    $this->assertStringContainsString('The figures could not be loaded.', $this->page('editor', $node));

    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerDone($node, FALSE, ['domain_unsupported']);
    $this->dispatch();
    $html = $this->page('editor', $node);
    $this->assertStringContainsString('Nobody has defined yet which figures to look for', $html);
    $this->assertStringNotContainsString('No figures were found', $html);
    $this->dispatch(86400);
    $this->assertCount(0, $this->engine);

    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerDone($node);
    $this->dispatch();
    $this->answer(['revision_id' => (int) $node->getRevisionId(), 'items' => [['id' => 'x']], 'next' => NULL]);
    $this->dispatch();
    $this->assertSame(['figures_unavailable'], $this->warnings($node));
  }

  /**
   * A document with very many figures has an end.
   */
  public function testVeryManyFiguresAreCut(): void {
    $node = $this->createDocument();
    $this->answerDone($node);
    for ($start = 1; $start <= Figures::MAX; $start += 100) {
      $this->answer([
        'revision_id' => (int) $node->getRevisionId(),
        'items' => array_map(self::figure(...), range($start, $start + 99)),
        'next' => $start + 99,
      ]);
    }
    $this->dispatch();
    $this->dispatch();
    $this->assertSame(['needs_review' => Figures::MAX], $this->counts($node));
    $this->assertSame(['figures_truncated'], $this->warnings($node));
    $this->assertStringContainsString('page=1', $this->page('editor', $node));
  }

}
