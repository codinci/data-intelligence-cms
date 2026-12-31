<?php

declare(strict_types=1);

namespace Drupal\nuruiq_portal;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\nuruiq_core\Access\DocumentGrants;
use Drupal\user\Entity\User;

/**
 * Tells the engine who a reader is and what that person may read.
 *
 * The portal passes it on and cannot change it. The API contract describes it.
 */
final class ReaderPass {

  /**
   * How long it is valid. The portal asks for a new one for each page.
   */
  public const int SECONDS = 120;

  private const string PURPOSE = "nuruiq-reader-1\n";

  public function __construct(private readonly TimeInterface $time) {}

  /**
   * Which restricted documents an account may read: "own" or "all".
   *
   * The same rule as in DocumentGrants: authors always see their own.
   */
  public static function restricted(AccountInterface $account): string {
    return $account->hasPermission(DocumentGrants::VIEW_RESTRICTED) ? 'all' : 'own';
  }

  /**
   * Issues a pass, or nothing for visitors and without a key.
   */
  public function issue(AccountInterface $account): ?string {
    $secret = Settings::get('nuruiq_portal', [])['reader_secret'] ?? '';
    $uuid = $account->isAuthenticated() ? User::load($account->id())?->uuid() : NULL;
    if ($secret === '' || $uuid === NULL) {
      return NULL;
    }
    $content = rtrim(strtr(base64_encode(Json::encode([
      'reader' => $uuid,
      'restricted' => self::restricted($account),
      'expires' => $this->time->getCurrentTime() + self::SECONDS,
    ])), '+/', '-_'), '=');
    return $content . '.' . hash_hmac('sha256', self::PURPOSE . $content, $secret);
  }

}
