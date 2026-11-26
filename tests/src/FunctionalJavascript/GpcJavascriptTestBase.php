<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\global_privacy_control\Traits\ConsentManagerTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * Helpers for driving a browser with or without the GPC signal.
 *
 * The test module defines navigator.globalPrivacyControl from a cookie in an
 * inline script that runs before every other script on the page, so a test
 * can switch the signal on and off deterministically while every page stays
 * byte-for-byte the same, as it would in production.
 */
abstract class GpcJavascriptTestBase extends WebDriverTestBase {

  use ConsentManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   *
   * The notice ships switched off until a site has chosen its services;
   * these tests are of a site that has, so it is on.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->save();
  }

  /**
   * Grants permissions to anonymous visitors.
   *
   * @param list<string> $permissions
   *   Permission names.
   */
  protected function grantAnonymous(array $permissions): void {
    $role = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertInstanceOf(Role::class, $role);
    $this->grantPermissions($role, $permissions);
  }

  /**
   * Asserts that no adapter reported a broken consent library on this page.
   */
  protected function assertNoAdapterError(): void {
    $this->assertNull($this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'), 'No adapter reported an error.');
  }

  /**
   * Switches the simulated browser signal on or off.
   *
   * @param bool $on
   *   Whether the browser should send GPC.
   */
  protected function setSignal(bool $on): void {
    $this->ensureOnSite();
    $this->getSession()->executeScript($on
      ? "document.cookie = 'gpc_test_signal=1; path=/';"
      : "document.cookie = 'gpc_test_signal=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';");
  }

  /**
   * Sets a cookie exactly as a consent library's script would.
   *
   * @param string $name
   *   The cookie name.
   * @param string $value
   *   The raw cookie value.
   */
  protected function setRawCookie(string $name, string $value): void {
    $this->ensureOnSite();
    $this->getSession()->executeScript(sprintf('document.cookie = %s + "=" + %s + "; path=/";', json_encode($name), json_encode($value)));
  }

  /**
   * Reads a cookie's raw value in the browser.
   *
   * @param string $name
   *   The cookie name.
   */
  protected function readRawCookie(string $name): ?string {
    $value = $this->getSession()->evaluateScript(sprintf(
      '(function (name) { var found = document.cookie.split(";").map(function (p) { return p.trim(); }).filter(function (p) { return p.indexOf(name + "=") === 0; })[0]; return found ? found.substring(name.length + 1) : null; })(%s)',
      json_encode($name),
    ));
    return is_string($value) ? $value : NULL;
  }

  /**
   * Loads a page of the site so cookies can be set for its origin.
   */
  protected function ensureOnSite(): void {
    $url = (string) $this->getSession()->getCurrentUrl();
    if ($url === '' || !str_starts_with($url, $this->baseUrl)) {
      $this->drupalGet('/user/login');
    }
  }

  /**
   * Returns the fake trackers that have run on the current page.
   *
   * @return list<string>
   *   Tracker names, in the order they ran.
   */
  protected function trackersThatRan(): array {
    $ran = $this->getSession()->evaluateScript('window.gpcTestTrackers || []');
    return is_array($ran) ? array_values(array_map('strval', $ran)) : [];
  }

  /**
   * Waits until a tracker has run.
   *
   * @param string $tracker
   *   The tracker name.
   */
  protected function waitForTracker(string $tracker): void {
    $this->assertJsCondition(sprintf('(window.gpcTestTrackers || []).indexOf(%s) !== -1', json_encode($tracker)), 10000, "The $tracker tracker ran.");
  }

  /**
   * Asserts that a tracker never ran and was never released.
   *
   * Checks the DOM as well as the tracker's own record: a consent manager
   * releases a script by inserting an executable copy with the real src, and
   * does so for every consented service in one synchronous pass. Once another
   * service from the same pass has run, a missing copy proves the blocked one
   * was never released, without waiting for an arbitrary time.
   *
   * @param string $tracker
   *   The tracker name.
   * @param string $file
   *   The tracker's script file name.
   */
  protected function assertTrackerBlocked(string $tracker, string $file): void {
    $this->assertNotContains($tracker, $this->trackersThatRan(), "The $tracker tracker did not run. Page state: " . $this->pageState());
    $released = $this->getSession()->evaluateScript(sprintf(
      'Array.prototype.filter.call(document.querySelectorAll("script[src]"), function (s) { return s.src.indexOf(%s) !== -1 && (s.type === "" || s.type === "text/javascript"); }).length',
      json_encode($file),
    ));
    $this->assertSame(0, $released, "No executable copy of $file was inserted.");
  }

  /**
   * Describes the signal, the adapters and the scripts on the current page.
   *
   * Failure messages carry it, so a failure on CI, where the browser output
   * is not at hand, still says what the page saw.
   *
   * @return string
   *   JSON.
   */
  protected function pageState(): string {
    $state = $this->getSession()->evaluateScript('(function () {
      var gpc = window.Drupal && Drupal.globalPrivacyControl;
      return JSON.stringify({
        signal: navigator.globalPrivacyControl === true,
        optedOut: !!(gpc && gpc.optedOut),
        blocked: gpc && gpc.blocked ? {eu_cookie_compliance: gpc.blocked("eu_cookie_compliance"), klaro: gpc.blocked("klaro"), cookies: gpc.blocked("cookies")} : null,
        applied: document.documentElement.getAttribute("data-gpc-applied"),
        adapterError: document.documentElement.getAttribute("data-gpc-adapter-error"),
        baseUrl: window.drupalSettings && drupalSettings.path ? drupalSettings.path.baseUrl : null,
        euccSettings: !!(window.drupalSettings && drupalSettings.eu_cookie_compliance),
        loaderType: typeof window.euCookieComplianceLoadScripts,
        trackers: window.gpcTestTrackers || [],
        scripts: Array.prototype.map.call(document.querySelectorAll("script[src]"), function (s) { return s.getAttribute("src").replace(/\\?.*$/, "") + (s.defer ? " (defer)" : ""); }),
        userAgent: navigator.userAgent
      });
    })()');
    return is_string($state) ? $state : 'unavailable';
  }

  /**
   * Waits until the document and every deferred script have finished.
   */
  protected function waitForLoad(): void {
    $this->assertJsCondition('document.readyState === "complete"', 10000);
  }

  /**
   * Waits until the tasks queued by load event handlers have run too.
   *
   * The load event fires in the task that marks the document complete, so
   * its handlers have run by the time a script can see that; timers run in
   * the order they were queued, so once one queued now has fired, every one
   * those handlers queued has too.
   */
  protected function waitForAfterLoad(): void {
    $this->waitForLoad();
    $this->getSession()->executeScript('window.gpcTestLoadHandled = false; window.setTimeout(function () { window.gpcTestLoadHandled = true; }, 0);');
    $this->assertJsCondition('document.readyState === "complete" && window.gpcTestLoadHandled === true', 10000);
  }

}
