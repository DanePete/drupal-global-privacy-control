<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_klaro\Plugin\GpcAdapter;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\Attribute\GpcAdapter;
use Drupal\global_privacy_control\GpcAdapterBase;
use Drupal\global_privacy_control\Status\StatusItem;
use Drupal\klaro\KlaroAppInterface;

/**
 * Applies the GPC opt-out to Klaro services.
 *
 * Klaro services are klaro_app config entities; their IDs are the "name" that
 * klaro.js uses, and purposes are klaro_purpose entities.
 */
#[GpcAdapter(
  id: 'klaro',
  label: new TranslatableMarkup('Klaro'),
  consent_module: 'klaro',
  weight: 0,
)]
final class KlaroAdapter extends GpcAdapterBase {

  /**
   * Loads every Klaro service, enabled or not, in Klaro's order.
   *
   * Disabled services are listed too, so a service can be chosen before it
   * is switched on and is honored from its first page view.
   *
   * @return array<string, \Drupal\klaro\KlaroAppInterface>
   *   Klaro services keyed by ID.
   */
  protected function loadApps(): array {
    $storage = $this->entityTypeManager->getStorage('klaro_app');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('weight')->sort('id')->execute();
    $apps = [];
    foreach ($storage->loadMultiple($ids) as $id => $app) {
      if ($app instanceof KlaroAppInterface) {
        $apps[(string) $id] = $app;
      }
    }
    return $apps;
  }

  /**
   * {@inheritdoc}
   */
  public function getServiceOptions(): array {
    // Services in use first; the ones switched off in Klaro after them.
    $enabled = [];
    $disabled = [];
    foreach ($this->loadApps() as $id => $app) {
      $label = (string) $app->label();
      if ($app->status()) {
        $enabled[$id] = $label;
      }
      else {
        $disabled[$id] = (string) $this->t('@label (disabled in Klaro)', ['@label' => $label]);
      }
    }
    return $enabled + $disabled;
  }

  /**
   * {@inheritdoc}
   */
  public function getGroupOptions(): array {
    $options = [];
    foreach ($this->loadConfigEntities('klaro_purpose') as $id => $purpose) {
      $options[$id] = (string) $purpose->label();
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  protected function getServiceMembership(): array {
    $membership = [];
    foreach ($this->loadApps() as $id => $app) {
      $membership[$id] = array_values(array_map('strval', $app->purposes()));
    }
    return $membership;
  }

  /**
   * {@inheritdoc}
   */
  protected function getConsentManagerCacheTags(): array {
    return ['config:klaro_app_list', 'config:klaro_purpose_list'];
  }

  /**
   * {@inheritdoc}
   */
  protected function checkConsentManager(array $blocked): array {
    $apps = $this->loadApps();
    $never_blocked = [];
    $required = [];
    foreach ($blocked as $id) {
      $app = $apps[$id] ?? NULL;
      if ($app === NULL || !$app->status()) {
        continue;
      }
      // klaro_js_alter() leaves the scripts of a service that is both opt-out
      // and required as plain scripts, so the browser runs them before any
      // consent logic can intervene.
      if ($app->isOptOut() && $app->isRequired()) {
        $never_blocked[] = (string) $app->label();
      }
      elseif ($app->isRequired()) {
        $required[] = (string) $app->label();
      }
    }

    $items = [];
    if ($never_blocked !== []) {
      $items[] = new StatusItem(
        'adapter_klaro_never_blocked',
        $this->t('Global Privacy Control: Klaro'),
        $this->t('Services Klaro never blocks'),
        RequirementSeverity::Error,
        $this->t('These services are both "required" and "opt-out" in Klaro, so Klaro does not block their scripts at all and GPC cannot keep them off: @labels. Clear "required" on them in Klaro.', ['@labels' => implode(', ', $never_blocked)]),
      );
    }
    if ($required !== []) {
      $items[] = new StatusItem(
        'adapter_klaro_required',
        $this->t('Global Privacy Control: Klaro required services'),
        $this->t('Overridden for GPC visitors'),
        RequirementSeverity::Warning,
        $this->t('These services are marked "required" in Klaro but also as sale, sharing or targeted advertising, so GPC visitors get them switched off: @labels. If the site cannot work without them, they should not sell or share data.', ['@labels' => implode(', ', $required)]),
      );
    }
    return $items;
  }

}
