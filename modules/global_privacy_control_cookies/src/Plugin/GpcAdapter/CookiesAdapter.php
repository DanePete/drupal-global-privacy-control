<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_cookies\Plugin\GpcAdapter;

use Drupal\block\BlockInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\Attribute\GpcAdapter;
use Drupal\global_privacy_control\GpcAdapterBase;
use Drupal\global_privacy_control\Status\StatusItem;

/**
 * Applies the GPC opt-out to COOKiES services.
 *
 * COOKiES services are cookies_service config entities whose IDs are the
 * service keys cookiesjsr reports consent for; each belongs to one
 * cookies_service_group.
 */
#[GpcAdapter(
  id: 'cookies',
  label: new TranslatableMarkup('COOKiES'),
  consent_module: 'cookies',
  weight: 20,
)]
final class CookiesAdapter extends GpcAdapterBase {

  /**
   * Loads the COOKiES services, ordered by group weight and label.
   *
   * @return array<string, \Drupal\Core\Config\Entity\ConfigEntityInterface>
   *   Services keyed by ID.
   */
  protected function loadServices(): array {
    $groups = $this->loadGroups();
    $services = $this->loadConfigEntities('cookies_service');
    $group_weight = static function (ConfigEntityInterface $service) use ($groups): int {
      $group = $groups[(string) $service->get('group')] ?? NULL;
      return $group !== NULL ? (int) $group->get('weight') : PHP_INT_MAX;
    };
    uasort($services, static fn (ConfigEntityInterface $a, ConfigEntityInterface $b): int => [
      $group_weight($a),
      (string) $a->label(),
    ] <=> [
      $group_weight($b),
      (string) $b->label(),
    ]);
    return $services;
  }

  /**
   * Loads the COOKiES service groups, ordered by weight.
   *
   * @return array<string, \Drupal\Core\Config\Entity\ConfigEntityInterface>
   *   Groups keyed by ID.
   */
  protected function loadGroups(): array {
    return $this->loadConfigEntities('cookies_service_group');
  }

  /**
   * {@inheritdoc}
   */
  public function getGroupLabel(): TranslatableMarkup {
    return $this->t('Service groups');
  }

  /**
   * {@inheritdoc}
   */
  public function getServiceOptions(): array {
    $groups = $this->loadGroups();
    $options = [];
    foreach ($this->loadServices() as $id => $service) {
      $group = $groups[(string) $service->get('group')] ?? NULL;
      $options[$id] = $group !== NULL
        ? (string) $this->t('@service (@group)', [
          '@service' => (string) $service->label(),
          '@group' => (string) $group->label(),
        ])
        : (string) $service->label();
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function getGroupOptions(): array {
    $options = [];
    foreach ($this->loadGroups() as $id => $group) {
      $options[$id] = (string) $group->label();
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  protected function getServiceMembership(): array {
    $membership = [];
    foreach ($this->loadServices() as $id => $service) {
      $group = (string) $service->get('group');
      $membership[$id] = $group !== '' ? [$group] : [];
    }
    return $membership;
  }

  /**
   * {@inheritdoc}
   *
   * Adds each blocked service's group, because with "group consent" the
   * widget shows one switch per group instead of per service, and the hash
   * that opens the widget's settings.
   */
  public function getClientSettings(): array {
    $settings = parent::getClientSettings();
    $membership = $this->getServiceMembership();
    $settings['groupOf'] = [];
    foreach ($settings['blocked'] as $id) {
      $settings['groupOf'][$id] = $membership[$id][0] ?? '';
    }
    $hash = (string) $this->configFactory->get('cookies.config')->get('open_settings_hash');
    $settings['openSettingsHash'] = $hash !== '' ? '#' . $hash : '';
    return $settings;
  }

  /**
   * {@inheritdoc}
   */
  protected function getConsentManagerCacheTags(): array {
    return ['config:cookies_service_list', 'config:cookies_service_group_list', 'config:cookies.config'];
  }

  /**
   * {@inheritdoc}
   */
  protected function checkConsentManager(array $blocked): array {
    $items = [];
    $always_on = [];
    $services = $this->loadServices();
    foreach ($blocked as $id) {
      if (isset($services[$id]) && !$services[$id]->get('consentRequired')) {
        $always_on[] = (string) $services[$id]->label();
      }
    }
    if ($always_on !== []) {
      $items[] = new StatusItem(
        'adapter_cookies_always_on',
        $this->t('Global Privacy Control: COOKiES required services'),
        $this->t('Overridden for GPC visitors'),
        RequirementSeverity::Warning,
        $this->t('These services need no consent in COOKiES but are selected as sale, sharing or targeted advertising, so GPC visitors get them switched off: @labels.', ['@labels' => implode(', ', $always_on)]),
      );
    }

    $theme = (string) $this->configFactory->get('system.theme')->get('default');
    // COOKiES decides on one block only: CookiesKnockOutService takes the
    // first "COOKiES UI" block of the theme that loadByProperties() returns,
    // enabled or not, and holds services back only where that block's access
    // allows (status and visibility conditions). Another block, however it
    // is set up, does not count, so this looks at the same block.
    $blocks = $this->entityTypeManager->hasDefinition('block')
      ? $this->entityTypeManager->getStorage('block')->loadByProperties([
        'plugin' => 'cookies_ui_block',
        'theme' => $theme,
      ])
      : [];
    $block = reset($blocks);
    if (!$block instanceof BlockInterface) {
      $items[] = new StatusItem(
        'adapter_cookies_widget',
        $this->t('Global Privacy Control: COOKiES widget'),
        $this->t('Widget block not placed'),
        // As "Klaro is not active": nothing is held back for anyone.
        RequirementSeverity::Error,
        $this->t('COOKiES blocks services only where its "COOKiES UI" block is placed. It is not placed in the default theme, so neither COOKiES nor Global Privacy Control can hold its services back, and they run for every visitor, including those who send the signal.'),
      );
    }
    elseif (!$block->status()) {
      $items[] = new StatusItem(
        'adapter_cookies_widget',
        $this->t('Global Privacy Control: COOKiES widget'),
        $this->t('Widget block disabled'),
        RequirementSeverity::Error,
        $this->t('COOKiES looks only at the first "COOKiES UI" block of the default theme, @id, and that block is disabled, so COOKiES holds back no service anywhere, even where another COOKiES UI block is shown. Its services run for every visitor, including those who send the signal. Enable @id, or delete it and keep one COOKiES UI block.', ['@id' => (string) $block->id()]),
      );
    }
    elseif ($block->getVisibility() !== []) {
      $items[] = new StatusItem(
        'adapter_cookies_widget_visibility',
        $this->t('Global Privacy Control: COOKiES widget'),
        $this->t('Widget block shown only in places'),
        RequirementSeverity::Warning,
        $this->t('COOKiES blocks services only where its "COOKiES UI" block @id is shown. That block has visibility conditions, so on other pages and for other roles its services run for every visitor, including those who send the signal. Remove the conditions, so the block is shown wherever these services are used.', ['@id' => (string) $block->id()]),
      );
    }
    return $items;
  }

}
