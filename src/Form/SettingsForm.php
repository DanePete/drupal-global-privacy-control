<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\global_privacy_control\GpcAdapterManager;
use Drupal\global_privacy_control\Status\StatusChecker;

/**
 * Configures how the site honors the Global Privacy Control signal.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * Google Consent Mode v2 consent types the module can deny.
   */
  public const CONSENT_TYPES = ['ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage'];

  /**
   * Constructs the form.
   *
   * Services are protected and not readonly: a cached form is serialized and
   * restored, which readonly or private properties do not survive.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typedConfigManager
   *   The typed config manager.
   * @param \Drupal\global_privacy_control\GpcAdapterManager $adapterManager
   *   The adapter plugin manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected GpcAdapterManager $adapterManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleList,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'global_privacy_control_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The module's settings and every installed adapter's settings.
   */
  protected function getEditableConfigNames(): array {
    $names = ['global_privacy_control.settings'];
    foreach ($this->adapterManager->getAdapters() as $adapter) {
      $names[] = $adapter->getConfigName();
    }
    return $names;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Honor the Global Privacy Control signal'),
      '#description' => $this->t('When a browser sends the signal, treat it as a request to opt out of the sale and sharing of personal information and of targeted advertising.'),
      '#config_target' => 'global_privacy_control.settings:enabled',
    ];

    $this->buildAdapters($form);
    $this->buildConsentMode($form);
    $this->buildNotice($form);

    $form['account'] = [
      '#type' => 'details',
      '#title' => $this->t('Signed-in visitors'),
      '#open' => TRUE,
    ];
    $form['account']['account_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Record the opt-out on the user account'),
      '#description' => $this->t("When a signed-in visitor's browser sends the signal, record the opt-out on their account so that it also applies on their other devices. California treats the signal as an opt-out for a consumer the business knows (11 CCR § 7025(c)(1) and (c)(5)). People see the record on their account edit form."),
      '#config_target' => 'global_privacy_control.settings:account.enabled',
    ];

    $form['well_known'] = [
      '#type' => 'details',
      '#title' => $this->t('Well-known resource'),
      '#open' => TRUE,
    ];
    $form['well_known']['well_known_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Serve @path', ['@path' => '/.well-known/gpc.json']),
      '#description' => $this->t('Tells user agents that this site intends to honor GPC requests, as the GPC specification defines. Switch it on once the services above are chosen: it is a public statement.'),
      '#config_target' => 'global_privacy_control.settings:well_known.enabled',
    ];
    $form['well_known']['well_known_last_update'] = [
      '#type' => 'date',
      '#title' => $this->t('Last updated'),
      '#description' => $this->t('The date this statement of support was made, published as "lastUpdate". Change it when your GPC practices change.'),
      '#config_target' => new ConfigTarget(
        'global_privacy_control.settings',
        'well_known.last_update',
        [static::class, 'dateFromConfig'],
        [static::class, 'dateToConfig'],
      ),
      '#states' => [
        'visible' => [':input[name="well_known_enabled"]' => ['checked' => TRUE]],
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Adds one section per installed consent manager adapter.
   *
   * @param array<string, mixed> $form
   *   The form.
   */
  protected function buildAdapters(array &$form): void {
    $form['adapters'] = [
      '#type' => 'details',
      '#title' => $this->t('Consent managers'),
      '#description' => $this->t('Choose what counts as sale, sharing or targeted advertising. For a visitor who sends the signal, those stay off, including after "Accept all".'),
      '#open' => TRUE,
    ];

    $adapters = $this->adapterManager->getAdapters();
    foreach ($adapters as $id => $adapter) {
      $config_name = $adapter->getConfigName();
      $section = [
        '#type' => 'fieldset',
        '#title' => $adapter->label(),
      ];
      // Groupings first: one tick covers every service in them, including
      // services added later, which is what most sites want.
      $group_options = $adapter->getGroupOptions();
      if ($group_options !== []) {
        $section['groups'] = [
          '#type' => 'checkboxes',
          '#title' => $adapter->getGroupLabel(),
          '#description' => $this->t('Every service in a selected group stays off, including services added to it later.'),
          '#options' => $group_options,
          '#config_target' => static::listTarget($config_name, 'groups'),
          '#parents' => ['adapters', $id, 'groups'],
        ];
      }
      $service_options = $adapter->getServiceOptions();
      $selected_services = (array) $this->config($config_name)->get('services');
      // A consent manager can list dozens of services, most of them unused;
      // the list stays folded unless it is the only choice or holds one.
      $section['individual'] = [
        '#type' => 'details',
        '#title' => $group_options !== [] ? $this->t('Individual services') : $adapter->getServiceLabel(),
        '#open' => $group_options === [] || $selected_services !== [],
      ];
      $section['individual']['services'] = [
        '#type' => 'checkboxes',
        '#title' => $adapter->getServiceLabel(),
        '#title_display' => 'invisible',
        '#options' => $service_options,
        '#config_target' => static::listTarget($config_name, 'services'),
        '#parents' => ['adapters', $id, 'services'],
      ];
      if ($service_options === []) {
        $section['individual']['services']['#description'] = $this->t('@manager has no services configured yet.', ['@manager' => $adapter->label()]);
      }
      $section['allow_explicit_opt_in'] = [
        '#type' => 'radios',
        '#title' => $this->t('When a visitor who sends the signal tries to switch one of them on'),
        '#options' => [
          0 => $this->t('Keep it off'),
          1 => $this->t('Allow it after a notice that this overrides their signal'),
        ],
        '#description' => $this->t('"Accept all", and switches that enable everything at once, never switch them on. When allowed, only a click by the visitor on one service, purpose, category or group counts. California lets a business offer a way to consent after telling the consumer about the conflict (11 CCR § 7025(c)(3)).'),
        '#config_target' => new ConfigTarget(
          $config_name,
          'allow_explicit_opt_in',
          [static::class, 'intFromBool'],
          [static::class, 'boolFromInt'],
        ),
        '#parents' => ['adapters', $id, 'allow_explicit_opt_in'],
      ];
      $form['adapters'][$id] = $section;
    }

    $missing = [];
    foreach (StatusChecker::KNOWN_ADAPTERS as $consent_module => $adapter_module) {
      if ($this->moduleHandler->moduleExists($consent_module) && !$this->moduleHandler->moduleExists($adapter_module)) {
        $missing[] = $this->t('@manager is installed: enable %adapter to apply the signal to it.', [
          '@manager' => $this->moduleList->getName($consent_module),
          '%adapter' => $adapter_module,
        ]);
      }
    }
    if ($missing !== []) {
      $form['adapters']['missing'] = [
        '#theme' => 'item_list',
        '#items' => $missing,
        '#weight' => -10,
      ];
    }
    if ($adapters === [] && $missing === []) {
      $form['adapters']['none'] = [
        '#markup' => '<p>' . $this->t('No supported consent manager is installed. Install Klaro, EU Cookie Compliance or COOKiES with its adapter submodule, or rely on Google Consent Mode below.') . '</p>',
      ];
    }
  }

  /**
   * Adds the Google Consent Mode section.
   *
   * @param array<string, mixed> $form
   *   The form.
   */
  protected function buildConsentMode(array &$form): void {
    $form['consent_mode'] = [
      '#type' => 'details',
      '#title' => $this->t('Google Consent Mode'),
      '#open' => TRUE,
    ];
    $form['consent_mode']['consent_mode_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Deny Google Consent Mode advertising signals for visitors who send the signal'),
      '#description' => $this->t('Writes Consent Mode <code>default</code> and <code>update</code> commands from an early script in the page head, before any Google tag that loads after it, and rewrites any later command that grants these types. Only Google tags read Consent Mode; other tags in Tag Manager need their own condition (see the README).'),
      '#config_target' => 'global_privacy_control.settings:consent_mode.enabled',
    ];
    $visible = ['visible' => [':input[name="consent_mode_enabled"]' => ['checked' => TRUE]]];
    $form['consent_mode']['consent_mode_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Consent types to deny'),
      '#options' => array_combine(static::CONSENT_TYPES, static::CONSENT_TYPES),
      '#description' => $this->t('ad_storage, ad_user_data and ad_personalization cover advertising. Add analytics_storage only if your analytics sells or shares data.'),
      '#config_target' => static::listTarget('global_privacy_control.settings', 'consent_mode.types'),
      '#states' => $visible,
    ];
    $form['consent_mode']['consent_mode_ads_data_redaction'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Redact ad click identifiers'),
      '#description' => $this->t('Sets <code>ads_data_redaction</code>, so Google Ads and Floodlight tags drop click identifiers while ad_storage is denied.'),
      '#config_target' => 'global_privacy_control.settings:consent_mode.ads_data_redaction',
      '#states' => $visible,
    ];
    $form['consent_mode']['consent_mode_restricted_data_processing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Turn on restricted data processing'),
      '#description' => $this->t("Sets <code>restricted_data_processing</code>, Google's mode for US state privacy laws in which Google acts as a service provider."),
      '#config_target' => 'global_privacy_control.settings:consent_mode.restricted_data_processing',
      '#states' => $visible,
    ];
    $form['consent_mode']['consent_mode_data_layer'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Data layer name'),
      '#description' => $this->t('Change this only if your Google tag or Tag Manager container uses a renamed data layer.'),
      '#size' => 30,
      '#maxlength' => 64,
      '#config_target' => 'global_privacy_control.settings:consent_mode.data_layer',
      '#states' => $visible,
    ];
  }

  /**
   * Adds the status notice section.
   *
   * @param array<string, mixed> $form
   *   The form.
   */
  protected function buildNotice(array &$form): void {
    $form['notice'] = [
      '#type' => 'details',
      '#title' => $this->t('Status notice'),
      '#description' => $this->t('California requires a business to display whether it processed the signal (11 CCR § 7025(c)(6)). The notice appears only to visitors who are opted out, as text in the page, never as a pop-up. It is off until you switch it on, because it tells visitors their request was honored: choose the services above first.'),
      '#open' => TRUE,
    ];
    $form['notice']['notice_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the status notice'),
      '#config_target' => 'global_privacy_control.settings:notice.enabled',
    ];
    $visible = ['visible' => [':input[name="notice_enabled"]' => ['checked' => TRUE]]];
    $form['notice']['notice_placement'] = [
      '#type' => 'radios',
      '#title' => $this->t('Placement'),
      '#options' => [
        'page_bottom' => $this->t('At the bottom of every page'),
        'block' => $this->t('Only where the "Global Privacy Control status" block is placed'),
      ],
      '#config_target' => 'global_privacy_control.settings:notice.placement',
      '#states' => $visible,
    ];
    if ($this->moduleHandler->moduleExists('block')) {
      $form['notice']['notice_placement']['block']['#description'] = $this->t('Place it on the <a href=":url">block layout</a>.', [':url' => Url::fromRoute('block.admin_display')->toString()]);
    }
    $form['notice']['notice_honored_text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Text when the opt-out is honored'),
      '#maxlength' => 255,
      '#config_target' => 'global_privacy_control.settings:notice.honored_text',
      '#states' => $visible + ['required' => [':input[name="notice_enabled"]' => ['checked' => TRUE]]],
    ];
    $form['notice']['notice_partial_text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Text when the visitor has allowed some services anyway'),
      '#description' => $this->t('Shown instead when the visitor switched on a selected service after the notice, so the page still tells the truth about their choice.'),
      '#maxlength' => 255,
      '#config_target' => 'global_privacy_control.settings:notice.partial_text',
      '#states' => $visible,
    ];
    $form['notice']['notice_manage_text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Button text for opening the consent manager'),
      '#description' => $this->t('Shown only when a consent manager adapter can open its dialog. Leave empty for no button.'),
      '#maxlength' => 128,
      '#config_target' => 'global_privacy_control.settings:notice.manage_text',
      '#states' => $visible,
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('notice_enabled') && trim((string) $form_state->getValue('notice_honored_text')) === '') {
      $form_state->setErrorByName('notice_honored_text', $this->t('Enter the text shown when the opt-out is honored, or switch the notice off.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    $this->logger('global_privacy_control')->notice('Global Privacy Control settings updated.');
    // A site may sell or share nothing through a consent manager, so this is
    // allowed; the status report keeps flagging it.
    foreach ($this->adapterManager->getAdapters() as $adapter) {
      $config = $this->config($adapter->getConfigName());
      if ((array) $config->get('groups') === [] && (array) $config->get('services') === []) {
        $this->messenger()->addWarning($this->t('Nothing is selected for @manager, so GPC visitors can switch on any of its services like everyone else. Select what sells or shares personal information or serves targeted advertising.', ['@manager' => $adapter->label()]));
      }
    }
  }

  /**
   * Maps a checkboxes element to a stored list of IDs.
   *
   * Static callables rather than closures, so the form can be serialized.
   *
   * @param string $config_name
   *   The config object.
   * @param string $property_path
   *   The list's property path.
   */
  protected static function listTarget(string $config_name, string $property_path): ConfigTarget {
    return new ConfigTarget(
      $config_name,
      $property_path,
      [static::class, 'listFromConfig'],
      [static::class, 'listToConfig'],
    );
  }

  /**
   * Turns a stored list into the default value of a checkboxes element.
   *
   * @param mixed $value
   *   The stored list.
   *
   * @return list<string>
   *   The selected keys.
   */
  public static function listFromConfig(mixed $value): array {
    return array_values(array_map('strval', (array) $value));
  }

  /**
   * Turns a checkboxes element's value into a stored list.
   *
   * @param mixed $value
   *   The submitted value: option keys mapped to themselves or to 0.
   *
   * @return list<string>
   *   The selected keys.
   */
  public static function listToConfig(mixed $value): array {
    return array_map('strval', array_keys(array_filter((array) $value)));
  }

  /**
   * Offers today's date until a statement of support has been dated.
   *
   * @param mixed $value
   *   The stored date, or an empty string.
   */
  public static function dateFromConfig(mixed $value): string {
    $value = (string) $value;
    // Drupal sets PHP's time zone to the site's or the user's at bootstrap.
    return $value !== '' ? $value : date('Y-m-d', \Drupal::time()->getRequestTime());
  }

  /**
   * Stores the date only while the resource is served.
   *
   * The date says when the statement was made, so a date offered while the
   * resource was off must not be published when it is switched on later.
   *
   * @param mixed $value
   *   The submitted date.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function dateToConfig(mixed $value, FormStateInterface $form_state): string {
    return $form_state->getValue('well_known_enabled') ? (string) $value : '';
  }

  /**
   * Turns a stored boolean into a radios value.
   *
   * @param mixed $value
   *   The stored boolean.
   */
  public static function intFromBool(mixed $value): int {
    return $value ? 1 : 0;
  }

  /**
   * Turns a radios value into a stored boolean.
   *
   * @param mixed $value
   *   The submitted value.
   */
  public static function boolFromInt(mixed $value): bool {
    return (bool) $value;
  }

}
