<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Drupal\eu_cookie_compliance\Entity\CookieCategory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the EU Cookie Compliance adapter against the real module's script.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class EuCookieComplianceAdapterTest extends GpcJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'eu_cookie_compliance',
    'global_privacy_control_eu_cookie_compliance',
    'global_privacy_control_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::skipWithoutConsentManager('eu_cookie_compliance');
    // On a site in a subdirectory, EU Cookie Compliance 1.29 neither holds
    // back library scripts nor releases categorized ones (README,
    // "Troubleshooting"), so there is nothing for the adapter to gate.
    // EuCookieComplianceBasePathTest checks what the status report says
    // about such a site against what it loads.
    $base_path = trim((string) parse_url((string) getenv('SIMPLETEST_BASE_URL'), PHP_URL_PATH), '/');
    if ($base_path !== '') {
      $this->markTestSkipped("EU Cookie Compliance 1.29 does not hold back library scripts on a site in a subdirectory (/$base_path/); EuCookieComplianceBasePathTest covers what the adapter reports there.");
    }
    parent::setUp();
    $this->container->get('state')->set('global_privacy_control_test.trackers', 'libraries');
    $this->grantAnonymous(['display eu cookie compliance popup']);

    CookieCategory::create([
      'id' => 'marketing',
      'label' => 'Marketing',
      'description' => 'Acme advertising.',
      'checkbox_default_state' => 'unchecked',
      'weight' => 1,
    ])->save();
    CookieCategory::create([
      'id' => 'analytics',
      'label' => 'Analytics',
      'description' => 'Northwind visit counts.',
      'checkbox_default_state' => 'unchecked',
      'weight' => 2,
    ])->save();

    $path = $this->container->get('extension.list.module')->getPath('global_privacy_control_test');
    // Saving the settings makes EU Cookie Compliance regenerate the script
    // that loads blocked scripts.
    $this->config('eu_cookie_compliance.settings')
      ->set('method', 'categories')
      ->set('enable_save_preferences_button', TRUE)
      ->set('disabled_javascripts', "marketing:$path/js/acme-ads.js\r\nanalytics:$path/js/northwind-stats.js")
      ->save();
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', ['marketing'])->save();
  }

  /**
   * Stores an earlier "accept all" in EU Cookie Compliance's own cookies.
   */
  protected function storeAcceptAll(): void {
    $this->setRawCookie('cookie-agreed', '2');
    $this->setRawCookie('cookie-agreed-categories', '["marketing","analytics"]');
    $this->setRawCookie('cookie-agreed-version', '1.0.0');
  }

  /**
   * Waits for EU Cookie Compliance to have read its state.
   */
  protected function waitForEucc(): void {
    $this->waitForLoad();
    $this->assertJsCondition('document.querySelector("[data-eu-cookie-compliance-once]") !== null', 10000);
  }

  /**
   * Returns the stored categories.
   *
   * @return list<string>
   *   Category IDs.
   */
  protected function storedCategories(): array {
    $raw = $this->readRawCookie('cookie-agreed-categories');
    $this->assertNotNull($raw);
    return json_decode(rawurldecode($raw), TRUE);
  }

  /**
   * Tests that categories accepted before GPC no longer load their scripts.
   */
  public function testStoredAcceptAll(): void {
    // Control: without the signal both categories load.
    $this->storeAcceptAll();
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('northwind_stats');
    $this->waitForTracker('acme_ads');

    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertJsCondition('document.documentElement.getAttribute("data-gpc-applied") === "eu_cookie_compliance"');
    // Other scripts asking EU Cookie Compliance get the honest answer.
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.eu_cookie_compliance.hasAgreed("marketing")'));
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.eu_cookie_compliance.hasAgreed("analytics")'));
    // The stored categories are corrected too.
    $this->assertSame(['analytics'], $this->storedCategories());
    $this->waitForAfterLoad();
    $this->assertNoAdapterError();
  }

  /**
   * Tests that the script gate holds if the namespace has changed.
   *
   * The gate on EU Cookie Compliance's script loader needs nothing from its
   * namespace, so it is installed first; without the namespace, the adapter
   * keeps that gate and reports the error (review M3).
   */
  public function testFailsClosedWithoutNamespace(): void {
    $this->container->get('state')->set('global_privacy_control_test.drift', 'eucc');
    $this->container->get('cache_tags.invalidator')->invalidateTags(['library_info']);
    $this->storeAcceptAll();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertSame('eu_cookie_compliance:namespace', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'));

    // Without the signal the site is untouched.
    $this->setSignal(FALSE);
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('acme_ads');
    $this->assertNoAdapterError();
  }

  /**
   * Tests that "Accept all" leaves the selected category off.
   */
  public function testAcceptAllClick(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $box = $this->assertSession()->waitForElement('css', '#cookie-category-marketing');
    $this->assertNotNull($box);
    $this->assertTrue($box->hasAttribute('disabled'), 'The selected category cannot be ticked.');
    $this->assertSession()->elementTextContains('css', '#gpc-eucc-note-marketing', 'Global Privacy Control');
    $this->assertSame('gpc-eucc-note-marketing', $box->getAttribute('aria-describedby'));

    $this->assertSession()->elementExists('css', '#sliding-popup .agree-button')->click();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertSame(['analytics'], $this->storedCategories());
  }

  /**
   * Tests explicit opt-in for one category after the notice.
   */
  public function testExplicitOptIn(): void {
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForEucc();

    // "Accept all" still leaves it off.
    $box = $this->assertSession()->waitForElement('css', '#cookie-category-marketing');
    $this->assertNotNull($box);
    $this->assertFalse($box->hasAttribute('disabled'), 'The category can be ticked explicitly.');
    $this->assertSession()->elementTextContains('css', '#gpc-eucc-note-marketing', 'Ticking it and saving allows');
    $this->assertSession()->elementExists('css', '#sliding-popup .agree-button')->click();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');

    // A fresh choice: ticking it and saving preferences is explicit.
    foreach (['cookie-agreed', 'cookie-agreed-categories', 'cookie-agreed-version'] as $cookie) {
      $this->getSession()->executeScript(sprintf('document.cookie = "%s=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT";', $cookie));
    }
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $box = $this->assertSession()->waitForElementVisible('css', '#cookie-category-marketing');
    $this->assertNotNull($box);
    $box->check();
    $this->assertSession()->elementExists('css', '.eu-cookie-compliance-save-preferences-button')->click();
    $this->waitForTracker('acme_ads');
    $this->assertContains('marketing', $this->storedCategories());
    $this->assertTrue((bool) $this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("eu_cookie_compliance", "marketing")'));

    // It lasts to the next page.
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('acme_ads');
  }

  /**
   * Tests the uncategorized choice in a consent method without categories.
   */
  public function testOptInMethodWithoutCategories(): void {
    $path = $this->container->get('extension.list.module')->getPath('global_privacy_control_test');
    $this->config('eu_cookie_compliance.settings')
      ->set('method', 'opt_in')
      ->set('disabled_javascripts', "$path/js/acme-ads.js")
      ->save();
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', ['_uncategorized'])->save();

    $this->setRawCookie('cookie-agreed', '2');
    $this->setRawCookie('cookie-agreed-version', '1.0.0');
    $this->drupalGet('<front>');
    $this->waitForEucc();
    $this->waitForTracker('acme_ads');

    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForEucc();
    // northwind-stats.js is not blocked by EU Cookie Compliance at all here,
    // so it runs as an ordinary script and marks the page as settled.
    $this->waitForTracker('northwind_stats');
    $this->assertJsCondition('typeof euCookieComplianceLoadScripts === "function"');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
  }

}
