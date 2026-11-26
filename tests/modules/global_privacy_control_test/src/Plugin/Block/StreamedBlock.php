<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_test\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A placeholdered block that is never cached, so BigPipe must stream it.
 */
#[Block(id: 'global_privacy_control_test_streamed', admin_label: new TranslatableMarkup('GPC test: streamed'))]
final class StreamedBlock extends BlockBase {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The block.
   */
  public function build(): array {
    return ['#markup' => 'streamed-probe'];
  }

  /**
   * {@inheritdoc}
   */
  public function createPlaceholder(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return 0;
  }

}
