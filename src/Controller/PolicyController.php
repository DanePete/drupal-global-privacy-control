<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\global_privacy_control\ClientSettings;

/**
 * Serves the site's GPC policy as JSON, for decoupled front ends.
 *
 * A headless front end cannot read drupalSettings, so it gets the same data
 * here: what to keep off for an opted-out visitor, the Consent Mode settings,
 * and the notice texts in the request's language. It holds nothing personal
 * and is the same for every visitor, so it caches like any page.
 *
 * The notice texts are plain text, as an administrator typed them. The JSON
 * encoding is safe, but a front end must escape them like any other text
 * before putting them into HTML.
 */
final class PolicyController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\global_privacy_control\ClientSettings $clientSettings
   *   The browser settings builder.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ClientSettings $clientSettings,
  ) {}

  /**
   * Returns the policy.
   */
  public function __invoke(): CacheableJsonResponse {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $cacheability = CacheableMetadata::createFromObject($config);
    $data = ['enabled' => (bool) $config->get('enabled')];
    if ($data['enabled']) {
      $built = $this->clientSettings->build();
      $cacheability->addCacheableDependency($built['cacheability']);
      $data += $built['settings'];
      $data['notice'] = [
        'enabled' => (bool) $config->get('notice.enabled'),
        'honoredText' => (string) $config->get('notice.honored_text'),
        'partialText' => (string) $config->get('notice.partial_text'),
        'manageText' => (string) $config->get('notice.manage_text'),
      ];
    }
    $response = new CacheableJsonResponse($data);
    return $response->addCacheableDependency($cacheability);
  }

}
