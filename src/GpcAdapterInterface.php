<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Applies the GPC opt-out to one consent manager.
 *
 * The PHP side lists what the consent manager has configured, stores which of
 * those count as sale, sharing or targeted advertising, and reports
 * misconfiguration. Enforcement happens in the adapter's JavaScript library,
 * because the signal is read in the browser so that pages stay cacheable.
 */
interface GpcAdapterInterface extends PluginInspectionInterface {

  /**
   * Returns the consent manager's name.
   */
  public function label(): TranslatableMarkup;

  /**
   * Returns the config object that holds this adapter's settings.
   *
   * The config object is typed global_privacy_control.adapter_settings and is
   * owned by the module that provides the adapter, so uninstalling the adapter
   * removes its settings.
   */
  public function getConfigName(): string;

  /**
   * Lists the individual services the consent manager has configured.
   *
   * @return array<string, string>
   *   Labels keyed by the ID the consent manager's JavaScript uses.
   */
  public function getServiceOptions(): array;

  /**
   * Lists the groupings (purposes, categories or groups) of the services.
   *
   * @return array<string, string>
   *   Labels keyed by grouping ID. Empty when the consent manager has none.
   */
  public function getGroupOptions(): array;

  /**
   * Returns the form label for the service list.
   */
  public function getServiceLabel(): TranslatableMarkup;

  /**
   * Returns the form label for the grouping list.
   */
  public function getGroupLabel(): TranslatableMarkup;

  /**
   * Returns the IDs the browser must keep off for an opted-out visitor.
   *
   * This is the selected services plus every service in a selected grouping,
   * limited to services that still exist.
   *
   * @return list<string>
   *   Service IDs as the consent manager's JavaScript knows them.
   */
  public function getBlockedIds(): array;

  /**
   * Returns the adapter's entry in drupalSettings.globalPrivacyControl.
   *
   * @return array<string, mixed>
   *   At least 'blocked' (list of IDs) and 'allowExplicitOptIn' (bool).
   */
  public function getClientSettings(): array;

  /**
   * Returns what the client settings depend on.
   */
  public function getCacheableMetadata(): CacheableMetadata;

  /**
   * Checks the adapter's configuration against the consent manager's.
   *
   * @return list<\Drupal\global_privacy_control\Status\StatusItem>
   *   Findings for the status report and the Drush command.
   */
  public function checkStatus(): array;

}
