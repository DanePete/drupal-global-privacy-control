<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;

/**
 * Tells whether a consent manager holds back less on the current page.
 *
 * Some consent managers switch themselves off on pages the site lists (Klaro's
 * "disable" URLs, EU Cookie Compliance's "Exclude paths"). There the selected
 * services run for every visitor, so the status notice must not tell a GPC
 * visitor that their request was honored. An adapter implements this optional
 * interface to say so; the notice is then left out of the page.
 *
 * The answer may depend only on the page, never on the visitor, so pages stay
 * the same for everyone at a URL.
 */
interface PageEnforcementInterface {

  /**
   * Returns why the consent manager is off on this page, or NULL.
   *
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Receives what the answer depends on: settings' cache tags and, when the
   *   answer depends on the page, the cache context that tells pages apart.
   *
   * @return string|null
   *   A short machine-readable reason, such as "klaro_disabled_url", or NULL
   *   when the consent manager holds back as usual on this page.
   */
  public function getPageGap(RefinableCacheableDependencyInterface $cacheability): ?string;

}
