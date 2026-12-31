<?php

declare(strict_types=1);

namespace Drupal\nuruiq_portal\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordInterface;
use Drupal\Core\Site\Settings;
use Drupal\simple_oauth\Service\KeyGeneratorServiceInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Prepares sign-in for the portal.
 *
 * Its address and secret differ between environments, so they are no exported
 * configuration.
 */
#[AsCommand(
  name: 'nuruiq:portal',
  description: 'Lets people sign in to the portal. Safe to run repeatedly.',
)]
final class PortalCommand {

  public const string CLIENT_ID = 'portal';
  // A working day. Rights are looked up for each page, not kept in the token.
  private const int TOKEN_SECONDS = 8 * 3600;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PasswordInterface $password,
    #[Autowire(service: 'simple_oauth.key.generator')]
    private readonly KeyGeneratorServiceInterface $keys,
  ) {}

  /**
   * Creates the keys, and creates or updates the client.
   */
  public function __invoke(OutputInterface $output): int {
    $settings = Settings::get('nuruiq_portal', []) + ['url' => '', 'secret' => '', 'keys' => ''];
    if ($settings['url'] === '' || $settings['secret'] === '') {
      $output->writeln('No portal is configured, so nobody can sign in to one.');
      return Command::SUCCESS;
    }
    if (!is_file($settings['keys'] . '/private.key') || !is_file($settings['keys'] . '/public.key')) {
      $this->keys->generateKeys($settings['keys']);
      $output->writeln('Created the keys that sign tokens.');
    }

    $storage = $this->entityTypeManager->getStorage('consumer');
    $known = $storage->loadByProperties(['client_id' => self::CLIENT_ID]);
    /** @var \Drupal\consumers\Entity\ConsumerInterface $client */
    $client = reset($known) ?: $storage->create(['client_id' => self::CLIENT_ID]);
    $redirect = rtrim($settings['url'], '/') . '/signed-in';
    // Saving it would end the session of everybody.
    if (!$client->isNew() && $client->get('redirect')->value === $redirect && $this->password->check($settings['secret'], $client->get('secret')->value)) {
      $output->writeln('The portal is known already.');
      return Command::SUCCESS;
    }
    foreach ([
      'label' => 'NuruIQ portal',
      'secret' => $settings['secret'],
      'redirect' => $redirect,
      'grant_types' => ['authorization_code'],
      'authorization_code_scopes' => ['portal'],
      'confidential' => TRUE,
      'third_party' => FALSE,
      'pkce' => TRUE,
      // It is our own, so nobody is asked whether it may know them.
      'automatic_authorization' => TRUE,
      'access_token_expiration' => self::TOKEN_SECONDS,
    ] as $field => $value) {
      $client->set($field, $value);
    }
    $client->save();
    $output->writeln('People can sign in to the portal at ' . $settings['url'] . '.');
    return Command::SUCCESS;
  }

}
