<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\global_privacy_control\Status\StatusChecker;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Reports whether the site honors the Global Privacy Control signal.
 */
final class GlobalPrivacyControlCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs the commands.
   *
   * @param \Drupal\global_privacy_control\Status\StatusChecker $statusChecker
   *   The status checker.
   */
  public function __construct(
    protected StatusChecker $statusChecker,
  ) {
    parent::__construct();
  }

  /**
   * Lists every Global Privacy Control check; exits 1 when one is an error.
   *
   * The same checks as the status report, so a deploy pipeline can stop on a
   * configuration that would let a sale-or-share service run for a GPC
   * visitor. RowsOfFields comes first in the return type because Drush takes
   * the output format options from the first declared type.
   *
   * @param array<string, mixed> $options
   *   Command options.
   */
  #[CLI\Command(name: 'global-privacy-control:status', aliases: ['gpc-status'])]
  #[CLI\FieldLabels(labels: ['severity' => 'Severity', 'check' => 'Check', 'result' => 'Result', 'details' => 'Details'])]
  #[CLI\DefaultTableFields(fields: ['severity', 'check', 'result'])]
  #[CLI\Usage(name: 'drush global-privacy-control:status', description: 'Show the checks as a table.')]
  #[CLI\Usage(name: 'drush gpc-status --format=json', description: 'Show the checks as JSON for a pipeline.')]
  public function status(array $options = ['format' => 'table']): RowsOfFields|CommandResult {
    $items = $this->statusChecker->check();
    $rows = [];
    foreach ($items as $item) {
      $rows[$item->id] = [
        'severity' => strtolower($item->severity->name),
        'check' => PlainTextOutput::renderFromHtml((string) $item->title),
        'result' => PlainTextOutput::renderFromHtml((string) $item->value),
        'details' => PlainTextOutput::renderFromHtml((string) $item->description),
      ];
    }
    if (StatusChecker::hasErrors($items)) {
      $this->logger()?->error(dt('At least one check failed: the signal is not fully honored.'));
      return CommandResult::dataWithExitCode(new RowsOfFields($rows), self::EXIT_FAILURE);
    }
    return new RowsOfFields($rows);
  }

}
