<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form: access, saving and validation.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class SettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The settings form path.
   */
  private const PATH = '/admin/config/system/global-privacy-control';

  /**
   * Tests who may open the form.
   */
  public function testAccess(): void {
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['administer global privacy control']));
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Honor the Global Privacy Control signal');
    $this->assertSession()->pageTextContains('No supported consent manager is installed');
  }

  /**
   * Tests that every section saves.
   */
  public function testSave(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer global privacy control']));
    $this->drupalGet(self::PATH);
    // The public statements start off, and the statement's date is offered
    // as today.
    $this->assertSession()->checkboxNotChecked('notice_enabled');
    $this->assertSession()->checkboxNotChecked('well_known_enabled');
    $timezone = (string) $this->config('system.date')->get('timezone.default');
    $today = array_unique(array_map(
      static fn (string $zone): string => (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d'),
      [$timezone, date_default_timezone_get(), 'UTC'],
    ));
    $this->assertContains($this->assertSession()->fieldExists('well_known_last_update')->getValue(), $today);

    // Saved while the resource is off, the offered date is not kept: it
    // would otherwise be published later as the date of a statement made
    // then.
    $this->submitForm([], 'Save configuration');
    $this->assertSame('', $this->config('global_privacy_control.settings')->get('well_known.last_update'));

    $this->submitForm([
      'notice_enabled' => TRUE,
      'well_known_enabled' => TRUE,
      'consent_mode_types[analytics_storage]' => TRUE,
      'consent_mode_types[ad_personalization]' => FALSE,
      'consent_mode_ads_data_redaction' => FALSE,
      'consent_mode_data_layer' => 'acmeLayer',
      'notice_placement' => 'block',
      'notice_honored_text' => 'We honored your opt-out',
      'notice_partial_text' => '',
      'account_enabled' => FALSE,
      'well_known_last_update' => '2026-10-01',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');

    $config = $this->config('global_privacy_control.settings');
    $this->assertSame(['ad_storage', 'ad_user_data', 'analytics_storage'], $config->get('consent_mode.types'));
    $this->assertFalse($config->get('consent_mode.ads_data_redaction'));
    $this->assertTrue($config->get('consent_mode.restricted_data_processing'));
    $this->assertSame('acmeLayer', $config->get('consent_mode.data_layer'));
    $this->assertSame('block', $config->get('notice.placement'));
    $this->assertSame('We honored your opt-out', $config->get('notice.honored_text'));
    $this->assertSame('', $config->get('notice.partial_text'));
    $this->assertFalse($config->get('account.enabled'));
    $this->assertSame('2026-10-01', $config->get('well_known.last_update'));
    $this->assertTrue($config->get('notice.enabled'));
    $this->assertTrue($config->get('well_known.enabled'));

    // The form shows what was saved.
    $this->drupalGet(self::PATH);
    $this->assertSession()->checkboxChecked('consent_mode_types[analytics_storage]');
    $this->assertSession()->checkboxNotChecked('consent_mode_types[ad_personalization]');
    $this->assertSession()->fieldValueEquals('notice_honored_text', 'We honored your opt-out');

    // Switching honoring off.
    $this->submitForm(['enabled' => FALSE], 'Save configuration');
    $this->assertFalse($this->config('global_privacy_control.settings')->get('enabled'));
  }

  /**
   * Tests that invalid input is refused with a message on the right field.
   */
  public function testValidation(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer global privacy control']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['consent_mode_data_layer' => 'dataLayer;alert(1)'], 'Save configuration');
    $this->assertSession()->pageTextContains('The data layer name must be a JavaScript identifier');
    $this->assertSame('dataLayer', $this->config('global_privacy_control.settings')->get('consent_mode.data_layer'));

    // The refused value stays in the field, so each later submit corrects it.
    $this->submitForm([
      'consent_mode_data_layer' => 'dataLayer',
      'notice_enabled' => TRUE,
      'notice_honored_text' => '  ',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('Enter the text shown when the opt-out is honored');
    $this->assertSession()->pageTextNotContains('The data layer name must be a JavaScript identifier');

    // An empty text is fine once the notice is off.
    $this->submitForm(['notice_enabled' => FALSE, 'notice_honored_text' => ''], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
  }

}
