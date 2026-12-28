<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\node\NodeAccessRebuild;

/**
 * Installation hooks for NuruIQ Core.
 *
 * Separate from NuruiqCoreHooks because node's grant storage depends on the
 * class that implements the grants, and the rebuild depends on that storage.
 */
final class NuruiqCoreInstallHooks {

  public function __construct(private readonly NodeAccessRebuild $nodeAccessRebuild) {}

  /**
   * Implements hook_modules_installed().
   *
   * Installing Node writes a grant that lets everybody view every published
   * node. Core only flags that a rebuild is due when a module with grants
   * arrives, so until somebody rebuilds, restricted documents are public. Last,
   * so that it runs after Node has set that flag.
   */
  #[Hook('modules_installed', order: Order::Last)]
  public function modulesInstalled(array $modules): void {
    if (in_array('nuruiq_core', $modules, TRUE)) {
      $this->nodeAccessRebuild->rebuild();
    }
  }

}
