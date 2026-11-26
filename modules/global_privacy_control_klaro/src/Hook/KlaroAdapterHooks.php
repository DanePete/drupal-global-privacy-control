<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_klaro\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Orders the adapter before Klaro's own script.
 */
final class KlaroAdapterHooks {

  /**
   * Implements hook_library_info_alter().
   *
   * As a dependency of klaro/klaro the adapter is output wherever Klaro is,
   * and before klaro.drupal.js, whose behavior creates the consent manager
   * that applies stored consent at once.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The libraries of one extension.
   * @param string $extension
   *   The extension the libraries belong to.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension === 'klaro' && isset($libraries['klaro'])) {
      $libraries['klaro']['dependencies'][] = 'global_privacy_control_klaro/adapter';
    }
  }

}
