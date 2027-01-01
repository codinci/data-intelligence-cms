<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_ingestion\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Form\FormState;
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
   * How the engine confirms a decision.
   */
  private const array COUNTS = ['accepted' => 0, 'needs_review' => 0, 'confirmed' => 1, 'rejected' => 0];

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
    foreach (['nuruiq_outbox', 'nuruiq_figure', 'nuruiq_figure_decision', 'nuruiq_processing_status'] as $table) {
      $this->container->get('database')->truncate($table)->execute();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function resetEnvironment(): void {
    // Drupal creates it for a form that is sent with a mistake.
    $schema = $this->container->get('database')->schema();
    if ($schema->tableExists('key_value_expire')) {
      $schema->dropTable('key_value_expire');
    }
    parent::resetEnvironment();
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
   * Describes a page of figures as the engine does. All of them are on it.
   */
  private static function listing(NodeInterface $node, array $figures, ?int $next = NULL, array $counts = []): array {
    return [
      'document_uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'counts' => $counts + array_count_values(array_column($figures, 'status')) + array_fill_keys(Figures::STATUSES, 0),
      'items' => $figures,
      'next' => $next,
    ];
  }

  /**
   * Queues what the engine says before it is asked to read a document again.
   */
  private function answerRegistered(NodeInterface $node): void {
    $this->answerDone($node);
  }

  /**
   * Queues the figures of a document, one page for each status.
   */
  private function answerFigures(NodeInterface $node, array $figures): void {
    $counts = array_count_values(array_column($figures, 'status'));
    foreach (Figures::STATUSES as $status) {
      $found = array_filter($figures, static fn (array $figure): bool => $figure['status'] === $status);
      $this->answer(self::listing($node, array_values($found), counts: $counts));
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
   * Sends the form with some figures ticked, as a browser does.
   *
   * @return string
   *   The page, if the form was not accepted.
   */
  private function decide(UserInterface $account, NodeInterface $node, array $ids, string $decision, ?callable $meanwhile = NULL, ?string $token = NULL): string {
    $path = '/node/' . $node->id() . '/figures';
    $this->visit($account, $path);
    $builder = $this->container->get('form_builder');
    $form = $builder->getForm(FiguresForm::class, $node);
    if ($meanwhile) {
      $meanwhile();
    }
    $request = Request::create($path, 'POST', [
      'form_id' => 'nuruiq_ingestion_figures',
      'form_token' => $token ?? $this->container->get('csrf_token')->get($form['#token']),
      'figures' => array_combine($ids, $ids),
      $decision => $decision === 'confirmed' ? 'Confirm' : 'Reject',
    ]);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    $state = new FormState();
    $state->clearErrors();
    $state->addBuildInfo('args', [$node]);
    try {
      $form = $builder->buildForm(FiguresForm::class, $state);
    }
    catch (EnforcedResponseException) {
      return '';
    }
    return implode(' ', $state->getErrors()) . ' ' . $this->container->get('renderer')->renderInIsolation($form);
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
    $counts = ['needs_review' => 2, 'accepted' => 2];
    $this->answer(self::listing($node, [self::figure(3)], 3, $counts));
    $hostile = self::figure(8, more: ['quote' => '<b>8</b>', 'period' => NULL]);
    $this->answer(self::listing($node, [$hostile], counts: $counts));
    $large = self::figure(6, 'accepted', ['value' => '12345678.0125']);
    $this->answer(self::listing($node, [self::figure(5, 'accepted'), $large], counts: $counts));
    $this->answer(self::listing($node, [], counts: $counts));
    $this->answer(self::listing($node, [], counts: $counts));
    $this->dispatch();
    $this->dispatch();

    $this->assertSame([0, 3, 0, 0, 0], array_column($this->bodies('/search'), 'after'));
    $this->assertSame(['accepted' => 2, 'needs_review' => 2], $this->counts($node));
    $html = $this->page('editor', $node);
    $this->assertStringContainsString('1,003 mm', $html);
    $this->assertStringContainsString('&lt;b&gt;8&lt;/b&gt;', $html);
    $this->assertStringContainsString('No period', $html);
    $this->assertStringContainsString('Update 1,003 mm, Annual rainfall, 2020, Kenya', $html);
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

    $this->answer(['counts' => self::COUNTS]);
    $this->answer(['counts' => self::COUNTS]);
    $this->dispatch();
    $this->assertSame([
      ['ids' => [1], 'decision' => 'confirmed', 'reviewer' => $editor->uuid()],
      ['ids' => [2, 3], 'decision' => 'rejected', 'reviewer' => $reviewer->uuid()],
    ], array_map(static fn (array $body): array => array_diff_key($body, ['decision_id' => 0]), $this->bodies('/review')));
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
    $this->answer(['counts' => self::COUNTS]);
    $this->dispatch(3600);
    [$first, $second] = $this->bodies('/review');
    // So that the engine does not store it twice if only its answer got lost.
    $this->assertSame($first, $second);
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
   * An outdated decision does not hold up the others.
   */
  public function testOneOutdatedDecision(): void {
    $node = $this->createWithFigures([self::figure(1), self::figure(2)]);
    $editor = $this->accountWithRole('editor');
    $this->decide($editor, $node, [1], 'confirmed');
    $this->decide($editor, $node, [2], 'rejected');
    $this->answer(['type' => 'urn:nuruiq:problem:observations_changed'], 409);
    $this->answer([], 503);
    $this->dispatch();
    // The first one is not sent again, but not forgotten either.
    $this->answer(['counts' => self::COUNTS]);
    $this->dispatch(3600);
    $this->answerFigures($node, [self::figure(2, 'rejected'), self::figure(3)]);
    $this->dispatch();
    $this->assertSame(['confirmed', 'rejected', 'rejected'], array_column($this->bodies('/review'), 'decision'));
    $this->assertSame(['needs_review' => 1, 'rejected' => 1], $this->counts($node));
    $this->assertSame(['decisions_lost'], $this->warnings($node));
  }

  /**
   * Decisions are passed on before a document is read again.
   */
  public function testDecisionsGoBeforeReadingAgain(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'rejected');
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer(['counts' => self::COUNTS]);
    $this->answerRegistered($node);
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
    $editor = $this->accountWithRole('editor');
    $this->assertSame('', $this->decide($editor, $node, [1], 'confirmed', fn () => $this->container->get(Outbox::class)->retry((int) $node->id())));
    $this->assertSame(['needs_review' => 1], $this->counts($node));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
    $this->assertStringContainsString('The document is being read.', $this->page('editor', $node));
  }

  /**
   * Requests that no page offers change nothing.
   */
  public function testForgedDecisions(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $other = $this->createWithFiguresAfter($node, FALSE);
    $editor = $this->accountWithRole('editor');
    $this->assertStringContainsString('Select at least one figure', $this->decide($editor, $node, [], 'confirmed'));
    $this->assertStringContainsString('outdated', $this->decide($editor, $node, [1], 'confirmed', token: 'wrong'));
    $this->decide($this->accountWithRole('researcher'), $node, [1], 'confirmed');
    // A figure of another document.
    $this->decide($editor, $node, [2, 99], 'confirmed');
    $this->assertSame(['needs_review' => 1], $this->counts($node));
    $this->assertSame(['needs_review' => 1], $this->counts($other));
    // Somebody else was faster, so the list is another one by now. The last
    // decision counts.
    $this->decide($editor, $node, [1], 'rejected', fn () => $this->container->get(Outbox::class)->review((int) $node->id(), (int) $node->getRevisionId(), [1], 'confirmed', 'somebody'));
    $this->assertSame(['rejected' => 1], $this->counts($node));
  }

  /**
   * The engine hears of each decision, in their order.
   */
  public function testEachDecisionIsKept(): void {
    $node = $this->createWithFigures([self::figure(1), self::figure(2)]);
    $this->decide($this->accountWithRole('editor'), $node, [1, 2], 'rejected');
    $this->decide($this->accountWithRole('reviewer'), $node, [1], 'confirmed');
    $this->answer(['counts' => self::COUNTS]);
    $this->answer([], 503);
    $this->dispatch();
    $this->assertSame(['confirmed' => 1, 'rejected' => 1], $this->counts($node));
    $this->assertSame(1, substr_count($this->page('editor', $node, ['show' => 'all']), 'Being saved'));
    $this->answer(['counts' => self::COUNTS]);
    $this->dispatch(3600);
    $this->assertSame(['rejected', 'confirmed', 'confirmed'], array_column($this->bodies('/review'), 'decision'));
    $this->assertSame(['confirmed' => 1, 'rejected' => 1], $this->counts($node));
    $this->assertStringNotContainsString('Being saved', $this->page('editor', $node, ['show' => 'all']));
  }

  /**
   * A document is not read again before the engine has the decisions.
   */
  public function testReadingAgainWaitsForDecisions(): void {
    $node = $this->createWithFigures([self::figure(1)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'rejected');
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $sent = count($this->sent);
    $this->answer([], 503);
    $this->dispatch();
    // Not every success is from the engine.
    $this->answer(['unexpected' => TRUE]);
    $this->dispatch(3600);
    $this->assertCount($sent + 2, $this->sent);
    // It is never given up, however long the engine is away.
    for ($attempt = 0; $attempt < 12; $attempt++) {
      $this->answer([], 503);
      $this->dispatch(3600);
    }
    $this->assertCount(14, $this->bodies('/review'));
    $this->answer(['counts' => self::COUNTS]);
    $this->answerDone($node);
    $this->dispatch(3600);
    $this->assertCount(0, $this->engine);
  }

  /**
   * A refused key does not cost what people decided.
   */
  public function testDecisionsSurviveRefusal(): void {
    $node = $this->createWithFigures([self::figure(1), self::figure(2)]);
    $this->decide($this->accountWithRole('editor'), $node, [1], 'rejected');
    $refusal = ['type' => 'urn:nuruiq:problem:unauthorized'];
    $this->answer($refusal, 401);
    $this->dispatch();
    // The same request would be refused again.
    $this->dispatch(86400);
    $this->assertCount(1, $this->bodies('/review'));
    // Another decision waits behind it.
    $this->decide($this->accountWithRole('editor'), $node, [2], 'confirmed');
    $this->dispatch(86400);
    $this->assertCount(1, $this->bodies('/review'));
    $this->assertSame(['confirmed' => 1, 'rejected' => 1], $this->counts($node));
    $this->assertStringContainsString('The engine refused what people decided', $this->page('editor', $node));
    // Not even then is the document read again before the decision is through.
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer($refusal, 401);
    $this->dispatch();
    $this->assertStringContainsString('Processing the document failed.', $this->page('editor', $node));
    $this->assertSame(['confirmed' => 1, 'rejected' => 1], $this->counts($node));
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answer(['counts' => self::COUNTS]);
    $this->answer(['counts' => self::COUNTS]);
    $this->answerRegistered($node);
    $this->answerDone($node);
    $this->dispatch();
    $this->answerFigures($node, [self::figure(4, 'rejected')]);
    $this->dispatch();
    $this->assertSame(['rejected' => 1], $this->counts($node));
    $this->assertSame([], $this->warnings($node));
  }

  /**
   * Answers that make no sense are not stored, and not asked for forever.
   */
  public function testInvalidAnswers(): void {
    $node = $this->createDocument();
    $right = self::listing($node, [self::figure(3)]);
    foreach ([
      ['document_uuid' => '00000000-0000-4000-8000-000000000000'],
      ['revision_id' => NULL],
      ['revision_id' => 1000],
      ['counts' => NULL],
      ['counts' => ['needs_review' => 2] + $right['counts']],
      ['items' => [['id' => 'x']]],
      ['items' => [self::figure(3, 'accepted')]],
      ['items' => [self::figure(3), self::figure(3)]],
      ['items' => [], 'next' => 0],
      ['next' => 2],
      ['next' => 'x'],
    ] as $wrong) {
      $this->answerDone($node);
      $this->dispatch();
      $this->answer($wrong + $right);
      $this->dispatch();
      $this->assertSame([], $this->counts($node));
      $this->assertSame(['figures_unavailable'], $this->warnings($node));
      $this->dispatch(86400);
      $this->assertCount(0, $this->engine);
      $this->container->get(Outbox::class)->retry((int) $node->id());
      $this->answerRegistered($node);
    }
    // Without "next", nobody knows whether there is more.
    $this->answerDone($node);
    $this->dispatch();
    $this->answer(array_diff_key($right, ['next' => 0]));
    $this->dispatch();
    $this->assertSame(['figures_unavailable'], $this->warnings($node));
    // The pages disagree about how many there are.
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerRegistered($node);
    $this->answerDone($node);
    $this->dispatch();
    $this->answer(self::listing($node, [self::figure(3)], 3, ['needs_review' => 3]));
    $this->answer(self::listing($node, [self::figure(4)], NULL, ['needs_review' => 2]));
    $this->dispatch();
    $this->assertSame(['figures_unavailable'], $this->warnings($node));
    // One figure cannot have two statuses.
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerRegistered($node);
    $this->answerDone($node);
    $this->dispatch();
    $counts = ['needs_review' => 1, 'accepted' => 1];
    $this->answer(self::listing($node, [self::figure(3)], counts: $counts));
    $this->answer(self::listing($node, [self::figure(3, 'accepted')], counts: $counts));
    $this->dispatch();
    $this->assertSame(['figures_unavailable'], $this->warnings($node));
    $this->dispatch(86400);
    $this->assertCount(0, $this->engine);
  }

  /**
   * Another document only shows up for those who may see it.
   */
  public function testConflictsKeepSecrets(): void {
    $open = $this->createWithFigures([self::figure(11), self::figure(12, more: ['value' => '1011'])], 'Open report');
    $secret = $this->createWithFigures([self::figure(21)], 'Secret report', 'restricted');
    $conflict = static fn (string $uuid, int $id): array => [
      'document_uuid' => $uuid,
      'id' => $id,
      'value' => '777',
      'unit' => 'mm',
    ];
    $node = $this->createWithFigures([
      self::figure(1, more: [
        'conflicts' => [
          $conflict($open->uuid(), 11),
          $conflict($open->uuid(), 12),
          $conflict($open->uuid(), 13),
          $conflict($secret->uuid(), 21),
          $conflict('00000000-0000-4000-8000-000000000000', 31),
        ],
      ]),
    ]);
    $html = $this->page('researcher', $node);
    $this->assertSame(1, substr_count($html, '1,011 mm'));
    $this->assertStringContainsString('Open report', $html);
    $this->assertStringNotContainsString('1,021', $html);
    $this->assertStringNotContainsString('Secret report', $html);
    $html = $this->page('reviewer', $node);
    $this->assertStringContainsString('1,021 mm', $html);
    $this->assertStringContainsString('Secret report', $html);
    // Only what the other document says itself is shown.
    $this->assertStringNotContainsString('777', $html);

    // Rejected figures contradict nothing.
    $review = fn (NodeInterface $of, array $ids) => $this->container->get(Outbox::class)->review((int) $of->id(), (int) $of->getRevisionId(), $ids, 'rejected', 'somebody');
    $review($open, [11, 12]);
    $this->assertStringNotContainsString('Open report', $this->page('reviewer', $node));

    // A new edition is for everybody, but what the old one said is not.
    $secret->set('field_access_level', 'public');
    $this->publishChanges($secret);
    $this->assertStringNotContainsString('1,021', $this->page('researcher', $node));
    $this->assertStringNotContainsString('1,021', $this->page('reviewer', $node));
    $review($node, [1]);
    $this->assertStringNotContainsString('says', $this->page('reviewer', $node, ['show' => 'all']));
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
      $html = $this->page($role, $node);
      $this->assertSame($decides, str_contains($html, 'value="Confirm"'));
      // Each column has its header.
      $this->assertSame(substr_count($html, '</th>'), substr_count($html, '</td>'));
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
    $this->decide($this->accountWithRole('editor'), $other, [2], 'confirmed');
    $other->set('moderation_state', 'archived')->save();
    $this->assertSame([], $this->counts($other));
    // The decision goes too, but not in silence.
    $this->assertSame(['decisions_lost'], $this->warnings($other));
    $this->answer([], 503);
    $this->dispatch();
    $this->assertSame(['decisions_lost'], $this->warnings($other));
    $this->assertSame(0, (int) $this->container->get('database')->select('nuruiq_figure')->condition('nid', $other->id())->countQuery()->execute()->fetchField());
  }

  /**
   * Creates another document once the outbox is empty.
   */
  private function createWithFiguresAfter(NodeInterface $node, bool $forget = TRUE): NodeInterface {
    if ($forget) {
      $this->container->get('database')->delete('nuruiq_outbox')->condition('nid', $node->id())->execute();
    }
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
    $this->answerRegistered($node);
    $this->answerDone($node, FALSE, ['domain_unsupported']);
    $this->dispatch();
    $html = $this->page('editor', $node);
    $this->assertStringContainsString('Nobody has defined yet which figures to look for', $html);
    $this->assertStringNotContainsString('No figures were found', $html);
    $this->dispatch(86400);
    $this->assertCount(0, $this->engine);

    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerRegistered($node);
    $this->answerDone($node);
    $this->dispatch();
    $this->answer(['type' => 'urn:nuruiq:problem:unauthorized'], 401);
    $this->dispatch();
    $this->assertSame(['figures_unavailable'], $this->warnings($node));

    // An engine that is older than the figures.
    $this->container->get(Outbox::class)->retry((int) $node->id());
    $this->answerRegistered($node);
    $this->answerDone($node, FALSE);
    $this->dispatch();
    $this->assertStringContainsString('Nobody has looked for figures', $this->page('editor', $node));
  }

  /**
   * A document with very many figures has an end.
   */
  public function testVeryManyFiguresAreCut(): void {
    $node = $this->createDocument();
    $this->answerDone($node);
    for ($start = 1; $start <= Figures::MAX; $start += 100) {
      $this->answer(self::listing($node, array_map(self::figure(...), range($start, $start + 99)), $start + 99));
    }
    $this->dispatch();
    $this->dispatch();
    $this->assertSame(['needs_review' => Figures::MAX], $this->counts($node));
    $this->assertSame(['figures_truncated'], $this->warnings($node));
    $this->assertStringContainsString('page=1', $this->page('editor', $node));
  }

}
