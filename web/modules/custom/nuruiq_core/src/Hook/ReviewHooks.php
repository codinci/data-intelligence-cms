<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\ReviewedContent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Makes sure that what gets approved and published is what was reviewed.
 */
final class ReviewHooks {

  public function __construct(
    private readonly ReviewedContent $reviewedContent,
    private readonly MessengerInterface $messenger,
    #[Autowire(service: 'logger.channel.default')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for nodes.
   *
   * Core has several ways to save a node without validating it, such as the
   * revert forms and bulk actions. Some copy an old revision with its state,
   * which would put it online at once with its old access level. Whatever did
   * not go through review becomes a draft here, however it is saved.
   *
   * Runs before content_moderation reads the state in hook_entity_presave().
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    // Syncing code, such as a migration, takes responsibility itself.
    if ($node->isSyncing()
      || !$this->reviewedContent->isClaimed($node)
      || $this->reviewedContent->isReviewed($node)) {
      return;
    }
    $node->set('moderation_state', 'draft');
    $this->messenger->addWarning(new TranslatableMarkup('%title was saved as a draft, because this version has not been reviewed.', ['%title' => $node->label()]));
    $this->logger->notice('Saved node @nid as a draft: revision @vid was not the reviewed version.', [
      '@nid' => $node->id(),
      '@vid' => $node->getLoadedRevisionId(),
    ]);
  }

  /**
   * Implements hook_entity_type_alter().
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    $entity_types['node']->addConstraint('NuruiqReviewedContent');
  }

  /**
   * Implements hook_form_FORM_ID_alter() for the moderation form.
   *
   * Core applies the new state to whatever revision is newest when the form is
   * submitted. Without this check a reviewer could approve a revision that the
   * author saved after the reviewer opened the page.
   */
  #[Hook('form_content_moderation_entity_moderation_form_alter')]
  public function moderationFormAlter(array &$form, FormStateInterface $form_state): void {
    if ($entity = $form_state->get('entity')) {
      $form['reviewed_revision'] = [
        '#type' => 'hidden',
        '#default_value' => $entity->getRevisionId(),
      ];
      $form['#validate'][] = [self::class, 'validateReviewedRevision'];
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for both revision revert forms.
   */
  #[Hook('form_node_revision_revert_confirm_alter')]
  #[Hook('form_node_revision_revert_translation_confirm_alter')]
  public function revertFormAlter(array &$form): void {
    $form['description'] = [
      '#markup' => new TranslatableMarkup('This makes a new version from the old revision. It has to be reviewed before it goes online.'),
    ];
  }

  /**
   * Form validation callback: the page must show the newest revision.
   */
  public static function validateReviewedRevision(array &$form, FormStateInterface $form_state): void {
    if ((string) $form_state->getValue('reviewed_revision') !== (string) $form_state->get('entity')->getRevisionId()) {
      $form_state->setErrorByName('new_state', new TranslatableMarkup('This content was changed after you opened the page. Review the new version first.'));
    }
  }

}
