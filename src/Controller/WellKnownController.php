<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;

/**
 * Serves /.well-known/gpc.json, the GPC support resource.
 *
 * The specification asks for a JSON object with a boolean "gpc" member and an
 * optional RFC 3339 full-date "lastUpdate", served as application/json. The
 * response is the same for everyone, so it is cached like any page and
 * invalidated when the settings change.
 */
final class WellKnownController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the support resource, or 404 when it is switched off.
   *
   * The 404 is cacheable and tagged with the settings too, so switching the
   * resource on takes effect at once instead of waiting for a cached 404 to
   * expire.
   */
  public function __invoke(): CacheableJsonResponse {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $cacheability = CacheableMetadata::createFromObject($config);

    if (!$config->get('enabled') || !$config->get('well_known.enabled')) {
      $response = new CacheableJsonResponse(['message' => 'Not found'], 404);
      return $response->addCacheableDependency($cacheability);
    }

    $data = ['gpc' => TRUE];
    $last_update = (string) $config->get('well_known.last_update');
    if ($last_update !== '') {
      $data['lastUpdate'] = $last_update;
    }
    $response = new CacheableJsonResponse($data);
    // The resource is public by specification; letting other origins read it
    // helps browser-based GPC checkers and costs nothing.
    $response->headers->set('Access-Control-Allow-Origin', '*');
    return $response->addCacheableDependency($cacheability);
  }

}
