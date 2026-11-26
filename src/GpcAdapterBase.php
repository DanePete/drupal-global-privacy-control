<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\global_privacy_control\Status\StatusItem;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared behavior for adapters whose options come from config entities.
 *
 * Subclasses describe the consent manager: which services exist, which
 * groupings they belong to, and anything about the manager's own settings that
 * would stop the opt-out from working.
 */
abstract class GpcAdapterBase extends PluginBase implements GpcAdapterInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the adapter.
   *
   * @param array<string, mixed> $configuration
   *   Plugin configuration (unused; settings live in config).
   * @param string $plugin_id
   *   The plugin ID.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   Plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('config.factory'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Lists every service the consent manager knows, with its groupings.
   *
   * @return array<array-key, list<string>>
   *   Grouping IDs keyed by service ID, in the consent manager's order. PHP
   *   turns numeric IDs into integer keys; callers cast them back.
   */
  abstract protected function getServiceMembership(): array;

  /**
   * Returns the cache tags of the consent manager's configuration.
   *
   * @return list<string>
   *   Cache tags.
   */
  abstract protected function getConsentManagerCacheTags(): array;

  /**
   * Checks settings of the consent manager that can defeat the opt-out.
   *
   * @param list<string> $blocked
   *   The resolved blocked service IDs.
   *
   * @return list<\Drupal\global_privacy_control\Status\StatusItem>
   *   Findings.
   */
  protected function checkConsentManager(array $blocked): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->definition()['label'];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigName(): string {
    return $this->definition()['provider'] . '.settings';
  }

  /**
   * Returns the plugin definition as the attribute discovery builds it.
   *
   * @return array<string, mixed>
   *   The definition.
   */
  protected function definition(): array {
    $definition = $this->getPluginDefinition();
    assert(is_array($definition));
    return $definition;
  }

  /**
   * Returns the adapter's settings.
   */
  protected function config(): ImmutableConfig {
    return $this->configFactory->get($this->getConfigName());
  }

  /**
   * Returns the directly selected service IDs.
   *
   * @return list<string>
   *   Service IDs.
   */
  public function getSelectedServices(): array {
    return array_values(array_map('strval', (array) $this->config()->get('services')));
  }

  /**
   * Returns the selected grouping IDs.
   *
   * @return list<string>
   *   Grouping IDs.
   */
  public function getSelectedGroups(): array {
    return array_values(array_map('strval', (array) $this->config()->get('groups')));
  }

  /**
   * Whether a visitor may switch on one selected service after a notice.
   */
  public function allowsExplicitOptIn(): bool {
    return (bool) $this->config()->get('allow_explicit_opt_in');
  }

  /**
   * {@inheritdoc}
   */
  public function getServiceLabel(): TranslatableMarkup {
    return $this->t('Services');
  }

  /**
   * {@inheritdoc}
   */
  public function getGroupLabel(): TranslatableMarkup {
    return $this->t('Purposes');
  }

  /**
   * {@inheritdoc}
   */
  public function getBlockedIds(): array {
    return BlockedIdResolver::resolve($this->getSelectedServices(), $this->getSelectedGroups(), $this->getServiceMembership());
  }

  /**
   * {@inheritdoc}
   */
  public function getClientSettings(): array {
    return [
      'blocked' => $this->getBlockedIds(),
      'allowExplicitOptIn' => $this->allowsExplicitOptIn(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return (new CacheableMetadata())
      ->addCacheableDependency($this->config())
      ->addCacheTags($this->getConsentManagerCacheTags());
  }

  /**
   * {@inheritdoc}
   */
  public function checkStatus(): array {
    $label = $this->label();
    $id = $this->getPluginId();
    $items = [];
    $blocked = $this->getBlockedIds();

    if ($blocked === []) {
      $items[] = new StatusItem(
        "adapter_{$id}_empty",
        $this->t('Global Privacy Control: @manager', ['@manager' => $label]),
        $this->t('Nothing selected'),
        // An error, so "drush gpc-status" fails a deployment that would tell
        // GPC visitors their request was honored while nothing is blocked.
        RequirementSeverity::Error,
        $this->t('No @manager service is marked as sale, sharing or targeted advertising, so GPC visitors are treated like everyone else in @manager. Choose the services on the <a href=":url">Global Privacy Control settings</a>.', [
          '@manager' => $label,
          ':url' => $this->settingsUrl(),
        ]),
      );
    }
    else {
      $items[] = new StatusItem(
        "adapter_{$id}",
        $this->t('Global Privacy Control: @manager', ['@manager' => $label]),
        $this->formatPlural(count($blocked), 'Keeps 1 service off for GPC visitors', 'Keeps @count services off for GPC visitors'),
        RequirementSeverity::OK,
        $this->t('Blocked for GPC visitors: @ids.', ['@ids' => implode(', ', $blocked)]),
      );
    }

    $membership = $this->getServiceMembership();
    $unknown_services = BlockedIdResolver::unknown($this->getSelectedServices(), $membership);
    $unknown_groups = BlockedIdResolver::unknown($this->getSelectedGroups(), $this->getGroupOptions());
    $unknown = array_merge($unknown_services, $unknown_groups);
    if ($unknown !== []) {
      $items[] = new StatusItem(
        "adapter_{$id}_unknown",
        $this->t('Global Privacy Control: @manager selections', ['@manager' => $label]),
        $this->t('Missing selections'),
        RequirementSeverity::Warning,
        $this->t('These selections no longer exist in @manager and are ignored: @ids. Review the <a href=":url">Global Privacy Control settings</a>.', [
          '@manager' => $label,
          '@ids' => implode(', ', $unknown),
          ':url' => $this->settingsUrl(),
        ]),
      );
    }

    return array_merge($items, $this->checkConsentManager($blocked));
  }

  /**
   * Loads every config entity of a type, sorted by weight, then label.
   *
   * @param string $entity_type_id
   *   The config entity type.
   *
   * @return array<string, \Drupal\Core\Config\Entity\ConfigEntityInterface>
   *   Entities keyed by ID as strings.
   */
  protected function loadConfigEntities(string $entity_type_id): array {
    $entities = [];
    foreach ($this->entityTypeManager->getStorage($entity_type_id)->loadMultiple() as $id => $entity) {
      if ($entity instanceof ConfigEntityInterface) {
        $entities[(string) $id] = $entity;
      }
    }
    uasort($entities, static fn (ConfigEntityInterface $a, ConfigEntityInterface $b): int => [
      (int) $a->get('weight'),
      (string) $a->label(),
    ] <=> [
      (int) $b->get('weight'),
      (string) $b->label(),
    ]);
    return $entities;
  }

  /**
   * Returns the settings form URL as a string.
   */
  protected function settingsUrl(): string {
    return Url::fromRoute('global_privacy_control.settings')->toString();
  }

}
