<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Forbids changing content in the same step that approves or publishes it.
 */
#[Constraint(
  id: 'NuruiqReviewedContent',
  label: new TranslatableMarkup('Reviewed content', [], ['context' => 'Validation'])
)]
final class ReviewedContentConstraint extends SymfonyConstraint {

  /**
   * The violation message.
   */
  public string $message = 'Approve or publish the content exactly as it was reviewed. To change it (%fields), save it as a draft and submit it for review again.';

}
