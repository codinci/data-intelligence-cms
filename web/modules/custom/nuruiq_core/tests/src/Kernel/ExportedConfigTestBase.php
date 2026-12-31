<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Loads the content model, workflow and roles that are really deployed.
 */
abstract class ExportedConfigTestBase extends KernelTestBase {

  /**
   * The deployed modules; ContentModelTest checks this against core.extension.
   *
   * A shared test environment needs them declared statically.
   *
   * @var string[]
   */
  protected static $modules = [
    'automated_cron',
    'block',
    'breakpoint',
    'ckeditor5',
    'consumers',
    'content_moderation',
    'contextual',
    'datetime',
    'dblog',
    'dynamic_page_cache',
    'editor',
    'field',
    'file',
    'filter',
    'image',
    'jsonapi',
    'layout_builder',
    'layout_discovery',
    'link',
    'menu_link_content',
    'menu_ui',
    'navigation',
    'node',
    'nuruiq_core',
    'nuruiq_ingestion',
    'nuruiq_portal',
    'options',
    'page_cache',
    'path',
    'path_alias',
    'serialization',
    'simple_oauth',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
  ];

  /**
   * ID key and config prefix per entity type, in dependency order.
   */
  private const array CONFIG_ENTITIES = [
    'date_format' => ['id', 'core.date_format.'],
    'node_type' => ['type', 'node.type.'],
    'taxonomy_vocabulary' => ['vid', 'taxonomy.vocabulary.'],
    'filter_format' => ['format', 'filter.format.'],
    'field_storage_config' => ['id', 'field.storage.'],
    'field_config' => ['id', 'field.field.'],
    'workflow' => ['id', 'workflows.workflow.'],
    'user_role' => ['id', 'user.role.'],
    'oauth2_token_type' => ['id', 'simple_oauth.oauth2_token.bundle.'],
    'oauth2_scope' => ['id', 'simple_oauth.oauth2_scope.'],
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Core only does this when the path is set before the container is built.
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpEnvironment(): void {
    parent::setUpEnvironment();
    foreach ([
      'user',
      'file',
      'node',
      'taxonomy_term',
      'content_moderation_state',
      'path_alias',
      'menu_link_content',
      'consumer',
      'oauth2_token',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('nuruiq_core', ['nuruiq_processing_status']);
    $this->installSchema('nuruiq_ingestion', ['nuruiq_outbox', 'nuruiq_figure', 'nuruiq_figure_decision']);

    $sync = $this->exportedConfig();
    foreach (self::CONFIG_ENTITIES as $entity_type => [$id_key, $prefix]) {
      $storage = $this->container->get('entity_type.manager')->getStorage($entity_type);
      assert($storage instanceof ConfigEntityStorageInterface);
      foreach ($sync->listAll($prefix) as $name) {
        $values = $sync->read($name);
        if (!$storage->load($values[$id_key])) {
          $storage->createFromStorageRecord($values)->save();
        }
      }
    }
    $this->config('simple_oauth.settings')->setData($sync->read('simple_oauth.settings'))->save();
    // Claim uid 1, which would otherwise bypass access checks in tests.
    User::create(['name' => 'root'])->save();
  }

  /**
   * Returns the configuration that deployments install from.
   */
  protected function exportedConfig(): FileStorage {
    return new FileStorage($this->root . '/../config/sync');
  }

  /**
   * Creates an active account with one of the exported roles.
   */
  protected function accountWithRole(string $role): UserInterface {
    $account = User::create([
      'name' => $role . $this->randomMachineName(),
      'status' => 1,
      'roles' => $role === 'authenticated' ? [] : [$role],
    ]);
    $account->save();
    return $account;
  }

  /**
   * Creates a research report in a moderation state.
   */
  protected function createReport(string $state, ?string $access_level = 'public', int $uid = 1, array $values = []): NodeInterface {
    $node = Node::create($values + [
      'type' => 'research_report',
      'title' => 'Test report',
      'uid' => $uid,
      'field_access_level' => $access_level,
      'moderation_state' => $state,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Publishes changed content the regular way, through every review step.
   */
  protected function publishChanges(NodeInterface $node): void {
    foreach (['draft', 'approved', 'published'] as $state) {
      $node->set('moderation_state', $state)->save();
    }
  }

}
