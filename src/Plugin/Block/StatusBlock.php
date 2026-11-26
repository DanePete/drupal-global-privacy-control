<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\NoticeBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Places the "Opt-Out Request Honored" notice in a region.
 *
 * The block is the same for every visitor and caches normally; the browser
 * reveals it only to visitors who are opted out.
 */
#[Block(
  id: 'global_privacy_control_status',
  admin_label: new TranslatableMarkup('Global Privacy Control status'),
  category: new TranslatableMarkup('Privacy'),
)]
final class StatusBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the block.
   *
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   * @param \Drupal\global_privacy_control\NoticeBuilder $noticeBuilder
   *   The notice builder.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected NoticeBuilder $noticeBuilder,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get(NoticeBuilder::class));
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    // The notice explains itself; a block title above it would only repeat it.
    return ['label_display' => FALSE] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The notice render array.
   */
  public function build(): array {
    return $this->noticeBuilder->build();
  }

}
