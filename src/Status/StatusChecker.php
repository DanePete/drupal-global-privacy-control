<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Status;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\global_privacy_control\GpcAdapterManager;

/**
 * Finds configuration that would stop the signal from being honored.
 */
class StatusChecker {

  use StringTranslationTrait;

  /**
   * Consent managers this project ships an adapter for.
   *
   * @var array<string, string>
   *   Adapter module names keyed by consent manager module name.
   */
  public const KNOWN_ADAPTERS = [
    'klaro' => 'global_privacy_control_klaro',
    'eu_cookie_compliance' => 'global_privacy_control_eu_cookie_compliance',
    'cookies' => 'global_privacy_control_cookies',
  ];

  /**
   * Constructs the checker.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\global_privacy_control\GpcAdapterManager $adapterManager
   *   The adapter plugin manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list, for human-readable module names.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\global_privacy_control\AccountOptOutInterface $accountOptOut
   *   The account opt-out records.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected GpcAdapterManager $adapterManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleList,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountOptOutInterface $accountOptOut,
  ) {}

  /**
   * Runs every check.
   *
   * @return list<\Drupal\global_privacy_control\Status\StatusItem>
   *   Findings, most fundamental first.
   */
  public function check(): array {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $settings_url = Url::fromRoute('global_privacy_control.settings')->toString();

    if (!$config->get('enabled')) {
      return [
        new StatusItem(
          'enabled',
          $this->t('Global Privacy Control'),
          $this->t('Not honored'),
          RequirementSeverity::Warning,
          $this->t('Honoring the signal is switched off, so browsers that send Global Privacy Control are treated like any other. Switch it on in the <a href=":url">Global Privacy Control settings</a>.', [':url' => $settings_url]),
        ),
      ];
    }

    $items = [
      new StatusItem('enabled', $this->t('Global Privacy Control'), $this->t('Honored'), RequirementSeverity::OK),
    ];

    foreach (static::KNOWN_ADAPTERS as $consent_module => $adapter_module) {
      if ($this->moduleHandler->moduleExists($consent_module) && !$this->moduleHandler->moduleExists($adapter_module)) {
        $items[] = new StatusItem(
          "missing_{$adapter_module}",
          $this->t('Global Privacy Control: @manager', ['@manager' => $this->moduleList->getName($consent_module)]),
          $this->t('Adapter not enabled'),
          RequirementSeverity::Warning,
          $this->t('@manager is installed, but the GPC adapter for it is not, so its services ignore the signal. Enable the %adapter module.', [
            '@manager' => $this->moduleList->getName($consent_module),
            '%adapter' => $adapter_module,
          ]),
        );
      }
    }

    $adapters = $this->adapterManager->getAdapters();
    foreach ($adapters as $adapter) {
      array_push($items, ...$adapter->checkStatus());
    }
    // Consent Mode with no type to deny pushes an empty denial: it changes
    // nothing a Google tag reads.
    $consent_types = array_values(array_map('strval', (array) $config->get('consent_mode.types')));
    $consent_mode = $config->get('consent_mode.enabled') && $consent_types !== [];
    if ($adapters === [] && !$consent_mode) {
      $items[] = new StatusItem(
        'nothing_enforced',
        $this->t('Global Privacy Control: enforcement'),
        $this->t('Nothing enforced'),
        RequirementSeverity::Error,
        $this->t('No consent manager adapter is enabled and Google Consent Mode denies nothing, so the signal is detected but changes nothing. Enable an adapter, or Consent Mode with the types to deny.'),
      );
    }

    if ($consent_mode) {
      $items[] = new StatusItem('consent_mode', $this->t('Global Privacy Control: Google Consent Mode'), $this->t('Denies @types', ['@types' => implode(', ', $consent_types)]), RequirementSeverity::OK);
    }
    elseif ($config->get('consent_mode.enabled')) {
      $items[] = new StatusItem('consent_mode', $this->t('Global Privacy Control: Google Consent Mode'), $this->t('Denies nothing'), RequirementSeverity::Warning, $this->t('Google Consent Mode is switched on with no consent type to deny, so Google tags are told nothing. Choose the types in the <a href=":url">Global Privacy Control settings</a>.', [':url' => $settings_url]));
    }
    else {
      $items[] = new StatusItem('consent_mode', $this->t('Global Privacy Control: Google Consent Mode'), $this->t('Off'), RequirementSeverity::Info);
    }

    $items[] = $this->checkNotice();

    if ($config->get('account.enabled')) {
      $items[] = new StatusItem(
        'account',
        $this->t('Global Privacy Control: accounts'),
        $this->formatPlural($this->accountOptOut->count(), '1 account opted out', '@count accounts opted out'),
        RequirementSeverity::OK,
      );
    }
    else {
      $items[] = new StatusItem(
        'account',
        $this->t('Global Privacy Control: accounts'),
        $this->t('Not recorded'),
        RequirementSeverity::Info,
        $this->t("Signed-in visitors' opt-outs apply only to the browser that sends the signal. California treats the signal as an opt-out for a known consumer as well (11 CCR § 7025(c)(1))."),
      );
    }

    if ($config->get('well_known.enabled') && base_path() !== '/') {
      // The GPC specification puts the resource at /.well-known/gpc.json
      // relative to the origin; a user agent never looks below a subdirectory.
      // The specification allows a redirect, which only the web server at the
      // origin's root can send.
      $url = base_path() . '.well-known/gpc.json';
      $items[] = new StatusItem(
        'well_known',
        $this->t('Global Privacy Control: well-known resource'),
        $this->t('Served in a subdirectory'),
        RequirementSeverity::Warning,
        $this->t('This site is installed in a subdirectory, so it serves the resource at @url, but user agents look for it only at /.well-known/gpc.json at the root of the domain. Have the web server at the root serve or redirect /.well-known/gpc.json to <a href=":url">@url</a>.', [
          ':url' => $url,
          '@url' => $url,
        ]),
      );
    }
    elseif ($config->get('well_known.enabled')) {
      $url = Url::fromRoute('global_privacy_control.well_known')->toString();
      $last_update = (string) $config->get('well_known.last_update');
      $items[] = new StatusItem(
        'well_known',
        $this->t('Global Privacy Control: well-known resource'),
        $last_update !== '' ? $this->t('Served, last updated @date', ['@date' => $last_update]) : $this->t('Served'),
        RequirementSeverity::OK,
        $this->t('Served at <a href=":url">@url</a>.', [':url' => $url, '@url' => $url]),
      );
    }
    else {
      $items[] = new StatusItem('well_known', $this->t('Global Privacy Control: well-known resource'), $this->t('Not served'), RequirementSeverity::Info);
    }

    return $items;
  }

  /**
   * Checks that the status notice can appear.
   */
  protected function checkNotice(): StatusItem {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $title = $this->t('Global Privacy Control: status notice');
    if (!$config->get('notice.enabled')) {
      return new StatusItem('notice', $title, $this->t('Off'), RequirementSeverity::Warning, $this->t('California requires a business to display whether it processed the opt-out preference signal (11 CCR § 7025(c)(6)).'));
    }
    if ($config->get('notice.placement') !== 'block') {
      return new StatusItem('notice', $title, $this->t('Shown at the bottom of every page'), RequirementSeverity::OK);
    }
    $placed = [];
    if ($this->moduleHandler->moduleExists('block')) {
      $theme = (string) $this->configFactory->get('system.theme')->get('default');
      $placed = $this->entityTypeManager->getStorage('block')->loadByProperties([
        'plugin' => 'global_privacy_control_status',
        'theme' => $theme,
        'status' => TRUE,
      ]);
    }
    if ($placed === []) {
      return new StatusItem('notice', $title, $this->t('Block not placed'), RequirementSeverity::Warning, $this->t('The notice is set to appear in the "Global Privacy Control status" block, but no enabled instance of that block is placed in the default theme.'));
    }
    return new StatusItem('notice', $title, $this->t('Shown in the status block'), RequirementSeverity::OK);
  }

  /**
   * Whether any finding is an error.
   *
   * @param list<\Drupal\global_privacy_control\Status\StatusItem> $items
   *   Findings.
   */
  public static function hasErrors(array $items): bool {
    foreach ($items as $item) {
      if ($item->severity === RequirementSeverity::Error) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
