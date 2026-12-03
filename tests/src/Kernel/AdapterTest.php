<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\eu_cookie_compliance\Entity\CookieCategory;
use Drupal\global_privacy_control\ClientSettings;
use Drupal\global_privacy_control\GpcAdapterBase;
use Drupal\global_privacy_control\GpcAdapterInterface;
use Drupal\global_privacy_control\GpcAdapterManager;
use Drupal\global_privacy_control\Status\StatusChecker;
use Drupal\global_privacy_control_cookies\Plugin\GpcAdapter\CookiesAdapter;
use Drupal\global_privacy_control_eu_cookie_compliance\Plugin\GpcAdapter\EuCookieComplianceAdapter;
use Drupal\global_privacy_control_klaro\Plugin\GpcAdapter\KlaroAdapter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\global_privacy_control\Traits\ConsentManagerTrait;
use Drupal\klaro\Entity\KlaroApp;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the three adapters against their consent managers' real config.
 */
#[CoversClass(GpcAdapterBase::class)]
#[CoversClass(GpcAdapterManager::class)]
#[CoversClass(KlaroAdapter::class)]
#[CoversClass(EuCookieComplianceAdapter::class)]
#[CoversClass(CookiesAdapter::class)]
#[CoversClass(StatusChecker::class)]
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class AdapterTest extends KernelTestBase {

  use ConsentManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'block', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'global_privacy_control']);
  }

  /**
   * Installs modules the way a site does, running their install hooks.
   *
   * @param list<string> $modules
   *   Module names.
   */
  protected function enable(array $modules): void {
    \Drupal::service('module_installer')->install($modules);
  }

  /**
   * Returns one adapter.
   *
   * @param string $id
   *   The adapter ID.
   */
  protected function adapter(string $id): GpcAdapterInterface {
    $adapter = \Drupal::service('plugin.manager.global_privacy_control.adapter')->createInstance($id);
    $this->assertInstanceOf(GpcAdapterInterface::class, $adapter);
    return $adapter;
  }

  /**
   * Returns the findings, keyed by ID.
   *
   * @param list<\Drupal\global_privacy_control\Status\StatusItem> $items
   *   Findings.
   *
   * @return array<string, \Drupal\global_privacy_control\Status\StatusItem>
   *   Findings keyed by ID.
   */
  protected function byId(array $items): array {
    $keyed = [];
    foreach ($items as $item) {
      $keyed[$item->id] = $item;
    }
    return $keyed;
  }

  /**
   * Returns the adapters whose consent managers can be installed here.
   *
   * @return array<string, string>
   *   Adapter module names keyed by consent manager module name.
   */
  protected function available(): array {
    return array_filter(
      StatusChecker::KNOWN_ADAPTERS,
      fn (string $adapter, string $manager): bool => static::consentManagerUnavailable($manager) === NULL,
      ARRAY_FILTER_USE_BOTH,
    );
  }

  /**
   * Tests discovery follows the installed consent managers.
   */
  public function testDiscovery(): void {
    $manager = \Drupal::service('plugin.manager.global_privacy_control.adapter');
    $this->assertSame([], $manager->getDefinitions());
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    $manager = \Drupal::service('plugin.manager.global_privacy_control.adapter');
    $this->assertSame(['klaro'], array_keys($manager->getDefinitions()));
    $this->assertSame('global_privacy_control_klaro.settings', $this->adapter('klaro')->getConfigName());

    // An adapter whose consent manager is missing is not discovered, even
    // when the adapter's own code is present.
    $this->assertArrayNotHasKey('cookies', $manager->getDefinitions());
    if (static::consentManagerUnavailable('cookies') === NULL) {
      $this->enable(['cookies', 'global_privacy_control_cookies']);
      $manager = \Drupal::service('plugin.manager.global_privacy_control.adapter');
      $this->assertSame(['klaro', 'cookies'], array_keys($manager->getDefinitions()));
    }
  }

  /**
   * Tests the Klaro adapter.
   */
  public function testKlaro(): void {
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    $this->createApp('acme_ads', 'Acme Ads', TRUE, 'advertising', -10);
    $this->createApp('northwind_stats', 'Northwind Stats', FALSE, 'analytics', -9);
    $adapter = $this->adapter('klaro');

    $options = $adapter->getServiceOptions();
    $this->assertSame('Acme Ads', $options['acme_ads']);
    $this->assertSame('Northwind Stats (disabled in Klaro)', $options['northwind_stats']);
    $this->assertArrayHasKey('advertising', $adapter->getGroupOptions());
    $this->assertSame('Purposes', (string) $adapter->getGroupLabel());

    // The shipped default selects the advertising purpose, which includes the
    // advertising services Klaro itself ships.
    $blocked = $adapter->getBlockedIds();
    $this->assertSame('acme_ads', $blocked[0]);
    $this->assertNotContains('northwind_stats', $blocked);
    foreach ($blocked as $id) {
      $this->assertContains('advertising', $this->loadApp($id)->purposes());
    }

    $this->config('global_privacy_control_klaro.settings')
      ->set('services', ['northwind_stats', 'deleted_app'])
      ->set('groups', [])
      ->set('allow_explicit_opt_in', TRUE)
      ->save();
    $this->assertSame(['blocked' => ['northwind_stats'], 'allowExplicitOptIn' => TRUE], $adapter->getClientSettings());
    $tags = $adapter->getCacheableMetadata()->getCacheTags();
    $this->assertContains('config:klaro_app_list', $tags);
    $this->assertContains('config:global_privacy_control_klaro.settings', $tags);

    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Warning, $findings['adapter_klaro_unknown']->severity);
    $this->assertStringContainsString('deleted_app', (string) $findings['adapter_klaro_unknown']->description);

    // A service Klaro never blocks is an error; a required one a warning.
    $this->config('global_privacy_control_klaro.settings')->set('services', ['acme_ads'])->save();
    $app = $this->loadApp('acme_ads');
    $app->setRequired(TRUE);
    $app->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Warning, $findings['adapter_klaro_required']->severity);
    $app->setOptOut(TRUE);
    $app->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_klaro_never_blocked']->severity);
    $this->assertArrayNotHasKey('adapter_klaro_required', $findings);

    // Klaro attaches nothing and blocks nothing while no enabled service needs
    // consent (klaro_page_attachments() and klaro_js_alter() check
    // consentManagementRequired()), so a required service then runs for GPC
    // visitors: that is an error, not "switched off for GPC visitors".
    $app->setOptOut(FALSE);
    $app->save();
    foreach (KlaroApp::loadMultiple() as $other) {
      if ($other->id() !== 'acme_ads' && $other->status() && !$other->isRequired()) {
        $other->disable()->save();
      }
    }
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_klaro_inactive']->severity);
    $this->assertStringContainsString('Acme Ads', (string) $findings['adapter_klaro_inactive']->description);
    $this->assertArrayNotHasKey('adapter_klaro_required', $findings, 'A required service is not switched off when Klaro is not active.');
    // Klaro's "block unknown resources" adds a service that needs consent.
    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertArrayNotHasKey('adapter_klaro_inactive', $findings);
    $this->assertSame(RequirementSeverity::Warning, $findings['adapter_klaro_required']->severity);
    $this->config('klaro.settings')->set('block_unknown', FALSE)->save();
    $app->setRequired(FALSE);
    $app->save();
    $this->assertArrayNotHasKey('adapter_klaro_inactive', $this->byId($adapter->checkStatus()));

    // Klaro does nothing for a role without "use klaro", which Klaro grants
    // to no one when it is installed, nor on its "disable" URLs: there the
    // selected services run for everyone, GPC visitors included.
    $this->installConfig(['user']);
    $finding = $this->byId($adapter->checkStatus())['adapter_klaro_permission'];
    $this->assertSame(RequirementSeverity::Error, $finding->severity);
    $this->assertStringContainsString('Anonymous user, Authenticated user', (string) $finding->description);
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $role_id) {
      $role = Role::load($role_id);
      $this->assertInstanceOf(Role::class, $role);
      $role->grantPermission('use klaro')->save();
    }
    $this->assertArrayNotHasKey('adapter_klaro_permission', $this->byId($adapter->checkStatus()));
    $role = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertInstanceOf(Role::class, $role);
    $role->revokePermission('use klaro')->save();
    $description = (string) $this->byId($adapter->checkStatus())['adapter_klaro_permission']->description;
    $this->assertStringContainsString('Anonymous user', $description);
    $this->assertStringNotContainsString('Authenticated user', $description);
    $role->grantPermission('use klaro')->save();
    $this->assertArrayNotHasKey('adapter_klaro_permission', $this->byId($adapter->checkStatus()));
    $this->assertArrayNotHasKey('adapter_klaro_disabled_urls', $this->byId($adapter->checkStatus()));
    $this->config('klaro.settings')->set('disable_urls', ['^/promo/'])->save();
    $finding = $this->byId($adapter->checkStatus())['adapter_klaro_disabled_urls'];
    $this->assertSame(RequirementSeverity::Warning, $finding->severity);
    $this->assertStringContainsString('^/promo/', (string) $finding->description);
    $this->config('klaro.settings')->set('disable_urls', [])->save();

    // Nothing selected is an error: the site would claim to honor requests
    // while keeping nothing off.
    $this->config('global_privacy_control_klaro.settings')->set('services', [])->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_klaro_empty']->severity);

    // Ordered before Klaro's own script.
    $library = \Drupal::service('library.discovery')->getLibraryByName('klaro', 'klaro');
    $this->assertIsArray($library);
    $this->assertContains('global_privacy_control_klaro/adapter', $library['dependencies']);
  }

  /**
   * Tests Klaro's "block unknown resources" service.
   *
   * With block_unknown on, Klaro adds a service of its own, unknown_app, in
   * its "External content" purpose (KlaroHelper::getApps()), and holds back
   * every external script and iframe it cannot match to another service
   * until the visitor consents to it. Selecting that purpose must keep it off
   * for GPC visitors, as it does every other service in a selected purpose.
   */
  public function testKlaroUnknownResources(): void {
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    $this->config('global_privacy_control_klaro.settings')->set('groups', ['external_content'])->set('services', [])->save();
    $adapter = $this->adapter('klaro');
    $this->assertNotContains('unknown_app', $adapter->getBlockedIds(), 'Klaro holds nothing back as unknown while block_unknown is off.');
    $this->assertArrayNotHasKey('unknown_app', $adapter->getServiceOptions());

    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();
    $klaro_services = array_keys(\Drupal::service('klaro.helper')->getApps());
    $this->assertContains('unknown_app', $klaro_services, 'Klaro offers the unknown resources as a service.');
    $this->assertContains('unknown_app', $adapter->getBlockedIds(), 'The selected purpose covers the unknown resources.');
    $this->assertSame('Unknown services', $adapter->getServiceOptions()['unknown_app'], 'It can be selected on its own.');
    $this->config('global_privacy_control_klaro.settings')->set('groups', [])->set('services', ['unknown_app'])->save();
    $this->assertSame(['unknown_app'], $adapter->getBlockedIds());
    $this->assertArrayNotHasKey('adapter_klaro_unknown', $this->byId($adapter->checkStatus()), 'It is not a missing selection.');
    // The browser settings follow block_unknown.
    $this->assertContains('config:klaro.settings', $adapter->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Tests that switching off Klaro's automatic script handling is reported.
   *
   * Klaro's klaro_js_alter() and klaro_page_attachments_alter() hold back
   * the scripts of a service only while "Process js_alter" and "Process
   * page_attachments" are on. Without them, a script that a library or the
   * page head attaches runs for every visitor, GPC visitors included.
   */
  public function testKlaroAutomaticAttribution(): void {
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    $this->installConfig(['user']);
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $role_id) {
      Role::load($role_id)?->grantPermission('use klaro')->save();
    }
    $this->createApp('acme_ads', 'Acme Ads', TRUE, 'advertising', -10);
    $adapter = $this->adapter('klaro');
    $this->assertArrayNotHasKey('adapter_klaro_attribution', $this->byId($adapter->checkStatus()));

    $this->config('klaro.settings')->set('auto_decorate_js_alter', FALSE)->save();
    $finding = $this->byId($adapter->checkStatus())['adapter_klaro_attribution'] ?? NULL;
    $this->assertNotNull($finding, 'Klaro no longer holding back library scripts is reported.');
    $this->assertSame(RequirementSeverity::Warning, $finding->severity);
    $this->assertStringContainsString('Acme Ads', (string) $finding->description);

    $this->config('klaro.settings')->set('auto_decorate_js_alter', TRUE)->set('auto_decorate_page_attachments', FALSE)->save();
    $this->assertArrayHasKey('adapter_klaro_attribution', $this->byId($adapter->checkStatus()));
  }

  /**
   * Tests the EU Cookie Compliance adapter.
   */
  public function testEuCookieCompliance(): void {
    static::skipWithoutConsentManager('eu_cookie_compliance');
    $this->enable(['eu_cookie_compliance', 'global_privacy_control_eu_cookie_compliance']);
    $categories = [
      'marketing' => ['Marketing', 'unchecked', 1],
      'essential' => ['Essential', 'required', 0],
    ];
    foreach ($categories as $id => [$label, $state, $weight]) {
      CookieCategory::create([
        'id' => $id,
        'label' => $label,
        'checkbox_default_state' => $state,
        'weight' => $weight,
      ])->save();
    }
    $adapter = $this->adapter('eu_cookie_compliance');

    $this->assertSame(['essential', 'marketing', EuCookieComplianceAdapter::UNCATEGORIZED], array_keys($adapter->getServiceOptions()));
    $this->assertSame([], $adapter->getGroupOptions());
    $this->assertSame('Cookie categories', (string) $adapter->getServiceLabel());
    $this->assertSame([], $adapter->getBlockedIds(), 'Nothing is selected by default: category IDs are site-specific.');
    $this->assertSame(RequirementSeverity::Error, $this->byId($adapter->checkStatus())['adapter_eu_cookie_compliance_empty']->severity);

    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', ['marketing', 'essential'])->save();
    $this->config('eu_cookie_compliance.settings')->set('method', 'categories')->set('disabled_javascripts', '')->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Warning, $findings['adapter_eu_cookie_compliance_scripts']->severity);
    $this->assertSame(RequirementSeverity::Warning, $findings['adapter_eu_cookie_compliance_required']->severity);
    $this->assertArrayNotHasKey('adapter_eu_cookie_compliance_method', $findings);

    // The parser follows EU Cookie Compliance's rules, URLs included.
    $this->config('eu_cookie_compliance.settings')
      ->set('disabled_javascripts', "marketing:modules/acme/ads.js\r\nhttps://cdn.example.test/tag.js\r\n\r\nmarketing:https://cdn.example.test/pixel.js")
      ->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertArrayNotHasKey('adapter_eu_cookie_compliance_scripts', $findings);
    $this->assertStringContainsString('essential', (string) $findings['adapter_eu_cookie_compliance_empty_categories']->description);

    // On a site in a subdirectory, what EU Cookie Compliance misreads is
    // reported: an error when a selected script is not held back.
    $this->assertArrayNotHasKey('adapter_eu_cookie_compliance_base_path', $findings, 'Nothing is misread at the web root.');
    $GLOBALS['base_path'] = '/web/';
    $finding = $this->byId($adapter->checkStatus())['adapter_eu_cookie_compliance_base_path'];
    $this->assertSame(RequirementSeverity::Error, $finding->severity);
    $this->assertSame('Selected scripts load anyway', (string) $finding->value);
    $description = (string) $finding->description;
    $this->assertStringContainsString('(/web/)', $description);
    $this->assertStringContainsString('including visitors who send the signal: modules/acme/ads.js.', $description);
    $this->assertStringContainsString('never loaded, even after consent: marketing.', $description);
    $this->assertStringNotContainsString('cdn.example.test', $description, 'Full URLs are held back and named correctly.');

    // Outside the selections it is a warning, and URLs alone are read right.
    $this->config('eu_cookie_compliance.settings')->set('disabled_javascripts', "analytics:modules/acme/stats.js")->save();
    $this->assertSame(RequirementSeverity::Warning, $this->byId($adapter->checkStatus())['adapter_eu_cookie_compliance_base_path']->severity);
    $this->config('eu_cookie_compliance.settings')->set('disabled_javascripts', "https://cdn.example.test/tag.js")->save();
    $this->assertArrayNotHasKey('adapter_eu_cookie_compliance_base_path', $this->byId($adapter->checkStatus()));
    $GLOBALS['base_path'] = '/';
    $this->config('eu_cookie_compliance.settings')
      ->set('disabled_javascripts', "marketing:modules/acme/ads.js\r\nhttps://cdn.example.test/tag.js\r\n\r\nmarketing:https://cdn.example.test/pixel.js")
      ->save();

    // Categories in a method that has none is an error.
    $this->config('eu_cookie_compliance.settings')->set('method', 'opt_in')->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_eu_cookie_compliance_method']->severity);
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', [EuCookieComplianceAdapter::UNCATEGORIZED])->save();
    $this->assertArrayNotHasKey('adapter_eu_cookie_compliance_method', $this->byId($adapter->checkStatus()));
  }

  /**
   * Tests the COOKiES adapter.
   */
  public function testCookies(): void {
    static::skipWithoutConsentManager('cookies');
    $this->enable(['cookies', 'global_privacy_control_cookies']);
    $storage = \Drupal::service('entity_type.manager')->getStorage('cookies_service');
    $services = [
      'acme_ads' => ['Acme Ads', 'marketing', TRUE],
      'northwind_stats' => ['Northwind Stats', 'performance', FALSE],
    ];
    foreach ($services as $id => [$label, $group, $consent]) {
      $storage->create([
        'id' => $id,
        'label' => $label,
        'group' => $group,
        'consentRequired' => $consent,
        'info' => ['value' => '', 'format' => 'plain_text'],
      ])->save();
    }
    $adapter = $this->adapter('cookies');

    $this->assertSame('Acme Ads (Marketing)', $adapter->getServiceOptions()['acme_ads']);
    $this->assertArrayHasKey('marketing', $adapter->getGroupOptions());
    $this->assertSame('Service groups', (string) $adapter->getGroupLabel());
    // Shipped default: the marketing group.
    $this->assertSame(['acme_ads'], $adapter->getBlockedIds());
    $this->assertSame([
      'blocked' => ['acme_ads'],
      'allowExplicitOptIn' => FALSE,
      'groupOf' => ['acme_ads' => 'marketing'],
      'openSettingsHash' => '#editCookieSettings',
    ], $adapter->getClientSettings());

    $findings = $this->byId($adapter->checkStatus());
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_cookies_widget']->severity);
    $this->assertArrayNotHasKey('adapter_cookies_always_on', $findings);

    $this->config('global_privacy_control_cookies.settings')->set('services', ['northwind_stats'])->save();
    $this->assertSame(RequirementSeverity::Warning, $this->byId($adapter->checkStatus())['adapter_cookies_always_on']->severity);

    // COOKiES knocks services out only where its block is visible
    // (CookiesKnockOutService checks the block's access), so a block shown on
    // some pages or to some roles leaves the services running everywhere else.
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    // Installing a theme rebuilds the container: fetch the adapter afresh.
    $adapter = $this->adapter('cookies');
    $block = Block::create([
      'id' => 'cookies_ui',
      'theme' => 'stark',
      'region' => 'content',
      'plugin' => 'cookies_ui_block',
      'settings' => ['label' => 'COOKiES', 'label_display' => FALSE, 'provider' => 'cookies'],
    ]);
    $block->save();
    $findings = $this->byId($adapter->checkStatus());
    $this->assertArrayNotHasKey('adapter_cookies_widget', $findings);
    $this->assertArrayNotHasKey('adapter_cookies_widget_visibility', $findings);
    $block->setVisibilityConfig('user_role', [
      'id' => 'user_role',
      'roles' => ['authenticated' => 'authenticated'],
      'negate' => FALSE,
      'context_mapping' => ['user' => '@user.current_user_context:current_user'],
    ]);
    $block->save();
    $this->assertSame(RequirementSeverity::Warning, $this->byId($adapter->checkStatus())['adapter_cookies_widget_visibility']->severity);

    $library = \Drupal::service('library.discovery')->getLibraryByName('cookies', 'cookiesjsr.conf');
    $this->assertIsArray($library);
    $this->assertContains('global_privacy_control_cookies/adapter', $library['dependencies']);
  }

  /**
   * Tests that the COOKiES widget check follows the block COOKiES uses.
   *
   * CookiesKnockOutService takes the first "COOKiES UI" block of the theme,
   * enabled or not, and decides on that block's access alone. Another block
   * that is enabled and shown everywhere does not make it hold anything back.
   */
  public function testCookiesWidgetBlockCookiesUses(): void {
    static::skipWithoutConsentManager('cookies');
    $this->enable(['cookies', 'global_privacy_control_cookies']);
    \Drupal::service('entity_type.manager')->getStorage('cookies_service')->create([
      'id' => 'acme_ads',
      'label' => 'Acme Ads',
      'group' => 'marketing',
      'consentRequired' => TRUE,
      'info' => ['value' => '', 'format' => 'plain_text'],
    ])->save();
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $place = static function (string $id, bool $status): Block {
      $block = Block::create([
        'id' => $id,
        'theme' => 'stark',
        'region' => 'content',
        'status' => $status,
        'plugin' => 'cookies_ui_block',
        'settings' => ['label' => 'COOKiES', 'label_display' => FALSE, 'provider' => 'cookies'],
      ]);
      $block->save();
      return $block;
    };
    // Whether COOKiES itself holds services back for this visitor, asked
    // afresh because its service keeps the first answer.
    $holds_back = static function (): bool {
      \Drupal::getContainer()->set('cookies.knock_out', NULL);
      // Where COOKiES is absent (Drupal 12 for now) the analyzer cannot see
      // the method; this test is skipped there.
      // @phpstan-ignore method.notFound
      return (bool) \Drupal::service('cookies.knock_out')->doKnockOut();
    };

    // A disabled block first, then an enabled one shown everywhere: COOKiES
    // looks at the first only, and holds back nothing at all, for anyone.
    $first = $place('acme_cookies_ui', FALSE);
    $place('northwind_cookies_ui', TRUE);
    $this->assertFalse($holds_back(), 'COOKiES decides on the disabled block.');
    $findings = $this->cookiesWidgetFindings();
    $this->assertArrayHasKey('adapter_cookies_widget', $findings, 'A disabled first block is reported.');
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_cookies_widget']->severity);
    $this->assertStringContainsString('acme_cookies_ui', (string) $findings['adapter_cookies_widget']->description);

    // The first block enabled but shown only to signed-in users: anonymous
    // visitors get every service, whatever the second block shows.
    $first->setStatus(TRUE);
    $first->setVisibilityConfig('user_role', [
      'id' => 'user_role',
      'roles' => ['authenticated' => 'authenticated'],
      'negate' => FALSE,
      'context_mapping' => ['user' => '@user.current_user_context:current_user'],
    ]);
    $first->save();
    $this->assertFalse($holds_back(), 'COOKiES holds nothing back for an anonymous visitor.');
    $findings = $this->cookiesWidgetFindings();
    $this->assertArrayHasKey('adapter_cookies_widget_visibility', $findings, 'The conditions of the block COOKiES uses are reported.');
    $this->assertArrayNotHasKey('adapter_cookies_widget', $findings);

    // Only the block shown everywhere: COOKiES holds back, and the report is
    // quiet.
    $first->delete();
    $this->assertTrue($holds_back());
    $this->assertSame([], $this->cookiesWidgetFindings());

    // No block at all: COOKiES holds back nothing, which is an error, as
    // "Klaro is not active" is.
    Block::load('northwind_cookies_ui')?->delete();
    $this->assertFalse($holds_back());
    $findings = $this->cookiesWidgetFindings();
    $this->assertArrayHasKey('adapter_cookies_widget', $findings);
    $this->assertSame(RequirementSeverity::Error, $findings['adapter_cookies_widget']->severity);
  }

  /**
   * Returns the findings about the COOKiES widget block, read afresh.
   *
   * @return array<string, \Drupal\global_privacy_control\Status\StatusItem>
   *   Findings keyed by ID.
   *
   * @phpstan-impure
   */
  protected function cookiesWidgetFindings(): array {
    return array_intersect_key(
      $this->byId($this->adapter('cookies')->checkStatus()),
      array_flip(['adapter_cookies_widget', 'adapter_cookies_widget_visibility']),
    );
  }

  /**
   * Tests the module-wide checks.
   */
  public function testStatusChecker(): void {
    $findings = $this->byId($this->check());
    $this->assertSame(RequirementSeverity::OK, $findings['enabled']->severity);
    $this->assertSame(RequirementSeverity::OK, $findings['consent_mode']->severity);
    // The public statements ship off, until the site has made its choices.
    $this->assertSame(RequirementSeverity::Warning, $findings['notice']->severity);
    $this->assertSame(RequirementSeverity::Info, $findings['well_known']->severity);
    $this->assertArrayNotHasKey('nothing_enforced', $findings);
    $this->assertFalse(StatusChecker::hasErrors($this->check()));
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->save();
    $this->assertSame(RequirementSeverity::OK, $this->byId($this->check())['notice']->severity);

    // The GPC specification puts the support resource at /.well-known/gpc.json
    // of the origin. A site in a subdirectory serves it below that, where no
    // user agent looks, so it is not reported as served.
    $this->config('global_privacy_control.settings')->set('well_known.enabled', TRUE)->save();
    $this->assertSame(RequirementSeverity::OK, $this->byId($this->check())['well_known']->severity);
    $GLOBALS['base_path'] = '/web/';
    $finding = $this->byId($this->check())['well_known'];
    $this->assertSame(RequirementSeverity::Warning, $finding->severity);
    $this->assertStringContainsString('/web/.well-known/gpc.json', (string) $finding->description);
    $GLOBALS['base_path'] = '/';
    $this->config('global_privacy_control.settings')->set('well_known.enabled', FALSE)->save();

    // A consent manager without its adapter.
    $this->enable(['klaro']);
    $findings = $this->byId($this->check());
    $this->assertSame(RequirementSeverity::Warning, $findings['missing_global_privacy_control_klaro']->severity);

    // Nothing that would enforce the signal fails the check.
    $this->config('global_privacy_control.settings')->set('consent_mode.enabled', FALSE)->save();
    $this->assertSame(RequirementSeverity::Error, $this->byId($this->check())['nothing_enforced']->severity);
    $this->assertTrue(StatusChecker::hasErrors($this->check()));

    // A notice set to a block that is not placed.
    $this->config('global_privacy_control.settings')->set('notice.placement', 'block')->save();
    $this->assertSame(RequirementSeverity::Warning, $this->byId($this->check())['notice']->severity);
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->placeBlock();
    $this->assertSame(RequirementSeverity::OK, $this->byId($this->check())['notice']->severity);

    // Consent Mode with every type unchecked denies nothing: it is neither
    // "OK" nor something that enforces the signal.
    $this->config('global_privacy_control.settings')->set('consent_mode.enabled', TRUE)->set('consent_mode.types', [])->save();
    $findings = $this->byId($this->check());
    $this->assertNotSame(RequirementSeverity::OK, $findings['consent_mode']->severity, 'Consent Mode that denies no type is not reported as working.');
    $this->assertSame(RequirementSeverity::Error, $findings['nothing_enforced']->severity);
    $this->config('global_privacy_control.settings')->set('consent_mode.types', ['ad_storage'])->save();
    $this->assertSame(RequirementSeverity::OK, $this->byId($this->check())['consent_mode']->severity);

    // Switched off, it says so and nothing else.
    $this->config('global_privacy_control.settings')->set('enabled', FALSE)->save();
    $items = $this->check();
    $this->assertCount(1, $items);
    $this->assertSame('enabled', $items[0]->id);
    $this->assertSame(RequirementSeverity::Warning, $items[0]->severity);

    // And the requirements hook reports the same findings.
    $requirements = \Drupal::service('module_handler')->invokeAll('runtime_requirements');
    $this->assertArrayHasKey('global_privacy_control_enabled', $requirements);
  }

  /**
   * Tests the browser settings with every adapter installed.
   */
  public function testClientSettingsWithAdapters(): void {
    $available = $this->available();
    $modules = [];
    foreach ($available as $manager => $adapter) {
      $modules[] = $manager;
      $modules[] = $adapter;
    }
    $this->enable($modules);
    $built = \Drupal::service(ClientSettings::class)->build();
    $this->assertSame(array_keys($available), array_keys($built['settings']['adapters']));
    $tags_by_manager = [
      'klaro' => ['config:klaro_app_list'],
      'eu_cookie_compliance' => ['config:cookie_category_list'],
      'cookies' => ['config:cookies_service_list', 'config:global_privacy_control_cookies.settings'],
    ];
    $expected_tags = array_merge(...array_values(array_intersect_key($tags_by_manager, $available)));
    foreach ($expected_tags as $tag) {
      $this->assertContains($tag, $built['cacheability']->getCacheTags());
    }
  }

  /**
   * Tests that uninstalling an adapter removes its settings.
   */
  public function testAdapterUninstall(): void {
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    $this->assertFalse($this->config('global_privacy_control_klaro.settings')->isNew());
    \Drupal::service('module_installer')->uninstall(['global_privacy_control_klaro']);
    $this->assertTrue($this->config('global_privacy_control_klaro.settings')->isNew());
    $this->assertSame([], \Drupal::service('plugin.manager.global_privacy_control.adapter')->getDefinitions());
  }

  /**
   * Creates a Klaro service.
   *
   * @param string $id
   *   The service ID.
   * @param string $label
   *   The label.
   * @param bool $status
   *   Whether it is enabled.
   * @param string $purpose
   *   Its one purpose.
   * @param int $weight
   *   Its weight.
   */
  protected function createApp(string $id, string $label, bool $status, string $purpose, int $weight): void {
    KlaroApp::create([
      'id' => $id,
      'label' => $label,
      'status' => $status,
      'purposes' => [$purpose],
      'weight' => $weight,
    ])->save();
  }

  /**
   * Loads a Klaro service that must exist.
   *
   * @param string $id
   *   The service ID.
   */
  protected function loadApp(string $id): KlaroApp {
    $app = KlaroApp::load($id);
    $this->assertInstanceOf(KlaroApp::class, $app);
    return $app;
  }

  /**
   * Runs the checks with the current container's services.
   *
   * Installing modules or themes rebuilds the container, so the checker is
   * fetched afresh each time rather than kept.
   *
   * @return list<\Drupal\global_privacy_control\Status\StatusItem>
   *   Findings.
   */
  protected function check(): array {
    return \Drupal::service(StatusChecker::class)->check();
  }

  /**
   * Places the status block in the default theme.
   */
  protected function placeBlock(): void {
    \Drupal::service('entity_type.manager')->getStorage('block')->create([
      'id' => 'gpc_status',
      'theme' => 'stark',
      'region' => 'content',
      'plugin' => 'global_privacy_control_status',
      'settings' => ['label' => 'GPC', 'label_display' => FALSE, 'provider' => 'global_privacy_control'],
    ])->save();
  }

}
