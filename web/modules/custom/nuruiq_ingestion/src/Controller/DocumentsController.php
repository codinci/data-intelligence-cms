<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\nuruiq_core\Processing\ProcessingStatus;
use Drupal\nuruiq_ingestion\Explanation;
use Drupal\nuruiq_ingestion\Figures;
use Drupal\nuruiq_ingestion\Outbox;
use Drupal\nuruiq_ingestion\Phase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows editors how far the engine is with their documents.
 */
final class DocumentsController extends ControllerBase {

  private const int PER_PAGE = 50;

  public function __construct(
    private readonly Connection $database,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly Outbox $outbox,
    private readonly Figures $figures,
  ) {}

  /**
   * Builds the page.
   */
  public function __invoke(Request $request): array {
    $status = ProcessingStatus::tryFrom($request->query->getString('status'));
    return [
      'removals' => $this->removals(),
      'filter' => $this->filter($status),
      'documents' => $this->table($status),
      'pager' => ['#type' => 'pager'],
      // Changes without anybody saving a node, and differs by access.
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Tells about deleted documents, which have no row of their own.
   *
   * Only those who can do something. For others, some may have been restricted.
   */
  private function removals(): array {
    if (!$this->currentUser()->hasPermission('process documents again')) {
      return [];
    }
    [$waiting, $stuck] = $this->outbox->deleted();
    if (!$waiting) {
      return [];
    }
    $lines = [$this->formatPlural($waiting, 'One deleted document still has to be removed from the engine.', '@count deleted documents still have to be removed from the engine.')];
    if ($stuck) {
      $lines[] = $this->formatPlural($stuck, 'One of the removals met a problem. It is repeated until it succeeds.', '@count of the removals met a problem. They are repeated until they succeed.');
    }
    return [
      '#theme' => 'status_messages',
      '#message_list' => [$stuck ? 'warning' : 'status' => $lines],
      '#status_headings' => ['warning' => $this->t('Warning message'), 'status' => $this->t('Status message')],
    ];
  }

  /**
   * Builds a link for each status that occurs.
   */
  private function filter(?ProcessingStatus $current): array {
    $query = $this->documents();
    $query->addField('s', 'status');
    $query->addExpression('COUNT(*)', 'number');
    $counts = array_map(intval(...), $query->groupBy('s.status')->execute()->fetchAllKeyed());
    $choices = ['' => [$this->t('All'), array_sum($counts)]];
    foreach (ProcessingStatus::cases() as $status) {
      if (isset($counts[$status->value]) || $status === $current) {
        $choices[$status->value] = [$status->label(), $counts[$status->value] ?? 0];
      }
    }
    $items = [];
    foreach ($choices as $value => [$label, $number]) {
      $text = $this->t('@status (@number)', ['@status' => $label, '@number' => $number]);
      $items[] = $value === ($current->value ?? '')
        ? ['#type' => 'html_tag', '#tag' => 'strong', '#value' => $text, '#attributes' => ['aria-current' => 'true']]
        : Link::createFromRoute($text, 'nuruiq_ingestion.documents', [], ['query' => $value === '' ? [] : ['status' => $value]]);
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => ['inline'], 'aria-label' => $this->t('Filter by status')],
    ];
  }

  /**
   * Builds the table of documents.
   */
  private function table(?ProcessingStatus $status): array {
    $query = $this->documents()
      ->fields('n', ['nid', 'title', 'status'])
      ->fields('o', ['phase', 'error_code', 'error_detail', 'warnings']);
    $query->addField('s', 'status', 'processing_status');
    $query->addField('s', 'changed');
    if ($status) {
      $query->condition('s.status', $status->value);
    }
    $query = $query->orderBy('s.changed', 'DESC')->orderBy('n.nid', 'DESC')->extend(PagerSelectExtender::class);
    assert($query instanceof PagerSelectExtender);
    $rows = [];
    $documents = $query->limit(self::PER_PAGE)->execute()->fetchAll();
    $figures = $this->figures->counts(array_map(static fn (\stdClass $document): int => (int) $document->nid, $documents));
    foreach ($documents as $document) {
      $rows[] = [
        Link::createFromRoute($document->title, 'entity.node.canonical', ['node' => $document->nid]),
        ProcessingStatus::from($document->processing_status)->label(),
        $this->figuresLink((int) $document->nid, $figures[(int) $document->nid] ?? []),
        ['data' => $this->explanation($document)],
        $this->t('@time ago', ['@time' => $this->dateFormatter->formatTimeDiffSince((int) $document->changed, ['granularity' => 1])]),
        ['data' => $this->operations($document)],
      ];
    }
    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Document'),
        $this->t('Status'),
        $this->t('Figures'),
        $this->t('What to know'),
        $this->t('Changed'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $status ? $this->t('No document has this status.') : $this->t('No documents yet. They appear here once they are published with a file.'),
    ];
  }

  /**
   * Leads to the figures of a document, and says how many wait for a person.
   */
  private function figuresLink(int $nid, array $counts): Link|string {
    if (!$counts) {
      return '';
    }
    $text = isset($counts['needs_review'])
      ? $this->t('@count to check', ['@count' => $counts['needs_review']])
      : $this->t('@count checked', ['@count' => array_sum($counts)]);
    return Link::createFromRoute($text, 'nuruiq_ingestion.figures', ['node' => $nid]);
  }

  /**
   * Says what went wrong, or what to look at.
   */
  private function explanation(\stdClass $document): array {
    $lines = [];
    if ($document->error_code) {
      $lines[] = ['div', Explanation::error($document->error_code)];
    }
    if ($document->error_detail) {
      $lines[] = ['small', $document->error_detail];
    }
    foreach (array_filter(explode(',', $document->warnings ?? '')) as $code) {
      $lines[] = ['div', Explanation::warning($code)];
    }
    // Plain text, because the engine may quote the file.
    return array_map(static fn (array $line): array => [
      '#type' => 'html_tag',
      '#tag' => $line[0],
      'text' => ['#plain_text' => $line[1]],
    ], $lines);
  }

  /**
   * Offers to process a document again once there is a result or a problem.
   */
  private function operations(\stdClass $document): array {
    $is_over = in_array($document->phase, [Phase::Done->value, Phase::Failed->value], TRUE);
    if (!$document->status || !($is_over || $document->error_code) || !$this->currentUser()->hasPermission('process documents again')) {
      return [];
    }
    return [
      '#type' => 'operations',
      '#links' => [
        'process' => [
          'title' => $this->t('Process again'),
          'url' => Url::fromRoute('nuruiq_ingestion.process_again', ['node' => $document->nid], ['query' => $this->getDestinationArray()]),
        ],
      ],
    ];
  }

  /**
   * Finds the documents that the user may see.
   */
  private function documents(): SelectInterface {
    $query = $this->database->select('nuruiq_processing_status', 's');
    $query->join('node_field_data', 'n', '[n].[nid] = [s].[nid] AND [n].[default_langcode] = 1');
    $query->leftJoin('nuruiq_outbox', 'o', '[o].[nid] = [s].[nid]');
    // The grants apply here: the numbers say nothing about other documents.
    return $query->addTag('node_access')->addMetaData('base_table', 'node_field_data');
  }

}
