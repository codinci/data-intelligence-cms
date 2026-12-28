<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Plugin\Validation\Constraint;

use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\node\NodeInterface;
use Drupal\nuruiq_core\ReviewedContent;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Explains in forms and APIs what ReviewHooks::nodePresave() would not accept.
 */
final class ReviewedContentConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly ModerationInformationInterface $moderationInformation,
    private readonly ReviewedContent $reviewedContent,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($value instanceof NodeInterface && $constraint instanceof ReviewedContentConstraint);
    // Without a change of state, core has the better message.
    if (!$this->reviewedContent->isClaimed($value)
      || $this->moderationInformation->getOriginalState($value)->id() === $value->get('moderation_state')->value) {
      return;
    }
    if ($changed = $this->reviewedContent->changedFields($value)) {
      $this->context->addViolation($constraint->message, ['%fields' => implode(', ', $changed)]);
    }
  }

}
