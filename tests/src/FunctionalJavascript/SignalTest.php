<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests signal detection, Consent Mode and the notice in a browser.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class SignalTest extends GpcJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'global_privacy_control_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('state')->set('global_privacy_control_test.fake_gtag', TRUE);
  }

  /**
   * Returns the data layer with gtag() Arguments objects turned into arrays.
   *
   * @return list<mixed>
   *   Data layer entries in push order.
   */
  protected function dataLayer(): array {
    $entries = $this->getSession()->evaluateScript('(window.dataLayer || []).map(function (entry) { return Object.prototype.toString.call(entry) === "[object Arguments]" ? Array.prototype.slice.call(entry) : entry; })');
    return is_array($entries) ? array_values(array_map([static::class, 'canonical'], $entries)) : [];
  }

  /**
   * Sorts object keys, because WebDriver does not keep their order.
   *
   * @param mixed $value
   *   A value from the browser.
   *
   * @return mixed
   *   The value with every associative array sorted by key.
   */
  protected static function canonical(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    $value = array_map([static::class, 'canonical'], $value);
    if (!array_is_list($value)) {
      ksort($value);
    }
    return $value;
  }

  /**
   * Replays consent commands to the state a Google tag would end up with.
   *
   * @param list<mixed> $entries
   *   Data layer entries.
   *
   * @return array<string, string>
   *   Consent state by type.
   */
  protected function finalConsent(array $entries): array {
    $defaults = [];
    $updates = [];
    foreach ($entries as $entry) {
      if (is_array($entry) && ($entry[0] ?? NULL) === 'consent') {
        if ($entry[1] === 'default') {
          $defaults = array_merge($defaults, $entry[2]);
        }
        elseif ($entry[1] === 'update') {
          $updates = array_merge($updates, $entry[2]);
        }
      }
    }
    $state = array_merge($defaults, $updates);
    ksort($state);
    return $state;
  }

  /**
   * Tests a browser without the signal: nothing changes.
   */
  public function testWithoutSignal(): void {
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.signal'));
    $this->assertNull($this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc")'));
    $commands = array_filter(
      $this->dataLayer(),
      static fn ($entry): bool => is_array($entry) && in_array($entry[0] ?? NULL, ['consent', 'set'], TRUE),
    );
    $this->assertSame([], $commands);
    $notice = $this->assertSession()->elementExists('css', '[data-gpc-notice]');
    $this->assertFalse($notice->isVisible(), 'The notice is in the page for everyone, hidden without the signal.');
  }

  /**
   * Tests a browser with the signal: Consent Mode is denied, first and last.
   */
  public function testConsentMode(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
    $this->assertSame('opt-out', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc")'));

    $denied = ['ad_personalization' => 'denied', 'ad_storage' => 'denied', 'ad_user_data' => 'denied'];
    $entries = $this->dataLayer();
    // The denial is the very first thing in the data layer: nothing could
    // have read consent before it.
    $this->assertSame(['consent', 'default', $denied], $entries[0]);
    $this->assertSame(['consent', 'update', $denied], $entries[1]);
    $this->assertSame(['set', 'ads_data_redaction', TRUE], $entries[2]);
    $this->assertSame(['set', 'restricted_data_processing', TRUE], $entries[3]);
    $this->assertSame(['event' => 'gpc_opt_out', 'gpc_opt_out' => TRUE, 'gpc_source' => 'signal'], $entries[4]);
    $this->assertSame($denied, $this->finalConsent($entries));
    // It comes from the early head script, before every library.
    $this->assertSame('denied', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-consent-mode")'));
    $this->assertTrue($this->getSession()->evaluateScript(<<<'JS'
      (function () {
        var scripts = Array.prototype.slice.call(document.querySelectorAll('script'));
        var early = scripts.findIndex(function (s) { return s.hasAttribute('data-gpc'); });
        var signal = scripts.findIndex(function (s) { return (s.src || '').indexOf('global_privacy_control/js/gpc.js') !== -1; });
        return early !== -1 && signal !== -1 && early < signal && document.head.contains(scripts[early]);
      }())
      JS));

    // A consent manager granting later is corrected as it is pushed, before
    // any tag could read it, and without waiting for an adapter.
    $this->getSession()->executeScript('gtag("consent", "update", {ad_storage: "granted", ad_user_data: "granted", ad_personalization: "granted", analytics_storage: "granted"});');
    $entries = $this->dataLayer();
    $this->assertSame(['consent', 'update', $denied + ['analytics_storage' => 'granted']], end($entries), 'The configured types are denied; others are left as they were.');
    $this->assertSame($denied + ['analytics_storage' => 'granted'], $this->finalConsent($entries));
  }

  /**
   * Tests the denial against a Google tag pasted into the head (review M2).
   *
   * The tag runs after the module's early script and before every library.
   * It must find the denial already in the data layer, and its own grant
   * must be corrected.
   */
  public function testConsentModeBeforeHeadTag(): void {
    $this->container->get('state')->set('global_privacy_control_test.head_tag', TRUE);
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $denied = ['ad_personalization' => 'denied', 'ad_storage' => 'denied', 'ad_user_data' => 'denied'];
    $saw = array_map([static::class, 'canonical'], (array) $this->getSession()->evaluateScript('window.gpcTestHeadTagSaw'));
    $this->assertSame(['consent', 'default', $denied], $saw[0] ?? NULL, 'The head tag found the denial first.');
    $this->assertSame(['consent', 'update', $denied], $saw[1] ?? NULL);

    $entries = $this->dataLayer();
    $index = array_search(['config', 'G-EXAMPLE'], $entries, TRUE);
    $this->assertIsInt($index);
    // The tag's own default, granting everything, was corrected in place.
    $this->assertSame(['consent', 'default', $denied + ['analytics_storage' => 'granted']], $entries[$index - 1]);
    $this->assertSame($denied + ['analytics_storage' => 'granted'], $this->finalConsent($entries));

    // Without the signal the same tag's grant is left alone.
    $this->setSignal(FALSE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $saw = (array) $this->getSession()->evaluateScript('window.gpcTestHeadTagSaw');
    $this->assertSame([], $saw);
    $this->assertSame([
      'ad_personalization' => 'granted',
      'ad_storage' => 'granted',
      'ad_user_data' => 'granted',
      'analytics_storage' => 'granted',
    ], $this->finalConsent($this->dataLayer()));
  }

  /**
   * Tests the data layer guard against Tag Manager's replacement push().
   *
   * Tag Manager replaces dataLayer.push when it loads and reads each entry
   * in its replacement. The replacement must see the corrected entry, and
   * the chain of replacements must not loop (review M8).
   */
  public function testConsentGuard(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $before = count($this->dataLayer());
    $seen = $this->getSession()->evaluateScript(<<<'JS'
      (function () {
        var seen = [];
        var replaced = window.dataLayer.push;
        window.dataLayer.push = function () {
          Array.prototype.forEach.call(arguments, function (entry) {
            seen.push(entry && entry[2] ? entry[2].ad_storage : null);
          });
          return replaced.apply(window.dataLayer, arguments);
        };
        // A second replacement on top, as gtag.js and Tag Manager together do.
        var again = window.dataLayer.push;
        window.dataLayer.push = function () {
          return again.apply(window.dataLayer, arguments);
        };
        gtag('consent', 'update', { ad_storage: 'granted' });
        return seen;
      }())
      JS);
    $this->assertSame(['denied'], $seen);
    $entries = $this->dataLayer();
    $this->assertCount($before + 1, $entries, 'Each push lands once.');
    $this->assertSame(['consent', 'update', ['ad_storage' => 'denied']], end($entries));

    // An explicit opt-in to one service does not lift the denial for every
    // Google tag.
    $this->getSession()->executeScript('Drupal.globalPrivacyControl.applied("example", []); gtag("consent", "update", { ad_user_data: "granted" });');
    $entries = $this->dataLayer();
    $this->assertSame(['consent', 'update', ['ad_user_data' => 'denied']], end($entries));
  }

  /**
   * Tests a page restored from the back/forward cache (review L4).
   */
  public function testBackForwardCache(): void {
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->getSession()->executeScript('window.gpcTestPage = "first";');
    // Restored with nothing changed: the page is kept.
    $this->getSession()->executeScript('window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true }));');
    $this->assertSame('first', $this->getSession()->evaluateScript('window.gpcTestPage'));

    // The account was opted out on another page meanwhile: the restored page
    // reloads, and the fresh page applies the opt-out.
    $this->setRawCookie('gpc_account_opt_out', '1');
    $this->getSession()->executeScript('window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true }));');
    $this->assertJsCondition('typeof window.gpcTestPage === "undefined" && document.readyState === "complete" && Drupal.globalPrivacyControl.optedOut === true', 10000);
  }

  /**
   * Tests that a themed notice without the expected parts breaks nothing.
   *
   * A theme may override the notice template and drop its data attributes;
   * enforcement must carry on (review L2).
   */
  public function testThemedNoticeWithoutParts(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->getSession()->executeScript(<<<'JS'
      document.querySelectorAll('[data-gpc-notice] > *').forEach(function (part) { part.remove(); });
      Drupal.globalPrivacyControl.registerPreferences('example', function () {});
      Drupal.globalPrivacyControl.applied('example', []);
      JS);
    $this->assertSame('example', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-applied")'));
  }

  /**
   * Tests the error report adapters use when their library has changed.
   */
  public function testReportError(): void {
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $detail = $this->getSession()->evaluateScript(<<<'JS'
      (function () {
        var detail = null;
        document.addEventListener('globalPrivacyControl:error', function (event) { detail = event.detail; });
        Drupal.globalPrivacyControl.reportError('example', 'api');
        Drupal.globalPrivacyControl.reportError('example', 'api');
        Drupal.globalPrivacyControl.reportError('other', 'event');
        return detail;
      }())
      JS);
    $this->assertSame(['adapter' => 'other', 'code' => 'event'], $this->canonical($detail));
    $this->assertSame('example:api other:event', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'));
  }

  /**
   * Tests that an adapter error withholds the notice on the page.
   *
   * After an error the adapter keeps the services off by a cruder route; the
   * page must not tell the visitor that their request was honored.
   */
  public function testNoticeWithheldAfterAdapterError(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]'), 'Shown while every adapter works.');

    $this->getSession()->executeScript("Drupal.globalPrivacyControl.reportError('example', 'api');");
    $notice = $this->assertSession()->elementExists('css', '[data-gpc-notice]');
    $this->assertFalse($notice->isVisible(), 'Withheld once an adapter reports an error.');
    $this->assertSame('', $this->assertSession()->elementExists('css', '[data-gpc-notice-live]', $notice)->getText(), 'Nothing is announced.');
    // A later attach (AJAX, BigPipe) does not reveal it again.
    $this->getSession()->executeScript('Drupal.attachBehaviors(document, drupalSettings);');
    $this->assertFalse($notice->isVisible());
  }

  /**
   * Tests the configurable parts of Consent Mode.
   */
  public function testConsentModeSettings(): void {
    $this->config('global_privacy_control.settings')
      ->set('consent_mode.types', ['ad_storage', 'analytics_storage'])
      ->set('consent_mode.ads_data_redaction', FALSE)
      ->set('consent_mode.restricted_data_processing', FALSE)
      ->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $entries = $this->dataLayer();
    $this->assertSame(['consent', 'default', ['ad_storage' => 'denied', 'analytics_storage' => 'denied']], $entries[0]);
    $this->assertSame([], array_filter($entries, static fn ($entry): bool => is_array($entry) && ($entry[0] ?? NULL) === 'set'));

    // A valid identifier that names a built-in window property is not a data
    // layer; the signal still works and nothing breaks.
    $this->config('global_privacy_control.settings')->set('consent_mode.data_layer', 'name')->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
    $this->assertSame('string', $this->getSession()->evaluateScript('typeof window.name'));
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]'));

    $this->config('global_privacy_control.settings')->set('consent_mode.enabled', FALSE)->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
    $this->assertSame([], array_filter($this->dataLayer(), static fn ($entry): bool => is_array($entry) && ($entry[0] ?? NULL) === 'consent'));
  }

  /**
   * Tests the status notice in both placements.
   */
  public function testNotice(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $notice = $this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]');
    $this->assertNotNull($notice);
    $this->assertSame('Opt-Out Request Honored', $this->assertSession()->elementExists('css', '[data-gpc-notice-honored]', $notice)->getText());
    $this->assertFalse($this->assertSession()->elementExists('css', '[data-gpc-notice-partial]', $notice)->isVisible());
    // Without a consent manager there is no dialog to open.
    $this->assertFalse($this->assertSession()->elementExists('css', '[data-gpc-notice-manage]', $notice)->isVisible());
    // Present on load, so not announced: only later changes are.
    $this->assertSame('', $this->assertSession()->elementExists('css', '[data-gpc-notice-live]', $notice)->getText());

    $this->config('global_privacy_control.settings')
      ->set('notice.placement', 'block')
      ->set('notice.honored_text', 'Your opt-out request was honored')
      ->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertSession()->elementNotExists('css', '[data-gpc-notice]');
    $this->drupalPlaceBlock('global_privacy_control_status', ['region' => 'content']);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    // The only notice now is the block's.
    $this->assertSession()->elementsCount('css', '[data-gpc-notice]', 1);
    $notice = $this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]');
    $this->assertNotNull($notice);
    $this->assertSame('Your opt-out request was honored', $this->assertSession()->elementExists('css', '[data-gpc-notice-honored]', $notice)->getText());

    $this->setSignal(FALSE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertFalse($this->assertSession()->elementExists('css', '[data-gpc-notice]')->isVisible());
  }

  /**
   * Tests that an account record opts the browser out without the signal.
   */
  public function testAccountCookie(): void {
    $this->setRawCookie('gpc_account_opt_out', '1');
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.signal'));
    $this->assertTrue($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.accountOptOut'));
    $this->assertSame(['event' => 'gpc_opt_out', 'gpc_opt_out' => TRUE, 'gpc_source' => 'account'], $this->dataLayer()[4]);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[data-gpc-notice]'));

    // With the account feature off, the cookie means nothing.
    $this->config('global_privacy_control.settings')->set('account.enabled', FALSE)->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertFalse($this->getSession()->evaluateScript('Drupal.globalPrivacyControl.optedOut'));
  }

  /**
   * Tests that switching honoring off removes the script entirely.
   */
  public function testDisabled(): void {
    $this->config('global_privacy_control.settings')->set('enabled', FALSE)->save();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->assertTrue($this->getSession()->evaluateScript('typeof Drupal === "undefined" || typeof Drupal.globalPrivacyControl === "undefined"'));
    $this->assertSame([], array_filter($this->dataLayer(), static fn ($entry): bool => is_array($entry) && ($entry[0] ?? NULL) === 'consent'));
    $this->assertSession()->elementNotExists('css', '[data-gpc-notice]');
  }

}
