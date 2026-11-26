<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_test\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\RequestSignalInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Calls hasSignal() exactly as the README shows, inside a cached block.
 */
#[Block(id: 'global_privacy_control_test_signal', admin_label: new TranslatableMarkup('GPC test: signal'))]
final class SignalProbeBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * The signal helper.
   */
  protected RequestSignalInterface $requestSignal;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $block = new static($configuration, $plugin_id, $plugin_definition);
    $block->requestSignal = $container->get(RequestSignalInterface::class);
    return $block;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The block.
   */
  public function build(): array {
    $build = [];
    $cacheability = new CacheableMetadata();
    $build['#markup'] = $this->requestSignal->hasSignal($cacheability) ? 'signal-probe: signal' : 'signal-probe: no signal';
    $cacheability->applyTo($build);
    return $build;
  }

}
