<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;

/**
 * Makes sure that what gets approved and published is what was reviewed.
 */
final class ReviewHooks {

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
   * Implements hook_form_FORM_ID_alter() for the revision revert form.
   *
   * The form copies the old revision with its state and saves without
   * validation. Reverting to a published revision would put it online at once,
   * with its old access level and without anybody's approval.
   */
  #[Hook('form_node_revision_revert_confirm_alter')]
  public function revertFormAlter(array &$form): void {
    array_unshift($form['#submit'], [self::class, 'revertToDraft']);
    $form['description'] = [
      '#markup' => new TranslatableMarkup('This creates a draft from the old revision. It goes through review like any other change.'),
    ];
  }

  /**
   * Form submission callback: turns the revision to copy into a draft.
   */
  public static function revertToDraft(array &$form, FormStateInterface $form_state): void {
    // The same object that the form copies in its own submit handler.
    $revision = $form_state->getBuildInfo()['args'][0];
    assert($revision instanceof NodeInterface);
    if ($revision->hasField('moderation_state')) {
      $revision->set('moderation_state', 'draft');
    }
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
