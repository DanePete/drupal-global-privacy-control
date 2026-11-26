<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Status;

use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * One finding about the module's configuration.
 *
 * The same findings feed the status report and the Drush command, so the two
 * can never disagree about whether a site honors the signal.
 */
final class StatusItem {

  /**
   * Constructs a StatusItem.
   *
   * @param string $id
   *   A machine name, unique within one check run.
   * @param \Stringable|string $title
   *   What was checked.
   * @param \Stringable|string $value
   *   The short result.
   * @param \Drupal\Core\Extension\Requirement\RequirementSeverity $severity
   *   How serious the finding is.
   * @param \Stringable|string $description
   *   (optional) What it means and what to do about it.
   */
  public function __construct(
    public readonly string $id,
    public readonly \Stringable|string $title,
    public readonly \Stringable|string $value,
    public readonly RequirementSeverity $severity,
    public readonly \Stringable|string $description = '',
  ) {}

  /**
   * Returns the item in hook_runtime_requirements() form.
   *
   * @return array{title: \Stringable|string, value: \Stringable|string, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, description?: \Stringable|string}
   *   A requirement array.
   */
  public function toRequirement(): array {
    $requirement = [
      'title' => $this->title,
      'value' => $this->value,
      'severity' => $this->severity,
    ];
    if ((string) $this->description !== '') {
      $requirement['description'] = $this->description;
    }
    return $requirement;
  }

}
