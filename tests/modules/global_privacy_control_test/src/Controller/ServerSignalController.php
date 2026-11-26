<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_test\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\global_privacy_control\RequestSignalInterface;

/**
 * Renders a page whose content depends on the signal, read on the server.
 */
final class ServerSignalController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\global_privacy_control\RequestSignalInterface $requestSignal
   *   The server-side signal helper.
   */
  public function __construct(
    protected RequestSignalInterface $requestSignal,
  ) {}

  /**
   * Shows whether the request carries the signal.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function __invoke(): array {
    $build = [];
    $cacheability = new CacheableMetadata();
    $opted_out = $this->requestSignal->isOptedOut($cacheability);
    $build['result'] = [
      '#markup' => $opted_out ? 'gpc-server: opted out' : 'gpc-server: not opted out',
    ];
    $cacheability->applyTo($build);
    return $build;
  }

}
