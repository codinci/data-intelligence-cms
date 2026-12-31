<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_ingestion\DocumentPayload;
use Drupal\nuruiq_ingestion\Explanation;
use Drupal\nuruiq_ingestion\Figures;
use Drupal\nuruiq_ingestion\Outbox;

/**
 * Shows the figures of a document, and lets a person decide about them.
 */
final class FiguresForm extends FormBase {

  private const int PER_PAGE = 50;

  public function __construct(
    protected readonly Figures $figures,
    protected readonly Outbox $outbox,
    protected readonly EntityRepositoryInterface $entityRepository,
  ) {}

  /**
   * Only published documents have figures.
   */
  public static function access(NodeInterface $node): AccessResultInterface {
    return AccessResult::allowedIf(DocumentPayload::isSendable($node))->addCacheableDependency($node);
  }

  /**
   * The title of the page.
   */
  public static function title(NodeInterface $node): TranslatableMarkup {
    return new TranslatableMarkup('Figures in %title', ['%title' => $node->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'nuruiq_ingestion_figures';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $node ?? throw new \LogicException('The route has a node.');
    $nid = (int) $node->id();
    $form_state->set('nid', $nid)->set('vid', (int) $node->getRevisionId());
    $counts = $this->figures->counts([$nid])[$nid] ?? [];
    $asked = $this->getRequest()->query->getString('show');
    $show = $asked === 'all' || in_array($asked, Figures::STATUSES, TRUE) ? $asked : NULL;
    // First what needs a person.
    $show ??= isset($counts['needs_review']) ? 'needs_review' : 'all';
    // Once it is sent, the buttons have to be there, or nobody would tell that
    // the figures changed in the meantime.
    $is_sent = $this->getRequest()->isMethod('POST');
    $may_decide = $this->currentUser()->hasPermission('review figures') && ($is_sent || $this->outbox->mayReview($nid));

    $form['#cache'] = ['max-age' => 0];
    $form['notes'] = $this->notes($nid, $counts);
    if (!$counts) {
      return $form;
    }
    $form['filter'] = $this->filter($node, $counts, $show);
    $rows = [];
    foreach ($this->figures->page($nid, $show === 'all' ? NULL : $show, self::PER_PAGE) as $id => $figure) {
      $rows[$id] = $this->row($node, $figure);
      if ($may_decide) {
        // Names the checkbox for screen readers.
        $name = [self::amount($figure), $figure['measure'], ...$this->about($figure)];
        $rows[$id]['title'] = ['data' => ['#title' => implode(', ', $name)]];
      }
    }
    $form['figures'] = [
      '#type' => $may_decide ? 'tableselect' : 'table',
      '#header' => [
        'figure' => $this->t('Figure'),
        'about' => $this->t('Period and place'),
        'source' => $this->t('In the document'),
        'check' => $this->t('What to check'),
        'status' => $this->t('Status'),
      ],
      ($may_decide ? '#options' : '#rows') => $rows,
      '#empty' => $this->t('No figure has this status.'),
      // The list can be another one by the time it is sent. Figures::decide()
      // only takes what belongs to this document.
      '#validated' => TRUE,
    ];
    $form['pager'] = ['#type' => 'pager'];
    if ($may_decide && ($rows || $is_sent)) {
      $form['actions'] = [
        '#type' => 'actions',
        '#attributes' => ['class' => ['nuruiq-figures-actions']],
        '#attached' => ['library' => ['nuruiq_ingestion/figures']],
      ];
      foreach (['confirmed' => $this->t('Confirm'), 'rejected' => $this->t('Reject')] as $decision => $label) {
        $form['actions'][$decision] = [
          '#type' => 'submit',
          '#value' => $label,
          '#name' => $decision,
          '#button_type' => $decision === 'confirmed' ? 'primary' : NULL,
        ];
      }
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->selected($form_state)) {
      $form_state->setErrorByName('figures', $this->t('Select at least one figure.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $decision = $form_state->getTriggeringElement()['#name'] ?? '';
    if (!in_array($decision, ['confirmed', 'rejected'], TRUE)) {
      return;
    }
    $ids = $this->selected($form_state);
    $reviewer = $this->entityRepository->getActive('user', $this->currentUser()->id())?->uuid();
    $done = $this->outbox->review((int) $form_state->get('nid'), (int) $form_state->get('vid'), $ids, $decision, (string) $reviewer);
    if ($done) {
      $this->messenger()->addStatus($decision === 'confirmed'
        ? $this->formatPlural($done, 'One figure is confirmed.', '@count figures are confirmed.')
        : $this->formatPlural($done, 'One figure is rejected.', '@count figures are rejected.'));
    }
    if ($done < count($ids)) {
      $this->messenger()->addWarning($this->t('The document was read again in the meantime, so some figures are no longer the same. Please look again.'));
    }
  }

  /**
   * Returns the IDs that the user ticked.
   *
   * @return int[]
   *   The IDs.
   */
  private function selected(FormStateInterface $form_state): array {
    $ticked = array_filter((array) $form_state->getValue('figures', []));
    return array_values(array_filter(array_map(intval(...), $ticked), static fn (int $id): bool => $id > 0));
  }

  /**
   * Says what the numbers below do not show.
   */
  private function notes(int $nid, array $counts): array {
    $lines = [];
    foreach ($this->outbox->warnings($nid) as $code) {
      if (Explanation::isAboutFigures($code)) {
        $lines[] = Explanation::warning($code);
      }
    }
    if (!$this->outbox->mayReview($nid)) {
      $lines[] = in_array($nid, $this->outbox->failed(), TRUE)
        ? $this->t('Processing the document failed. Its figures can be checked once that works.')
        : $this->t('The document is being read. Its figures can be checked after that.');
    }
    elseif (!$counts && !$lines) {
      $lines[] = $this->t('No figures were found in this document.');
    }
    return $lines ? [
      '#theme' => 'status_messages',
      '#message_list' => ['warning' => $lines],
      '#status_headings' => ['warning' => $this->t('Warning message')],
    ] : [];
  }

  /**
   * Builds a link for each status that occurs.
   */
  private function filter(NodeInterface $node, array $counts, string $current): array {
    $items = [];
    foreach ([...Figures::STATUSES, 'all'] as $status) {
      $number = $status === 'all' ? array_sum($counts) : $counts[$status] ?? 0;
      if (!$number && $status !== $current) {
        continue;
      }
      $text = $this->t('@status (@number)', [
        '@status' => $status === 'all' ? $this->t('All') : $this->status($status),
        '@number' => $number,
      ]);
      $items[] = $status === $current
        ? ['#type' => 'html_tag', '#tag' => 'strong', '#value' => $text, '#attributes' => ['aria-current' => 'true']]
        : Link::createFromRoute($text, 'nuruiq_ingestion.figures', ['node' => $node->id()], ['query' => ['show' => $status]]);
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => ['inline'], 'aria-label' => $this->t('Filter by status')],
    ];
  }

  /**
   * Describes a figure. All of it is plain text, because it is from a file.
   */
  private function row(NodeInterface $node, array $figure): array {
    $where = [];
    if ($figure['headings']) {
      $where[] = implode(' › ', $figure['headings']);
    }
    if ($figure['page']) {
      $where[] = $this->t('Page @number', ['@number' => $figure['page']]);
    }
    if ($figure['row']) {
      $where[] = $this->t('Row @number', ['@number' => $figure['row']]);
    }
    $check = array_map(Explanation::doubt(...), $figure['doubts']);
    return [
      'figure' => ['data' => self::lines([
        ['strong', self::amount($figure)],
        ['div', $figure['measure']],
      ])],
      'about' => ['data' => self::lines(array_map(static fn ($text): array => ['div', $text], $this->about($figure)))],
      'source' => ['data' => self::lines([
        ['q', $figure['quote']],
        ['div', implode(', ', $where)],
      ])],
      'check' => ['data' => [
        self::lines(array_map(static fn ($text): array => ['div', $text], $check)),
        $figure['status'] === 'rejected' ? [] : $this->conflicts($node, $figure['conflicts']),
      ]],
      'status' => ['data' => self::lines([
        ['div', $this->status($figure['status'])],
        ['small', $figure['is_pending'] ? $this->t('Being saved') : ''],
      ])],
    ];
  }

  /**
   * Says when and where.
   */
  private function about(array $figure): array {
    return [
      $figure['period'] ?? $this->t('No period'),
      $figure['place'] ?? $figure['place_code'] ?? $this->t('No place'),
    ];
  }

  /**
   * Writes "54990000" as "54,990,000", and never rounds.
   */
  private static function amount(array $figure): string {
    [$whole, $rest] = explode('.', $figure['value'], 2) + [1 => NULL];
    $grouped = preg_replace('/\B(?=(\d{3})+$)/', ',', $whole);
    return $grouped . ($rest === NULL ? '' : ".$rest") . ' ' . $figure['unit'];
  }

  /**
   * Lists other figures that say something else.
   *
   * They can be in documents that this user may not see. Then nothing tells
   * that they exist.
   */
  private function conflicts(NodeInterface $node, array $conflicts): array {
    $lines = [];
    foreach ($conflicts as $uuid => $ids) {
      $other = $this->entityRepository->loadEntityByUuid('node', (string) $uuid);
      if (!$other instanceof NodeInterface || !$other->access('view')) {
        continue;
      }
      $is_same = $other->id() === $node->id();
      // What this revision says now, because only that was checked.
      foreach ($this->figures->current((int) $other->id(), (int) $other->getRevisionId(), $ids) as $figure) {
        $value = self::amount($figure);
        $text = $is_same
          ? $this->t('This document also says @value.', ['@value' => $value])
          : $this->t('Another document says @value:', ['@value' => $value]) . ' ';
        // Several rows can say the same.
        $lines[$other->id() . ' ' . $value] = [
          '#type' => 'html_tag',
          '#tag' => 'div',
          'text' => ['#plain_text' => $text],
          'link' => $is_same ? [] : $other->toLink()->toRenderable(),
        ];
      }
    }
    return array_values($lines);
  }

  /**
   * Builds elements with plain text, without those that are empty.
   */
  private static function lines(array $lines): array {
    return array_map(static fn (array $line): array => [
      '#type' => 'html_tag',
      '#tag' => $line[0],
      'text' => ['#plain_text' => (string) $line[1]],
    ], array_values(array_filter($lines, static fn (array $line): bool => (string) $line[1] !== '')));
  }

  /**
   * Says a status in words.
   */
  private function status(string $status): TranslatableMarkup {
    return match ($status) {
      'needs_review' => $this->t('To check'),
      'accepted' => $this->t('Accepted automatically'),
      'confirmed' => $this->t('Confirmed'),
      default => $this->t('Rejected'),
    };
  }

}
