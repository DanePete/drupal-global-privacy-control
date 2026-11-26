<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Behat\Mink\Driver\Selenium2Driver;
use Drupal\klaro\Entity\KlaroApp;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the module's screens with axe-core, at desktop and phone width.
 *
 * The axe-core library comes from core's own JavaScript dependencies; where
 * those are not installed the test is skipped and says so.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class AccessibilityTest extends GpcJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'language',
    'klaro',
    'global_privacy_control_klaro',
    'global_privacy_control_test',
  ];

  /**
   * {@inheritdoc}
   *
   * Olivero where core ships it (Drupal 11), otherwise Stark: core 12 ships
   * no other front-end theme. Chosen in setUp().
   */
  protected $defaultTheme = 'stark';

  /**
   * The axe-core source.
   */
  protected string $axe = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (static::themeAvailable('olivero')) {
      $this->defaultTheme = 'olivero';
    }
    parent::setUp();
    $axe = DRUPAL_ROOT . '/core/node_modules/axe-core/axe.min.js';
    if (!is_readable($axe)) {
      $this->markTestSkipped('axe-core is not installed (run yarn install in core) so accessibility cannot be checked here.');
    }
    $this->axe = (string) file_get_contents($axe);
    KlaroApp::create(['id' => 'acme_ads', 'label' => 'Acme Ads', 'status' => TRUE, 'purposes' => ['advertising']])->save();
    $this->grantAnonymous(['use klaro']);
  }

  /**
   * Whether core or the code base has a theme.
   *
   * Works before the test site is installed.
   *
   * @param string $theme
   *   The theme name.
   */
  protected static function themeAvailable(string $theme): bool {
    return static::extensionPath('theme', $theme) !== NULL;
  }

  /**
   * Runs axe-core on part of the page and returns its violations.
   *
   * @param string $selector
   *   The region to check.
   *
   * @return list<string>
   *   One line per violation and node.
   */
  protected function violations(string $selector): array {
    // Stark leaves form controls exactly as the browser draws them. WCAG
    // 2.5.8 exempts a target whose size the user agent determines and the
    // author does not change, which axe cannot tell; every other rule runs.
    $rules = $this->defaultTheme === 'stark' && !str_contains((string) $this->getSession()->getCurrentUrl(), '/admin/')
      ? ', rules: { "target-size": { enabled: false } }'
      : '';
    $this->getSession()->executeScript($this->axe);
    $result = $this->getSession()->evaluateScript(sprintf(
      'axe.run(%s, { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] }%s }).then(function (r) { return JSON.stringify(r.violations.map(function (v) { return v.id + ": " + v.nodes.map(function (n) { return n.target.join(" "); }).join(", "); })); })',
      json_encode($selector),
      $rules,
    ));
    $decoded = json_decode((string) $result, TRUE);
    return is_array($decoded) ? array_values(array_map('strval', $decoded)) : ['axe did not run'];
  }

  /**
   * Saves a screenshot at a width, for the design review.
   *
   * @param string $name
   *   File name stem.
   * @param int $width
   *   Window width.
   */
  protected function screenshotAt(string $name, int $width): void {
    $this->getSession()->resizeWindow($width, 900);
    $output = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (is_string($output) && $output !== '' && is_dir($output)) {
      $this->createScreenshot("$output/gpc-$name-$width.png");
    }
  }

  /**
   * Checks the settings form.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer global privacy control',
      'access administration pages',
      'view the administration theme',
    ]));
    // Claro where core still ships it, and core's new default admin theme.
    $themes = array_values(array_filter(['claro', 'default_admin'], [static::class, 'themeAvailable']));
    $this->assertNotSame([], $themes);
    foreach ($themes as $theme) {
      $this->container->get('theme_installer')->install([$theme]);
      $this->config('system.theme')->set('admin', $theme)->save();
      $this->getSession()->resizeWindow(1280, 900);
      $this->drupalGet('/admin/config/system/global-privacy-control');
      $this->assertSession()->fieldExists('consent_mode_data_layer');
      $this->assertSame([], $this->violations('#global-privacy-control-settings'), "No violations in $theme.");
      $this->screenshotAt("settings-$theme", 1280);
      $this->screenshotAt("settings-$theme", 375);
      // Nothing overflows sideways at phone width.
      $this->assertTrue($this->getSession()->evaluateScript('document.documentElement.scrollWidth <= window.innerWidth'), "No sideways scroll in $theme.");
    }
  }

  /**
   * Checks the notice on a right-to-left site.
   */
  public function testRightToLeft(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertSame('rtl', $this->getSession()->evaluateScript('document.documentElement.dir'));
    $notice = $this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]');
    $this->assertNotNull($notice);
    $this->assertSame([], $this->violations('[data-gpc-notice]'));
    $this->getSession()->executeScript('document.querySelector("[data-gpc-notice]").scrollIntoView({block: "center"});');
    $this->screenshotAt('notice-rtl', 375);
    // No part of the notice reaches past either edge at phone width.
    $this->assertTrue($this->getSession()->evaluateScript('Array.prototype.every.call(document.querySelectorAll("[data-gpc-notice], [data-gpc-notice] *"), function (e) { var r = e.getBoundingClientRect(); return r.width === 0 || (r.left >= 0 && r.right <= window.innerWidth); })'), 'The notice fits a phone screen.');
    // Stark has no layout for small screens of its own, so the page as a
    // whole is checked only in a theme that has one.
    if ($this->defaultTheme !== 'stark') {
      $this->assertTrue($this->getSession()->evaluateScript('document.documentElement.scrollWidth <= window.innerWidth'), 'No sideways scroll.');
    }
  }

  /**
   * Checks the notice on the front end.
   */
  public function testNotice(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[data-gpc-notice] [data-gpc-notice-manage]'), 'With Klaro, the notice offers to open the consent dialog.');
    $this->assertSame([], $this->violations('[data-gpc-notice]'));
    $this->getSession()->executeScript('document.querySelector("[data-gpc-notice]").scrollIntoView({block: "center"});');
    $this->screenshotAt('notice', 1280);
    $this->getSession()->executeScript('document.querySelector("[data-gpc-notice]").scrollIntoView({block: "center"});');
    $this->screenshotAt('notice', 375);

    // The button opens Klaro's dialog from the keyboard. WebDriver's send
    // keys makes trusted key events; synthetic ones never activate a button.
    $this->getSession()->executeScript('document.querySelector("[data-gpc-notice-manage]").focus();');
    $this->assertSame('BUTTON', $this->getSession()->evaluateScript('document.activeElement.tagName'));
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(Selenium2Driver::class, $driver);
    $driver->getWebDriverSession()
      ->element('css selector', '[data-gpc-notice-manage]')
      ->postValue(['text' => "\u{E007}"]);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '#klaro .cm-modal'));
  }

  /**
   * Checks the account form element.
   */
  public function testAccountForm(): void {
    $account = $this->drupalCreateUser();
    $this->drupalLogin($account);
    $this->drupalGet('/user/' . $account->id() . '/edit');
    $this->assertSession()->fieldExists('global_privacy_control_opt_out');
    $this->assertSame([], $this->violations('[data-drupal-selector="edit-global-privacy-control"]'));
    $this->screenshotAt('account', 375);
  }

}
