<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Declares an adapter that applies the GPC opt-out to one consent manager.
 *
 * The adapter's module attaches its own script, ordered against the consent
 * manager's, in hook_library_info_alter() or hook_page_attachments_alter():
 * where it must go differs from one library to the next.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class GpcAdapter extends Plugin {

  /**
   * Constructs a GpcAdapter attribute.
   *
   * @param string $id
   *   The adapter ID. It is also the key of the adapter's client settings in
   *   drupalSettings.globalPrivacyControl.adapters.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The consent manager's name, as administrators know it.
   * @param string $consent_module
   *   The module that provides the consent manager this adapter supports.
   * @param int $weight
   *   Sort order on the settings form and in the status report.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly string $consent_module,
    public readonly int $weight = 0,
    public readonly ?string $deriver = NULL,
  ) {}

}
