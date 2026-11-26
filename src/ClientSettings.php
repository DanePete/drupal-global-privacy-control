<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Builds the browser's settings, identical for every visitor.
 *
 * Nothing here depends on the request or the user. That is the whole point:
 * the page can be cached once and still honor each visitor's own signal,
 * because the browser decides.
 */
class ClientSettings {

  /**
   * Session cookie that marks a browser signed in to an opted-out account.
   */
  public const ACCOUNT_COOKIE = 'gpc_account_opt_out';

  /**
   * Constructs the service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\global_privacy_control\GpcAdapterManager $adapterManager
   *   The adapter plugin manager.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected GpcAdapterManager $adapterManager,
  ) {}

  /**
   * Whether honoring the signal is switched on.
   */
  public function isEnabled(): bool {
    return (bool) $this->configFactory->get('global_privacy_control.settings')->get('enabled');
  }

  /**
   * Builds drupalSettings.globalPrivacyControl.
   *
   * @return array{settings: array<string, mixed>, cacheability: \Drupal\Core\Cache\CacheableMetadata}
   *   The settings and what they depend on.
   */
  public function build(): array {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $cacheability = CacheableMetadata::createFromObject($config);

    $consent_mode = FALSE;
    if ($config->get('consent_mode.enabled')) {
      $consent_mode = [
        'dataLayer' => (string) $config->get('consent_mode.data_layer'),
        'types' => array_values((array) $config->get('consent_mode.types')),
        'adsDataRedaction' => (bool) $config->get('consent_mode.ads_data_redaction'),
        'restrictedDataProcessing' => (bool) $config->get('consent_mode.restricted_data_processing'),
      ];
    }

    $adapters = [];
    foreach ($this->adapterManager->getAdapters() as $id => $adapter) {
      $adapters[$id] = $adapter->getClientSettings();
      $cacheability->addCacheableDependency($adapter->getCacheableMetadata());
    }
    $settings = [
      'accountCookie' => $config->get('account.enabled') ? static::ACCOUNT_COOKIE : '',
      'consentMode' => $consent_mode,
      'adapters' => $adapters,
    ];

    return ['settings' => $settings, 'cacheability' => $cacheability];
  }

}
