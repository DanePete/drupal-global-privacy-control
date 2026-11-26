<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Builds the "Opt-Out Request Honored" status notice.
 *
 * The notice is rendered for everyone, hidden, and revealed by the browser
 * when the visitor is opted out. Rendering it only for GPC visitors would
 * need the server to vary cached pages on the signal.
 *
 * It is plain inline text, never a dialog: California lets a business that
 * processes the signal in a "frictionless manner" display whether the visitor
 * opted out, and nothing else (11 CCR § 7025(f)(3)).
 */
class NoticeBuilder {

  /**
   * Constructs the builder.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Builds the notice render array.
   *
   * @return array<string, mixed>
   *   A render array; empty apart from cache metadata when the notice is off.
   */
  public function build(): array {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $build = [];
    if ($config->get('enabled') && $config->get('notice.enabled')) {
      $build = [
        '#theme' => 'global_privacy_control_notice',
        '#honored_text' => (string) $config->get('notice.honored_text'),
        '#partial_text' => (string) $config->get('notice.partial_text'),
        '#manage_text' => (string) $config->get('notice.manage_text'),
        '#attached' => ['library' => ['global_privacy_control/notice']],
      ];
    }
    CacheableMetadata::createFromObject($config)->applyTo($build);
    return $build;
  }

}
