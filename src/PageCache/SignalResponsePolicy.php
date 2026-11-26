<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\PageCache;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps responses that depend on the GPC signal out of the page cache.
 *
 * The anonymous page cache ignores cache contexts, so a page that renders
 * differently for the signal would be served to everyone in whichever variant
 * was stored first. The decision is taken from the response's own cache
 * contexts, which bubble up from render-cache and dynamic page cache hits too;
 * whether the server-side helper ran on this request does not matter.
 */
final class SignalResponsePolicy implements ResponsePolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Response $response, Request $request): ?string {
    return static::dependsOnSignal($response) ? static::DENY : NULL;
  }

  /**
   * Whether a response carries the gpc_signal cache context.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   */
  public static function dependsOnSignal(Response $response): bool {
    return $response instanceof CacheableResponseInterface
      && in_array('gpc_signal', $response->getCacheableMetadata()->getCacheContexts(), TRUE);
  }

}
