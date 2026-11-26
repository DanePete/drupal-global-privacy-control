<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Drupal\klaro\Entity\KlaroApp;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Klaro adapter against the real Klaro library in a browser.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class KlaroAdapterTest extends GpcJavascriptTestBase {

  use KlaroFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'klaro',
    'global_privacy_control_klaro',
    'global_privacy_control_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createKlaroFixtures();
  }

  /**
   * Tests that an "Accept all" stored before GPC no longer releases trackers.
   */
  public function testStoredAcceptAll(): void {
    // Control: without the signal, the stored consent runs both trackers, so
    // this setup demonstrably would show a tracker running.
    $this->setRawCookie('klaro', $this->acceptAllCookie());
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->waitForTracker('acme_ads');

    // With the signal, the same stored consent releases only the analytics
    // tracker, and Klaro's stored consent is corrected.
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertJsCondition('document.documentElement.getAttribute("data-gpc-applied") === "klaro"');
    $consent = $this->storedConsent();
    $this->assertFalse($consent['acme_ads']);
    $this->assertTrue($consent['northwind_stats']);
  }

  /**
   * Tests that an opt-out service, on by default, starts off with the signal.
   *
   * Opt-out services are how US sites run trackers until a visitor objects;
   * they run before any choice, so they are the real test of timing.
   */
  public function testOptOutService(): void {
    // Klaro loads an opt-out service before any choice only when it is also
    // on by default.
    $app = KlaroApp::load('acme_ads');
    $this->assertInstanceOf(KlaroApp::class, $app);
    $app->setOptOut(TRUE);
    $app->setDefault(TRUE);
    $app->save();

    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('acme_ads');

    $this->getSession()->executeScript('document.cookie = "klaro=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT";');
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->assertJsCondition('document.documentElement.getAttribute("data-gpc-applied") === "klaro"');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    // The service the visitor sees in Klaro's list says why it is off.
    $this->assertStringContainsString('Global Privacy Control', (string) $this->getSession()->evaluateScript('Drupal.behaviors.klaro.config.services.filter(function (s) { return s.name === "acme_ads"; })[0].description'));
  }

  /**
   * Tests that "Accept all" leaves the selected service off.
   */
  public function testAcceptAllClick(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $page = $this->getSession()->getPage();
    $accept = $this->assertSession()->waitForElementVisible('css', '#klaro .cookie-notice .cm-btn-success');
    $this->assertNotNull($accept, 'Klaro shows its notice with an accept button.');
    $accept->click();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $consent = $this->storedConsent();
    $this->assertFalse($consent['acme_ads']);
    $this->assertTrue($consent['northwind_stats']);

    // The next page, after the choice, still keeps it off.
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertNull($page->find('css', '#klaro .cookie-notice:not(.cookie-notice-hidden)'), 'The notice does not come back after the choice.');
  }

  /**
   * Tests a per-service switch with explicit opt-in off and on.
   */
  public function testExplicitOptIn(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();

    // Not allowed: switching the service on in Klaro's dialog has no effect,
    // while the analytics service switched on with it runs.
    $this->toggleServicesInModal(['acme_ads', 'northwind_stats']);
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertFalse($this->storedConsent()['acme_ads']);

    // Allowed: the same switch now counts, after the notice in the dialog.
    $this->config('global_privacy_control_klaro.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->assertStringContainsString('Switching it on allows this service', (string) $this->getSession()->evaluateScript('Drupal.behaviors.klaro.config.services.filter(function (s) { return s.name === "acme_ads"; })[0].description'));
    $this->toggleServicesInModal(['acme_ads']);
    $this->waitForTracker('acme_ads');
    $this->assertTrue($this->storedConsent()['acme_ads']);
    $this->assertTrue((bool) $this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("klaro", "acme_ads")'));
    // The status notice now tells the truth about the choice, and says so to
    // screen readers because it changed after the page loaded.
    $partial = 'Opt-Out Request Honored, except for services you allowed';
    $this->assertJsCondition('document.querySelector("[data-gpc-notice-partial]").hidden === false');
    $this->assertSame($partial, $this->assertSession()->elementExists('css', '[data-gpc-notice-live]')->getText());
    $this->assertFalse($this->assertSession()->elementExists('css', '[data-gpc-notice-honored]')->isVisible());

    // The choice lasts to the next page.
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('acme_ads');

    // The opt-in is stored for this site's base path only, so another site
    // sharing the origin in a subdirectory does not inherit it.
    $this->assertNotNull($this->getSession()->evaluateScript('localStorage.getItem("Drupal.globalPrivacyControl.allowed:" + drupalSettings.path.baseUrl)'));
    $this->assertNull($this->getSession()->evaluateScript('localStorage.getItem("Drupal.globalPrivacyControl.allowed")'));

    // Switching it off again withdraws the explicit opt-in.
    $this->toggleServicesInModal(['acme_ads']);
    $this->assertJsCondition('Drupal.globalPrivacyControl.isAllowed("klaro", "acme_ads") === false');
    $this->assertFalse($this->storedConsent()['acme_ads']);
    $this->assertNoAdapterError();

    // A script cannot opt the visitor in without the visitor's own click or
    // key press, where the browser can tell.
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    if ($this->getSession()->evaluateScript('typeof navigator.userActivation === "object"')) {
      $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.allow("klaro", "acme_ads")'));
      $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("klaro", "acme_ads")'));
    }
  }

  /**
   * Tests that Klaro's "enable all" switch is never an explicit opt-in.
   *
   * It calls updateConsent() once per service, exactly as one service's
   * switch does, so only the click tells them apart (review M1).
   */
  public function testToggleAllIsNotExplicit(): void {
    $this->config('global_privacy_control_klaro.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->clickInModal(['service-item-disableAll']);
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("klaro", "acme_ads")'));
    $this->assertFalse($this->storedConsent()['acme_ads']);
    $this->assertNoAdapterError();
  }

  /**
   * Tests Klaro's purpose view: one purpose counts, "enable all" does not.
   *
   * One purpose's switch is a choice about the services for that purpose, as
   * one category is in the other consent managers.
   */
  public function testPurposeSwitches(): void {
    $this->config('global_privacy_control_klaro.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->config('klaro.settings')->set('library.group_by_purpose', TRUE)->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->clickInModal(['purpose-item-disableAll']);
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertFalse($this->storedConsent()['acme_ads']);

    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->clickInModal(['purpose-item-advertising']);
    $this->waitForTracker('acme_ads');
    $this->assertTrue((bool) $this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("klaro", "acme_ads")'));
    $this->assertNoAdapterError();
  }

  /**
   * Tests consent Klaro keeps in localStorage rather than a cookie.
   */
  public function testStoredConsentInLocalStorage(): void {
    $this->config('klaro.settings')->set('library.storage_method', 'localStorage')->save();
    $this->ensureOnSite();
    $this->getSession()->executeScript(sprintf('localStorage.setItem("klaro", %s);', json_encode($this->acceptAllCookie())));

    // Control: without the signal both trackers run.
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->waitForTracker('acme_ads');

    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $stored = json_decode(rawurldecode((string) $this->getSession()->evaluateScript('localStorage.getItem("klaro")')), TRUE);
    $this->assertFalse($stored['acme_ads']);
    $this->assertTrue($stored['northwind_stats']);
    $this->assertNull($this->readRawCookie('klaro'), 'Nothing was written to a cookie instead.');
  }

  /**
   * Tests a tracker another module attaches to the head.
   *
   * Klaro blocks those by their attachment identifier, which is how it
   * handles its own Tag Manager services.
   */
  public function testHeadAttachment(): void {
    $this->container->get('state')->set('global_privacy_control_test.head_tracker', TRUE);
    $app = KlaroApp::load('acme_ads');
    $this->assertInstanceOf(KlaroApp::class, $app);
    $app->set('attachments', ['global_privacy_control_test_head_acme_ads']);
    $app->save();
    $this->setRawCookie('klaro', $this->acceptAllCookie());

    // Control: without the signal Klaro releases the head copy. (Were it not
    // Klaro's, it would run unconditionally and the check below would fail.)
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('acme_ads');

    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
  }

  /**
   * Tests that the adapter fails closed if Klaro's API has changed.
   *
   * Without the event API it cannot follow Klaro's later changes, so it
   * removes the selected services from Klaro's configuration altogether and
   * reports the error (review M3).
   */
  public function testFailsClosedWithoutEventApi(): void {
    $this->container->get('state')->set('global_privacy_control_test.drift', 'klaro');
    $this->setRawCookie('klaro', $this->acceptAllCookie());
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertSame('klaro:api', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'));
    $this->assertSame(0, $this->getSession()->evaluateScript('Drupal.behaviors.klaro.config.services.filter(function (s) { return s.name === "acme_ads"; }).length'));

    // "Accept all" cannot bring it back either.
    $this->getSession()->executeScript('Drupal.behaviors.klaro.manager.changeAll(true); Drupal.behaviors.klaro.manager.saveAndApplyConsents();');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');

    // Without the signal the site is untouched. (The visitor's stored
    // consent was corrected above, so it is set to accept everything again.)
    $this->setSignal(FALSE);
    $this->setRawCookie('klaro', $this->acceptAllCookie());
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('acme_ads');
    $this->assertNull($this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'));
  }

  /**
   * Tests the explanation on contextual-consent placeholders.
   *
   * Klaro renders a placeholder in place of blocked embeds; the adapter adds
   * a sentence saying why it stays blocked, whenever one appears.
   */
  public function testPlaceholderNote(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->getSession()->executeScript(<<<'JS'
      ['acme_ads', 'northwind_stats'].forEach(function (name) {
        var placeholder = document.createElement('div');
        placeholder.setAttribute('data-type', 'placeholder');
        placeholder.setAttribute('data-name', name);
        placeholder.id = 'gpc-test-' + name;
        document.body.appendChild(placeholder);
      });
      JS);
    $this->assertSession()->waitForElement('css', '#gpc-test-acme_ads .gpc-klaro-note');
    $this->assertSession()->elementTextContains('css', '#gpc-test-acme_ads .gpc-klaro-note', 'Global Privacy Control');
    $this->assertSession()->elementNotExists('css', '#gpc-test-northwind_stats .gpc-klaro-note');
  }

  /**
   * Opens Klaro's dialog, flips services and saves.
   *
   * @param list<string> $services
   *   The service names.
   */
  protected function toggleServicesInModal(array $services): void {
    $this->clickInModal(array_map(static fn (string $service): string => 'service-item-' . $service, $services));
  }

  /**
   * Opens Klaro's dialog, clicks switches by their IDs and saves.
   *
   * @param list<string> $ids
   *   The switches' input IDs.
   */
  protected function clickInModal(array $ids): void {
    $this->getSession()->executeScript('klaro.show(Drupal.behaviors.klaro.config, true);');
    foreach ($ids as $id) {
      $label = $this->assertSession()->waitForElementVisible('css', '#klaro label[for="' . $id . '"]');
      $this->assertNotNull($label, "Klaro shows the $id switch.");
      $label->click();
    }
    $save = $this->assertSession()->waitForElementVisible('css', '#klaro .cm-btn-accept');
    $this->assertNotNull($save);
    $save->click();
    $this->assertJsCondition('document.querySelector("#klaro .cm-modal") === null || !document.querySelector("#klaro .cm-modal").offsetParent');
  }

}
