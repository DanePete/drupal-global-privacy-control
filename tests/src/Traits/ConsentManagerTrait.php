<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Traits;

/**
 * Tells whether a consent manager can be tested in this code base.
 *
 * Every consent manager is a require-dev dependency, so on Drupal 11 one that
 * cannot be installed is a broken environment and the test must fail, not
 * skip. On Drupal 12 some have no working release yet; their tests are
 * skipped there, saying why, and run again as soon as a release works.
 */
trait ConsentManagerTrait {

  /**
   * Returns why a consent manager cannot be tested, or NULL when it can.
   *
   * Works before the test site is installed, so browser tests can call it
   * ahead of parent::setUp().
   *
   * @param string $module
   *   The consent manager's module name.
   */
  protected static function consentManagerUnavailable(string $module): ?string {
    if ((int) \Drupal::VERSION < 12) {
      return NULL;
    }
    $path = static::extensionPath('module', $module);
    if ($path === NULL) {
      return sprintf('The %s module has no release for Drupal %s in this code base, so its adapter cannot be tested on it.', $module, \Drupal::VERSION);
    }
    if ($module === 'eu_cookie_compliance' && !is_dir($path . '/src/Attribute')) {
      return 'EU Cookie Compliance 1.x cannot be installed on Drupal 12: its ConsentStorageManager uses annotation-based plugin discovery, which Drupal 12 removed. This is upstream; the adapter is tested on Drupal 11.';
    }
    return NULL;
  }

  /**
   * Finds an extension's directory without a bootstrapped Drupal.
   *
   * Extension discovery needs Drupal's file cache, which is not set up before
   * a browser test installs its site, so this looks where Composer and core
   * put extensions instead.
   *
   * @param string $type
   *   The extension type: 'module' or 'theme'.
   * @param string $name
   *   The extension name.
   *
   * @return string|null
   *   The absolute directory, or NULL.
   */
  protected static function extensionPath(string $type, string $name): ?string {
    // core/lib/Drupal.php, three levels below the Drupal root.
    $root = dirname((string) (new \ReflectionClass(\Drupal::class))->getFileName(), 3);
    $patterns = [
      "$root/core/{$type}s/$name",
      "$root/{$type}s/$name",
      "$root/{$type}s/*/$name",
      "$root/{$type}s/*/*/$name",
      "$root/sites/all/{$type}s/$name",
      "$root/sites/all/{$type}s/*/$name",
    ];
    foreach ($patterns as $pattern) {
      // Only directories that hold the extension's .info.yml file count.
      foreach (glob($pattern) ?: [] as $directory) {
        if (is_file("$directory/$name.info.yml")) {
          return $directory;
        }
      }
    }
    return NULL;
  }

  /**
   * Skips the test when a consent manager cannot be tested.
   *
   * @param string $module
   *   The consent manager's module name.
   */
  protected static function skipWithoutConsentManager(string $module): void {
    $reason = static::consentManagerUnavailable($module);
    if ($reason !== NULL) {
      static::markTestSkipped($reason);
    }
  }

}
