<?php

/**
 * @file
 * Installs Drupal from config/sync, non-interactively.
 *
 * Core's `dr install` only builds SQLite demo sites and Drush 15 dropped
 * `site:install --existing-config`, so this calls the installer API that core's
 * own existing-configuration tests use. Do not call it directly on a database
 * with tables in it; init-site.sh checks that first.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  exit(1);
}

$root = dirname(__DIR__) . '/web';
chdir($root);
$class_loader = require $root . '/autoload.php';

if (!file_exists(dirname($root) . '/config/sync/core.extension.yml')) {
  fwrite(STDERR, "config/sync has no exported configuration.\n");
  exit(1);
}
$password = getenv('DRUPAL_ADMIN_PASSWORD');
if (!$password) {
  fwrite(STDERR, "DRUPAL_ADMIN_PASSWORD is required for the first installation.\n");
  exit(1);
}

require_once $root . '/core/includes/install.core.inc';
install_drupal($class_loader, [
  'interactive' => FALSE,
  'site_path' => 'sites/default',
  'parameters' => [
    'profile' => 'minimal',
    'langcode' => 'en',
    'existing_config' => TRUE,
  ],
  'forms' => [
    'install_configure_form' => [
      // Validated because programmatic submission bypasses #access, but never
      // saved: the real value comes from system.site in config/sync.
      'site_name' => 'ignored',
      'account' => [
        'name' => getenv('DRUPAL_ADMIN_USER') ?: 'admin',
        'mail' => 'admin@example.com',
        'pass' => ['pass1' => $password, 'pass2' => $password],
      ],
      'enable_update_status_module' => NULL,
      'enable_update_status_emails' => NULL,
    ],
  ],
]);
echo "Drupal installed from config/sync.\n";
