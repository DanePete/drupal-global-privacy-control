<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_klaro\Plugin\GpcAdapter;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\Attribute\GpcAdapter;
use Drupal\global_privacy_control\GpcAdapterBase;
use Drupal\global_privacy_control\Status\StatusItem;
use Drupal\klaro\KlaroAppInterface;
use Drupal\user\RoleInterface;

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
    $items = $this->checkKlaroActive($apps, $blocked);
    // While Klaro is not active, nothing is blocked, so a required service is
    // not "switched off" either; checkKlaroActive() has named it.
    $active = !isset($items['adapter_klaro_inactive']);
    $items = array_values($items);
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
      elseif ($app->isRequired() && $active) {
        $required[] = (string) $app->label();
      }
    }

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

  /**
   * Finds where Klaro itself blocks nothing.
   *
   * The Klaro module attaches its library and rewrites scripts only for users
   * with "use klaro" (which it grants to no role when installed), only while
   * at least one enabled service needs consent or unknown resources are
   * blocked, and never on its "disable" URLs (klaro_page_attachments(),
   * klaro_js_alter() and KlaroHelper). Where it blocks nothing, every script
   * runs before any consent logic, so this adapter cannot keep anything off.
   *
   * @param array<string, \Drupal\klaro\KlaroAppInterface> $apps
   *   Every Klaro service, keyed by ID.
   * @param list<string> $blocked
   *   The resolved blocked service IDs.
   *
   * @return array<string, \Drupal\global_privacy_control\Status\StatusItem>
   *   Findings keyed by ID.
   */
  protected function checkKlaroActive(array $apps, array $blocked): array {
    $enabled_blocked = [];
    foreach ($blocked as $id) {
      if (isset($apps[$id]) && $apps[$id]->status()) {
        $enabled_blocked[] = (string) $apps[$id]->label();
      }
    }
    if ($enabled_blocked === []) {
      return [];
    }
    $labels = implode(', ', $enabled_blocked);
    $settings = $this->configFactory->get('klaro.settings');
    $items = [];

    $needs_consent = (bool) $settings->get('block_unknown');
    foreach ($apps as $app) {
      $needs_consent = $needs_consent || ($app->status() && !$app->isRequired());
    }
    if (!$needs_consent) {
      $items['adapter_klaro_inactive'] = new StatusItem(
        'adapter_klaro_inactive',
        $this->t('Global Privacy Control: Klaro'),
        $this->t('Klaro is not active'),
        RequirementSeverity::Error,
        $this->t('Every enabled Klaro service is "required", so Klaro does not load at all and blocks no script, and GPC cannot keep these services off: @labels. Clear "required" on them in Klaro.', ['@labels' => $labels]),
      );
    }

    $without = [];
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple([
      RoleInterface::ANONYMOUS_ID,
      RoleInterface::AUTHENTICATED_ID,
    ]);
    foreach ($roles as $role) {
      if (!$role->isAdmin() && !$role->hasPermission('use klaro')) {
        $without[] = (string) $role->label();
      }
    }
    if ($without !== []) {
      $items['adapter_klaro_permission'] = new StatusItem(
        'adapter_klaro_permission',
        $this->t('Global Privacy Control: Klaro permission'),
        $this->t('Klaro is off for some visitors'),
        RequirementSeverity::Error,
        $this->t('Klaro blocks scripts only for users with the "use klaro" permission, which these roles do not have: @roles. For them Klaro blocks no script, so these services run whatever the visitor\'s browser sends: @labels. Grant "use klaro" to these roles.', [
          '@roles' => implode(', ', $without),
          '@labels' => $labels,
        ]),
      );
    }

    $disabled_urls = array_filter(array_map('strval', (array) $settings->get('disable_urls')), static fn (string $pattern): bool => trim($pattern) !== '');
    if ($disabled_urls !== []) {
      $items['adapter_klaro_disabled_urls'] = new StatusItem(
        'adapter_klaro_disabled_urls',
        $this->t('Global Privacy Control: Klaro disabled URLs'),
        $this->t('Klaro is off on some pages'),
        RequirementSeverity::Warning,
        $this->t('Klaro blocks no script on pages whose URL matches its "disable" patterns (@patterns), so these services run there for every visitor, including those who send the signal: @labels.', [
          '@patterns' => implode(', ', $disabled_urls),
          '@labels' => $labels,
        ]),
      );
    }
    return $items;
  }

}
