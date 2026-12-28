<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;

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
   * Form validation callback: the page must show the newest revision.
   */
  public static function validateReviewedRevision(array &$form, FormStateInterface $form_state): void {
    if ((string) $form_state->getValue('reviewed_revision') !== (string) $form_state->get('entity')->getRevisionId()) {
      $form_state->setErrorByName('new_state', new TranslatableMarkup('This content was changed after you opened the page. Review the new version first.'));
    }
  }

}
