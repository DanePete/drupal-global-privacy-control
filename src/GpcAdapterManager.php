<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\global_privacy_control\Attribute\GpcAdapter;

/**
 * Discovers consent manager adapters.
 *
 * Adapters live in their own submodules, so a definition only exists while
 * both the adapter and its consent manager are installed.
 */
class GpcAdapterManager extends DefaultPluginManager {

  /**
   * Constructs the adapter plugin manager.
   *
   * @param \Traversable<string, string> $namespaces
   *   Namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The cache backend for definitions.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/GpcAdapter', $namespaces, $module_handler, GpcAdapterInterface::class, GpcAdapter::class);
    $this->alterInfo('global_privacy_control_adapter_info');
    $this->setCacheBackend($cache_backend, 'global_privacy_control_adapter_plugins');
  }

  /**
   * {@inheritdoc}
   *
   * Drops adapters whose consent manager is not installed, so a third-party
   * adapter that ships without declaring the dependency cannot break pages.
   *
   * @return array<string, array<string, mixed>>
   *   Definitions.
   */
  protected function findDefinitions(): array {
    return array_filter(parent::findDefinitions(), fn (array $definition): bool => $this->moduleHandler->moduleExists($definition['consent_module']));
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   Definitions sorted by weight, then label.
   */
  public function getDefinitions(): array {
    $definitions = parent::getDefinitions();
    uasort($definitions, static fn (array $a, array $b): int => [
      $a['weight'],
      (string) $a['label'],
    ] <=> [
      $b['weight'],
      (string) $b['label'],
    ]);
    return $definitions;
  }

  /**
   * Returns every installed adapter.
   *
   * @return array<string, \Drupal\global_privacy_control\GpcAdapterInterface>
   *   Adapters keyed by plugin ID.
   */
  public function getAdapters(): array {
    $adapters = [];
    foreach (array_keys($this->getDefinitions()) as $id) {
      $adapter = $this->createInstance($id);
      assert($adapter instanceof GpcAdapterInterface);
      $adapters[$id] = $adapter;
    }
    return $adapters;
  }

}
