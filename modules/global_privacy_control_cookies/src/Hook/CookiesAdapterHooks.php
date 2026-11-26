<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_cookies\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Loads the adapter wherever the COOKiES widget loads.
 */
final class CookiesAdapterHooks {

  /**
   * Implements hook_library_info_alter().
   *
   * COOKiES attaches cookies/cookiesjsr.conf from its widget block, whether it
   * serves cookiesjsr locally or from its CDN, so depending on it covers both.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The libraries of one extension.
   * @param string $extension
   *   The extension the libraries belong to.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension === 'cookies' && isset($libraries['cookiesjsr.conf'])) {
      $libraries['cookiesjsr.conf']['dependencies'][] = 'global_privacy_control_cookies/adapter';
    }
  }

}
