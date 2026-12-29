<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_ingestion\DocumentPayload;
use Drupal\nuruiq_ingestion\Outbox;

/**
 * Asks before a document is processed again.
 */
final class ProcessAgainForm extends ConfirmFormBase {

  /**
   * The document.
   */
  protected NodeInterface $node;

  public function __construct(
    protected readonly Outbox $outbox,
  ) {}

  /**
   * Only what is published belongs in the engine.
   */
  public static function access(NodeInterface $node): AccessResultInterface {
    return AccessResult::allowedIf(DocumentPayload::isSendable($node))->addCacheableDependency($node);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'nuruiq_ingestion_process_again';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Process %title again?', ['%title' => $this->node->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('The published file is read once more. What was found before is replaced.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Process again');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('nuruiq_ingestion.documents');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $this->node = $node ?? throw new \LogicException('The route has a node.');
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $nid = (int) $this->node->id();
    if (!$this->outbox->retry($nid)) {
      // Published before this module was installed.
      $this->outbox->add($nid, (string) $this->node->uuid(), (int) $this->node->getRevisionId(), bin2hex(random_bytes(16)));
    }
    $this->logger('nuruiq_ingestion')->notice('%title is processed again.', [
      '%title' => $this->node->label(),
      'link' => $this->node->toLink($this->t('View'))->toString(),
    ]);
    $this->messenger()->addStatus($this->t('%title waits to be processed again.', ['%title' => $this->node->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
