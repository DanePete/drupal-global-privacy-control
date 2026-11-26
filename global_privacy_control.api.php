<?php

/**
 * @file
 * Hooks provided by the Global Privacy Control module.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters consent manager adapter definitions.
 *
 * Adapters are GpcAdapter plugins. Use this to replace the class of a shipped
 * adapter, for example to support a site-specific fork of a consent manager.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   Adapter definitions keyed by plugin ID. Each has 'id', 'label',
 *   'consent_module', 'weight', 'class' and 'provider'.
 *
 * @see \Drupal\global_privacy_control\Attribute\GpcAdapter
 * @see \Drupal\global_privacy_control\GpcAdapterManager
 */
function hook_global_privacy_control_adapter_info_alter(array &$definitions): void {
  if (isset($definitions['klaro'])) {
    $definitions['klaro']['class'] = '\Drupal\my_module\MyKlaroAdapter';
  }
}

/**
 * @} End of "addtogroup hooks".
 */
