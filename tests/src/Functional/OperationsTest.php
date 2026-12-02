<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\klaro\Entity\KlaroApp;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what operators use: the status report, Drush, help and the adapter UI.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class OperationsTest extends BrowserTestBase {

  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['help', 'klaro', 'global_privacy_control_klaro'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    KlaroApp::create([
      'id' => 'acme_ads',
      'label' => 'Acme Ads',
      'status' => TRUE,
      'purposes' => ['advertising'],
    ])->save();
    KlaroApp::create([
      'id' => 'northwind_stats',
      'label' => 'Northwind Stats',
      'status' => TRUE,
      'purposes' => ['analytics'],
    ])->save();
  }

  /**
   * Tests the adapter section of the settings form.
   */
  public function testAdapterForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer global privacy control']));
    $this->drupalGet('/admin/config/system/global-privacy-control');
    $this->assertSession()->fieldExists('adapters[klaro][services][acme_ads]');
    $this->assertSession()->checkboxChecked('adapters[klaro][groups][advertising]');
    $this->assertSession()->checkboxChecked('edit-adapters-klaro-allow-explicit-opt-in-0');

    $this->submitForm([
      'adapters[klaro][services][northwind_stats]' => TRUE,
      'adapters[klaro][groups][advertising]' => FALSE,
      'adapters[klaro][allow_explicit_opt_in]' => '1',
    ], 'Save configuration');
    $config = $this->config('global_privacy_control_klaro.settings');
    $this->assertSame(['northwind_stats'], $config->get('services'));
    $this->assertSame([], $config->get('groups'));
    $this->assertTrue($config->get('allow_explicit_opt_in'));
    $this->assertSession()->pageTextNotContains('Nothing is selected for Klaro');

    // Selecting nothing is allowed, but the form says what it means.
    $this->submitForm(['adapters[klaro][services][northwind_stats]' => FALSE], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSession()->pageTextContains('Nothing is selected for Klaro, so GPC visitors can switch on any of its services like everyone else.');
  }

  /**
   * Tests the status report and the Drush command agree, and fail together.
   */
  public function testStatusReportAndDrush(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));

    // Klaro grants "use klaro" to no role when installed, and blocks nothing
    // for users without it: the check fails until visitors have it.
    $this->drush('gpc-status', [], ['format' => 'json'], NULL, NULL, 1);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame('error', $rows['adapter_klaro_permission']['severity']);
    $this->assertStringContainsString('Anonymous user, Authenticated user', $rows['adapter_klaro_permission']['details']);
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $role_id) {
      $role = Role::load($role_id);
      $this->assertInstanceOf(Role::class, $role);
      $this->grantPermissions($role, ['use klaro']);
    }

    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Global Privacy Control: Klaro');
    $this->assertSession()->pageTextContains('Keeps');
    $this->assertSession()->pageTextNotContains('Klaro is off for some visitors');

    $this->drush('global-privacy-control:status', [], ['format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame('ok', $rows['enabled']['severity']);
    $this->assertSame('ok', $rows['adapter_klaro']['severity']);
    $this->assertStringContainsString('acme_ads', $rows['adapter_klaro']['details']);

    // A Klaro service that is required and opt-out is never blocked by Klaro,
    // so the check fails and a pipeline stops.
    $app = KlaroApp::load('acme_ads');
    $this->assertInstanceOf(KlaroApp::class, $app);
    $app->setRequired(TRUE);
    $app->setOptOut(TRUE);
    $app->save();
    $this->drush('gpc-status', [], ['format' => 'json'], NULL, NULL, 1);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame('error', $rows['adapter_klaro_never_blocked']['severity']);
    $this->assertStringContainsString('Acme Ads', $rows['adapter_klaro_never_blocked']['details']);

    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Services Klaro never blocks');
  }

  /**
   * Tests the help page.
   */
  public function testHelp(): void {
    $this->drupalLogin($this->drupalCreateUser(['access help pages', 'administer global privacy control']));
    $this->drupalGet('/admin/help/global_privacy_control');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Global Privacy Control (GPC) is a browser setting');
    $this->assertSession()->linkByHrefExists('/admin/config/system/global-privacy-control');
  }

}
