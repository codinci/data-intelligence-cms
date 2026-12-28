<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Readiness probe: Drupal has bootstrapped and its database answers.
 */
final class HealthController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(private readonly Connection $database) {}

  /**
   * Reports readiness without disclosing any detail to anonymous callers.
   */
  public function __invoke(): JsonResponse {
    try {
      $this->database->query('SELECT 1')->fetchField();
    }
    catch (\Exception) {
      return new JsonResponse(['status' => 'unavailable'], 503);
    }
    return new JsonResponse(['status' => 'ok'], 200, ['Cache-Control' => 'no-store']);
  }

}
