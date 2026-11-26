<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the GPC signal on the server, with the cache handling it needs.
 *
 * Use this only where the answer changes what the server does: a server-side
 * tag, a call to an advertising API, a webhook to a data broker. Pages should
 * not change markup on the signal; the browser applies it from the same cached
 * page for everyone.
 *
 * Every method takes the cacheability of whatever uses the answer, and adds
 * what the answer depends on to it; the caller must apply that cacheability
 * to its output. The gpc_signal cache context then travels with the output,
 * including out of the render cache, and any response carrying it is kept out
 * of the anonymous page cache (which ignores contexts) and sent with
 * "Vary: Sec-GPC". The dynamic page cache and the render cache vary on it.
 */
interface RequestSignalInterface {

  /**
   * Whether the request carries the GPC signal and honoring is switched on.
   *
   * Adds the gpc_signal cache context and the settings' cache tags.
   *
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   The cacheability of whatever depends on the answer.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   (optional) The request; defaults to the current request.
   */
  public function hasSignal(RefinableCacheableDependencyInterface $cacheability, ?Request $request = NULL): bool;

  /**
   * Whether the visitor has opted out, by the signal or on their account.
   *
   * Adds the gpc_signal cache context, the settings' cache tags, the user
   * cache context and, for a signed-in account, the tag of its opt-out record,
   * which changes when the record does.
   *
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   The cacheability of whatever depends on the answer.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   (optional) The request; defaults to the current request.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   (optional) The account; defaults to the current user.
   */
  public function isOptedOut(RefinableCacheableDependencyInterface $cacheability, ?Request $request = NULL, ?AccountInterface $account = NULL): bool;

}
