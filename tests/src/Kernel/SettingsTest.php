<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Kernel;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\global_privacy_control\ClientSettings;
use Drupal\global_privacy_control\Status\StatusChecker;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installation, config validation, the browser settings and uninstall.
 */
#[CoversClass(ClientSettings::class)]
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class SettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    \Drupal::service('module_installer')->install(['global_privacy_control']);
  }

  /**
   * Tests that installing makes no public statement on the site's behalf.
   *
   * The notice tells visitors their request was honored and the well-known
   * resource tells user agents the site honors GPC. Neither may say so before
   * the site has chosen what to keep off.
   */
  public function testInstallMakesNoStatement(): void {
    $config = $this->config('global_privacy_control.settings');
    $this->assertTrue($config->get('enabled'));
    $this->assertFalse($config->get('notice.enabled'));
    $this->assertFalse($config->get('well_known.enabled'));
    $this->assertSame('', $config->get('well_known.last_update'));
  }

  /**
   * Tests the shipped configuration is valid against its own constraints.
   */
  public function testShippedConfigIsValid(): void {
    $typed = \Drupal::service('config.typed')->createFromNameAndData('global_privacy_control.settings', $this->config('global_privacy_control.settings')->getRawData());
    $messages = [];
    foreach ($typed->validate() as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
    }
    $this->assertSame([], $messages);
  }

  /**
   * Tests invalid values are refused by validation.
   *
   * @param string $key
   *   The config key to change.
   * @param mixed $value
   *   The invalid value.
   * @param string $path
   *   The property path the violation is expected on.
   */
  #[DataProvider('providerInvalid')]
  public function testInvalidValues(string $key, mixed $value, string $path): void {
    $data = $this->config('global_privacy_control.settings')->getRawData();
    NestedArray::setValue($data, explode('.', $key), $value);
    $violations = \Drupal::service('config.typed')->createFromNameAndData('global_privacy_control.settings', $data)->validate();
    $paths = [];
    foreach ($violations as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    $this->assertContains($path, $paths, implode(', ', $paths));
  }

  /**
   * Provides invalid values.
   *
   * @return array<string, array{string, mixed, string}>
   *   Cases.
   */
  public static function providerInvalid(): array {
    return [
      'data layer with code in it' => ['consent_mode.data_layer', 'dataLayer;alert(1)', 'consent_mode.data_layer'],
      'data layer starting with a digit' => ['consent_mode.data_layer', '1layer', 'consent_mode.data_layer'],
      'empty data layer' => ['consent_mode.data_layer', '', 'consent_mode.data_layer'],
      'unknown consent type' => ['consent_mode.types', ['ad_storage', 'functionality_storage'], 'consent_mode.types.1'],
      'unknown placement' => ['notice.placement', 'modal', 'notice.placement'],
      'date in another format' => ['well_known.last_update', '25/11/2026', 'well_known.last_update'],
      'impossible month' => ['well_known.last_update', '2026-13-01', 'well_known.last_update'],
      'notice text too long' => ['notice.honored_text', str_repeat('x', 256), 'notice.honored_text'],
    ];
  }

  /**
   * Tests the browser settings and what they depend on.
   */
  public function testClientSettings(): void {
    $built = \Drupal::service(ClientSettings::class)->build();
    $this->assertSame([
      'accountCookie' => 'gpc_account_opt_out',
      'consentMode' => [
        'dataLayer' => 'dataLayer',
        'types' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
        'adsDataRedaction' => TRUE,
        'restrictedDataProcessing' => TRUE,
      ],
      'adapters' => [],
    ], $built['settings']);
    $this->assertContains('config:global_privacy_control.settings', $built['cacheability']->getCacheTags());
    // Nothing per visitor: the page that carries this must cache for all.
    $this->assertSame([], array_diff($built['cacheability']->getCacheContexts(), ['languages:language_interface']));

    $this->config('global_privacy_control.settings')
      ->set('consent_mode.enabled', FALSE)
      ->set('account.enabled', FALSE)
      ->save();
    $settings = \Drupal::service(ClientSettings::class)->build()['settings'];
    $this->assertFalse($settings['consentMode']);
    $this->assertSame('', $settings['accountCookie']);
  }

  /**
   * Tests that nothing optional is required: no block, help or consent module.
   *
   * This site has only system and user installed besides the module.
   */
  public function testWithoutOptionalModules(): void {
    $module_handler = \Drupal::service('module_handler');
    foreach (['block', 'help', 'klaro', 'eu_cookie_compliance', 'cookies', 'page_cache', 'config_translation'] as $module) {
      $this->assertFalse($module_handler->moduleExists($module), "$module is not installed.");
    }
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->set('notice.placement', 'block')->save();
    $items = [];
    foreach (\Drupal::service(StatusChecker::class)->check() as $item) {
      $items[$item->id] = $item;
    }
    // Without the block module the block cannot be placed, and the report
    // says so rather than failing.
    $this->assertSame(RequirementSeverity::Warning, $items['notice']->severity);
    $this->assertSame('Block not placed', (string) $items['notice']->value);
    $this->assertSame([], \Drupal::service('plugin.manager.global_privacy_control.adapter')->getDefinitions());
    $this->assertSame([], \Drupal::service(ClientSettings::class)->build()['settings']['adapters']);
    $this->assertArrayHasKey('global_privacy_control_enabled', $module_handler->invokeAll('runtime_requirements'));
  }

  /**
   * Tests that uninstalling leaves nothing behind.
   */
  public function testUninstall(): void {
    \Drupal::service('user.data')->set('global_privacy_control', 5, 'opt_out', ['time' => 1, 'source' => 'signal']);
    \Drupal::service('user.data')->set('global_privacy_control', 6, 'opt_out_withdrawn', [
      'time' => 1,
      'source' => 'form',
      'withdrawn' => 2,
    ]);
    \Drupal::service('user.data')->set('other_module', 5, 'keep', ['kept' => TRUE]);
    \Drupal::service('module_installer')->uninstall(['global_privacy_control']);
    $this->assertTrue($this->config('global_privacy_control.settings')->isNew());
    $this->assertNull(\Drupal::service('user.data')->get('global_privacy_control', 5, 'opt_out'));
    $this->assertNull(\Drupal::service('user.data')->get('global_privacy_control', 6, 'opt_out_withdrawn'));
    $this->assertSame(['kept' => TRUE], \Drupal::service('user.data')->get('other_module', 5, 'keep'));
  }

}
