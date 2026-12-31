<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_portal\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\nuruiq_portal\Command\PortalCommand;
use Drupal\nuruiq_portal\Controller\ReaderController;
use Drupal\nuruiq_portal\ReaderPass;
use Drupal\simple_oauth\Authentication\TokenAuthUser;
use Drupal\simple_oauth\Entities\ClientEntity;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\Tests\nuruiq_core\Kernel\ExportedConfigTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests what the portal and the engine learn about people who sign in.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class PortalTest extends ExportedConfigTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->configure();
  }

  /**
   * Sets what comes from the environment.
   */
  private function configure(string $secret = 'portal-secret', string $url = 'https://portal.test/'): void {
    $keys = $this->siteDirectory . '/private/keys';
    is_dir($keys) || mkdir($keys);
    $this->setSetting('nuruiq_portal', [
      'url' => $url,
      'secret' => $secret,
      'reader_secret' => $this->vector()['secret'],
      'keys' => $keys,
    ]);
    $this->container->get('class_resolver')->getInstanceFromDefinition(PortalCommand::class)(new NullOutput());
  }

  /**
   * Returns the example that the engine tests as well.
   */
  private function vector(): array {
    return Json::decode((string) file_get_contents(__DIR__ . '/../../fixtures/reader_vector.json'));
  }

  /**
   * Returns the portal as a client.
   */
  private function client(): ClientEntity {
    $found = $this->container->get('entity_type.manager')->getStorage('consumer')->loadByProperties(['client_id' => 'portal']);
    $this->assertCount(1, $found);
    $client = reset($found);
    $this->assertInstanceOf(Consumer::class, $client);
    return new ClientEntity($client);
  }

  /**
   * Returns an account as it acts through the portal.
   */
  private function throughPortal(UserInterface $account): TokenAuthUser {
    $client = $this->client();
    $token = Oauth2Token::create([
      'bundle' => 'access_token',
      'auth_user_id' => $account->id(),
      'client' => $client->getDrupalEntity(),
      'client_id' => 'portal',
      'scopes' => ['portal'],
      'value' => $this->randomMachineName(40),
      'expire' => time() + 60,
    ]);
    $token->save();
    return new TokenAuthUser(
      $this->container->get('permission_checker'),
      $token,
      $this->container->get('psr7.http_message_factory'),
      $this->container->get('request_stack'),
      $client,
    );
  }

  /**
   * Reads what a pass says.
   */
  private function read(?string $pass): array {
    $this->assertNotNull($pass);
    return Json::decode((string) base64_decode(strtr(explode('.', $pass)[0], '-_', '+/')));
  }

  /**
   * The pass looks as the engine expects it.
   */
  public function testPass(): void {
    $vector = $this->vector();
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($vector['content']['expires'] - ReaderPass::SECONDS);
    $account = $this->accountWithRole('researcher');
    $account->set('uuid', $vector['content']['reader'])->save();
    $this->assertSame($vector['pass'], (new ReaderPass($time))->issue($account));
    $this->assertNull((new ReaderPass($time))->issue(new AnonymousUserSession()));
    $this->setSetting('nuruiq_portal', []);
    $this->assertNull((new ReaderPass($time))->issue($account));
    $account->delete();
  }

  /**
   * The rights in the pass are the same as on the pages of this site.
   */
  #[DataProvider('roles')]
  public function testRights(string $role, string $restricted): void {
    $account = $this->accountWithRole($role);
    $reader = $this->throughPortal($account);
    $pass = $this->container->get(ReaderPass::class)->issue($reader);
    $this->assertSame([$account->uuid(), $restricted], array_slice(array_values($this->read($pass)), 0, 2));

    $own = $this->createReport('published', 'restricted', (int) $account->id());
    $others = $this->createReport('published', 'restricted');
    foreach ([$account, $reader] as $who) {
      $this->assertTrue($own->access('view', $who));
      $this->assertSame($restricted === 'all', $others->access('view', $who));
    }
  }

  /**
   * Provides the roles and which restricted documents they may read.
   */
  public static function roles(): array {
    return [
      ['authenticated', 'own'],
      ['researcher', 'own'],
      ['reviewer', 'all'],
      ['editor', 'all'],
      ['administrator', 'all'],
    ];
  }

  /**
   * Whoever steals a token of the portal can read, and nothing else.
   */
  #[DataProvider('roles')]
  public function testTokenOnlyReads(string $role): void {
    $account = $this->accountWithRole($role);
    $reader = $this->throughPortal($account);
    $names = array_keys($this->container->get('user.permissions')->getPermissions());
    $allowed = array_values(array_filter($names, $reader->hasPermission(...)));
    $this->assertSame([], array_diff($allowed, ['access content', 'view restricted documents']));
    $this->assertContains('access content', $allowed);
    $node = $this->createReport('published', 'public', (int) $account->id());
    $this->assertFalse($node->access('update', $reader));
    $this->assertFalse($node->access('delete', $reader));
  }

  /**
   * A changed role counts for tokens that exist.
   */
  public function testRoleIsTakenAway(): void {
    $account = $this->accountWithRole('reviewer');
    $this->assertSame('all', ReaderPass::restricted($this->throughPortal($account)));
    $account->removeRole('reviewer')->save();
    $this->assertSame('own', ReaderPass::restricted($this->throughPortal($account)));
    // Simple OAuth ends the older tokens then.
    $left = $this->container->get('entity_type.manager')->getStorage('oauth2_token')->loadByProperties(['auth_user_id' => $account->id()]);
    $this->assertCount(1, $left);
  }

  /**
   * The answer is only for people with a token, and signing out ends that.
   */
  public function testReaderAndSignOut(): void {
    $account = $this->accountWithRole('researcher');
    $reader = $this->throughPortal($account);
    $this->container->get('current_user')->setAccount($reader);
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(ReaderController::class);
    $answer = $controller->show();
    $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
    $data = Json::decode((string) $answer->getContent());
    $this->assertSame([$account->getDisplayName(), 'own'], [$data['name'], $data['restricted']]);

    $this->assertSame(204, $controller->signOut()->getStatusCode());
    $this->assertNull(Oauth2Token::load($reader->getToken()->id()));
  }

  /**
   * Visitors get nothing.
   *
   * The smoke test tries it with the cookie of this site.
   */
  #[TestWith(['GET', '/portal/reader'])]
  #[TestWith(['POST', '/portal/sign-out'])]
  public function testReaderNeedsToken(string $method, string $path): void {
    $route = $this->container->get('router.route_provider')->getRoutesByPattern($path)->getIterator()->current();
    $this->assertSame(['oauth2'], $route->getOption('_auth'));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $answer = $this->container->get('http_kernel')->handle(Request::create($path, $method));
    $this->assertContains($answer->getStatusCode(), [401, 403]);
    $this->assertStringNotContainsString('pass', (string) $answer->getContent());
  }

  /**
   * Running the command again changes nothing unless the settings did.
   */
  public function testCommand(): void {
    $keys = $this->siteDirectory . '/private/keys/private.key';
    $key = file_get_contents($keys);
    $this->assertSame('0600', substr(sprintf('%o', fileperms($keys)), -4));
    $client = $this->client();
    $this->assertSame(['https://portal.test/signed-in'], $client->getRedirectUri());
    $this->assertTrue($client->isConfidential());
    $reader = $this->throughPortal($this->accountWithRole('researcher'));
    $this->configure();
    $this->assertNotNull(Oauth2Token::load($reader->getToken()->id()));
    $this->assertSame($key, file_get_contents($keys));

    $this->configure('another-secret', 'https://other.test');
    $this->assertNull(Oauth2Token::load($reader->getToken()->id()));
    $this->assertSame(['https://other.test/signed-in'], $this->client()->getRedirectUri());
    $secret = $this->client()->getDrupalEntity()->get('secret')->value;
    $this->assertTrue($this->container->get('password')->check('another-secret', $secret));
    $this->assertSame($key, file_get_contents($keys));
  }

}
