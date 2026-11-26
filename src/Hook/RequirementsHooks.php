<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\global_privacy_control\Status\StatusChecker;

/**
 * Reports misconfiguration on the status report.
 */
final class RequirementsHooks {

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\global_privacy_control\Status\StatusChecker $statusChecker
   *   The status checker.
   */
  public function __construct(
    protected StatusChecker $statusChecker,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Requirements keyed by name.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];
    foreach ($this->statusChecker->check() as $item) {
      $requirements['global_privacy_control_' . $item->id] = $item->toRequirement();
    }
    return $requirements;
  }

}
