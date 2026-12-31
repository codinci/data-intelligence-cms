<?php

/**
 * @file
 * NuruIQ settings. Every environment-specific value comes from the environment.
 */

$databases['default']['default'] = [
  'driver' => 'mysql',
  'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
  'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
  'host' => getenv('DB_HOST') ?: 'mariadb',
  'port' => getenv('DB_PORT') ?: '3306',
  'database' => getenv('DB_NAME') ?: 'cms',
  'username' => getenv('DB_USER') ?: 'cms',
  'password' => getenv('DB_PASSWORD') ?: '',
  'prefix' => '',
  'collation' => 'utf8mb4_general_ci',
  // Drupal recommends READ COMMITTED: REPEATABLE READ gap locks cause
  // deadlocks on the cache and node_access tables under concurrent writes.
  'isolation_level' => 'READ COMMITTED',
];

$settings['hash_salt'] = getenv('DRUPAL_HASH_SALT') ?: '';
$settings['config_sync_directory'] = '../config/sync';
$settings['file_public_path'] = 'sites/default/files';
// Outside the web root, so Apache can never serve a document directly.
$settings['file_private_path'] = getenv('DRUPAL_PRIVATE_PATH') ?: '/var/private';
$settings['update_free_access'] = FALSE;
$settings['allow_authorize_operations'] = FALSE;
$settings['skip_permissions_hardening'] = TRUE;
$settings['container_yamls'][] = DRUPAL_ROOT . '/sites/default/services.yml';
$settings['file_scan_ignore_directories'] = ['node_modules', 'bower_components'];
$settings['entity_update_batch_size'] = 50;

// Comma-separated host names, for example "cms.example.org,localhost".
$settings['trusted_host_patterns'] = array_map(
  static fn (string $host): string => '^' . preg_quote(trim($host)) . '$',
  explode(',', getenv('DRUPAL_TRUSTED_HOSTS') ?: 'localhost'),
);

// Only believe X-Forwarded-* from the proxy; otherwise clients could spoof IPs.
if ($proxies = getenv('DRUPAL_TRUSTED_PROXIES')) {
  $settings['reverse_proxy'] = TRUE;
  $settings['reverse_proxy_addresses'] = array_map('trim', explode(',', $proxies));
}

// Only the worker gets these. Without them documents wait in the outbox.
$settings['nuruiq_engine'] = [
  'url' => getenv('ENGINE_URL') ?: '',
  'key_id' => getenv('INGESTION_KEY_ID') ?: '',
  'secret' => getenv('INGESTION_SECRET') ?: '',
];

// People sign in to the portal with their account here. The reader secret signs
// for the engine who they are; the portal must not have it.
$settings['nuruiq_portal'] = [
  'url' => getenv('PORTAL_PUBLIC_URL') ?: '',
  'secret' => getenv('PORTAL_OAUTH_SECRET') ?: '',
  'reader_secret' => getenv('READER_SECRET') ?: '',
  // The paths in simple_oauth.settings point here too.
  'keys' => '/var/keys',
];

$config['system.logging']['error_level'] = getenv('APP_ENV') === 'development' ? 'verbose' : 'hide';
