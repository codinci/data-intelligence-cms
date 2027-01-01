<?php

declare(strict_types=1);

namespace Drupal\nuruiq_portal\Controller;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\nuruiq_portal\ReaderPass;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * What the server of the portal asks about somebody who signed in there.
 */
final class ReaderController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly AccountProxyInterface $currentUser,
    private readonly ReaderPass $pass,
  ) {}

  /**
   * Says who the token belongs to and what that person may read now.
   */
  public function show(): JsonResponse {
    return new JsonResponse([
      'name' => $this->currentUser->getDisplayName(),
      'restricted' => ReaderPass::restricted($this->currentUser),
      'pass' => $this->pass->issue($this->currentUser),
    ], 200, ['Cache-Control' => 'no-store']);
  }

  /**
   * Ends the token.
   */
  public function signOut(): Response {
    $account = $this->currentUser->getAccount();
    if (!$account instanceof TokenAuthUserInterface) {
      throw new AccessDeniedHttpException();
    }
    $account->getToken()->delete();
    return new Response('', 204);
  }

}
