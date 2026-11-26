<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the COOKiES adapter against the real cookiesjsr library, offline.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class CookiesAdapterTest extends GpcJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'node',
    'cookies',
    'global_privacy_control_cookies',
    'global_privacy_control_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::skipWithoutConsentManager('cookies');
    parent::setUp();
    $this->container->get('state')->set('global_privacy_control_test.trackers', 'knocked_out');
    // COOKiES serves its widget configuration to visitors with this
    // permission.
    $this->grantAnonymous(['access content']);
    // Serve cookiesjsr from the local library, never the CDN.
    $this->config('cookies.config')->set('lib_load_from_cdn', FALSE)->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('cookies_service');
    $services = [
      'acme_ads' => ['Acme Ads', 'marketing'],
      'northwind_stats' => ['Northwind Stats', 'performance'],
    ];
    foreach ($services as $id => [$label, $group]) {
      $storage->create([
        'id' => $id,
        'label' => $label,
        'group' => $group,
        'consentRequired' => TRUE,
        'info' => ['value' => '', 'format' => 'plain_text'],
        'purpose' => '',
        'placeholderMainText' => "$label is blocked.",
        'placeholderAcceptText' => "Only accept $label",
      ])->save();
    }
    $this->drupalPlaceBlock('cookies_ui_block', ['region' => 'content']);
  }

  /**
   * Stores an earlier "accept all" in cookiesjsr's cookie.
   */
  protected function storeAcceptAll(): void {
    $this->setRawCookie('cookiesjsr', rawurlencode((string) json_encode([
      'functional' => TRUE,
      'acme_ads' => TRUE,
      'northwind_stats' => TRUE,
    ])));
  }

  /**
   * Reads cookiesjsr's stored consent.
   *
   * @return array<string, bool>
   *   Consent by service.
   */
  protected function storedConsent(): array {
    $raw = $this->readRawCookie('cookiesjsr');
    $this->assertNotNull($raw, 'cookiesjsr stored its consent.');
    return json_decode(rawurldecode($raw), TRUE);
  }

  /**
   * Tests that an "accept all" stored before GPC no longer starts trackers.
   */
  public function testStoredAcceptAll(): void {
    $this->storeAcceptAll();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $this->waitForTracker('acme_ads');

    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertJsCondition('document.documentElement.getAttribute("data-gpc-applied") === "cookies"');
    // The library fires again at load; the tracker must survive that too.
    $this->assertJsCondition('(function () { var c = document.cookie; return c.indexOf("cookiesjsr=") !== -1 && decodeURIComponent(c).indexOf(\'"acme_ads":false\') !== -1; })()');
    $consent = $this->storedConsent();
    $this->assertFalse($consent['acme_ads']);
    $this->assertTrue($consent['northwind_stats']);
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->waitForAfterLoad();
    $this->assertNoAdapterError();
  }

  /**
   * Tests that the widget's "Accept all" leaves the selected service off.
   */
  public function testAcceptAllClick(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $accept = $this->assertSession()->waitForElementVisible('css', '.cookiesjsr-banner .cookiesjsr-btn.allowAll', 15000);
    $this->assertNotNull($accept, 'cookiesjsr shows its banner.');
    $accept->click();
    $this->waitForTracker('northwind_stats');
    $this->assertJsCondition('decodeURIComponent(document.cookie).indexOf(\'"acme_ads":false\') !== -1');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertTrue($this->storedConsent()['northwind_stats']);

    // Reopened on the same page, the widget shows the service as off.
    $switch = $this->openServiceSwitch('acme_ads');
    $this->assertFalse($switch->isChecked(), 'The widget does not show the blocked service as on.');

    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
  }

  /**
   * Tests the widget's per-service switch with explicit opt-in off and on.
   */
  public function testExplicitOptIn(): void {
    $this->storeAcceptAll();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');

    // Not allowed: the switch refuses and says why.
    $switch = $this->openServiceSwitch('acme_ads');
    $this->assertSame('true', $switch->getAttribute('aria-disabled'));
    $this->assertStringContainsString('Global Privacy Control', (string) $switch->getAttribute('aria-description'));
    // The styled label covers the input, as visitors see it.
    $switch->getParent()->click();
    $this->assertFalse($switch->isChecked(), 'The switch stays off.');
    $this->saveLayer();
    $this->assertJsCondition('decodeURIComponent(document.cookie).indexOf(\'"acme_ads":false\') !== -1');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');

    // Allowed: the same switch turns the service on.
    $this->config('global_privacy_control_cookies.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $switch = $this->openServiceSwitch('acme_ads');
    $this->assertFalse($switch->hasAttribute('aria-disabled'));
    $this->assertStringContainsString('Switching it on allows this service', (string) $switch->getAttribute('aria-description'));
    $switch->getParent()->click();
    $this->assertJsCondition('document.querySelector(\'input[aria-describedby="desc_acme_ads"]\').checked === true');
    $this->saveLayer();
    $this->waitForTracker('acme_ads');
    $this->assertTrue($this->storedConsent()['acme_ads']);
    $this->assertTrue((bool) $this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("cookies", "acme_ads")'));

    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('acme_ads');
  }

  /**
   * Tests blocked-content overlays and their "only accept this" request.
   *
   * COOKiES service modules draw an overlay over blocked embeds with a button
   * that asks cookiesjsr to accept that one service.
   */
  public function testOverlayRequest(): void {
    $this->storeAcceptAll();
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $this->getSession()->executeScript('var overlay = document.createElement("div"); overlay.className = "cookies-fallback cookies-fallback--acme_ads--overlay"; overlay.id = "gpc-test-overlay"; document.body.appendChild(overlay);');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '#gpc-test-overlay .gpc-cookies-note'));
    $this->assertSession()->elementTextContains('css', '#gpc-test-overlay .gpc-cookies-note', 'Global Privacy Control');

    $request = 'document.dispatchEvent(new CustomEvent("cookiesjsrSetService", { detail: { services: { acme_ads: true } } }));';
    // Not allowed: the request is refused.
    $this->dispatchAndWait($request);
    $this->assertJsCondition('decodeURIComponent(document.cookie).indexOf(\'"acme_ads":false\') !== -1');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');

    // Allowed, but a request no visitor made is still refused: only a click
    // or key press opts in, where the browser can tell.
    $this->config('global_privacy_control_cookies.settings')->set('allow_explicit_opt_in', TRUE)->save();
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    if ($this->getSession()->evaluateScript('typeof navigator.userActivation === "object"')) {
      $this->dispatchAndWait($request);
      $this->assertJsCondition('decodeURIComponent(document.cookie).indexOf(\'"acme_ads":false\') !== -1');
      $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    }

    // The visitor's own click on the overlay's button is an explicit,
    // single-service choice.
    $this->getSession()->executeScript('var button = document.createElement("button"); button.type = "button"; button.id = "gpc-test-accept"; button.textContent = "Only accept Acme Ads"; button.addEventListener("click", function () { ' . $request . ' }); document.body.appendChild(button);');
    $this->getSession()->getPage()->pressButton('gpc-test-accept');
    $this->waitForTracker('acme_ads');
    $this->assertTrue((bool) $this->getSession()->evaluateScript('Drupal.globalPrivacyControl.isAllowed("cookies", "acme_ads")'));
    $this->assertNoAdapterError();

    // "Accept all" from an overlay link is never explicit.
    $this->getSession()->executeScript('localStorage.clear();');
    $this->setRawCookie('cookiesjsr', rawurlencode((string) json_encode([
      'functional' => TRUE,
      'acme_ads' => FALSE,
      'northwind_stats' => TRUE,
    ])));
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $this->waitForTracker('northwind_stats');
    $this->dispatchAndWait('document.dispatchEvent(new CustomEvent("cookiesjsrSetService", { detail: { all: true } }));');
    $this->assertJsCondition('decodeURIComponent(document.cookie).indexOf(\'"acme_ads":false\') !== -1');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
  }

  /**
   * Runs a script that changes consent and waits until cookiesjsr announced it.
   *
   * Services start from document listeners to the announcement, in the same
   * dispatch, so once a listener added now has seen it, every service has
   * acted on it.
   *
   * @param string $script
   *   The JavaScript.
   */
  protected function dispatchAndWait(string $script): void {
    $this->getSession()->executeScript('window.gpcTestConsents = 0; if (!window.gpcTestCounting) { window.gpcTestCounting = true; document.addEventListener("cookiesjsrUserConsent", function () { window.gpcTestConsents++; }); }');
    $this->getSession()->executeScript($script);
    $this->assertJsCondition('window.gpcTestConsents > 0', 10000, 'cookiesjsr announced the change.');
  }

  /**
   * Tests that a consent event in an unexpected shape reaches no service.
   *
   * If cookiesjsr changed what it announces, the gate could not correct it;
   * it stops the event instead and reports the error (review M3).
   */
  public function testMalformedEventStopped(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    // A first visit, with no consent stored yet: cookiesjsr still announces
    // it, so the adapter reports nothing.
    $this->waitForAfterLoad();
    $this->assertNoAdapterError();
    $reached = $this->getSession()->evaluateScript(<<<'JS'
      (function () {
        var reached = false;
        document.addEventListener('cookiesjsrUserConsent', function () { reached = true; });
        document.dispatchEvent(new CustomEvent('cookiesjsrUserConsent', { detail: { consent: { acme_ads: true } } }));
        return reached;
      }())
      JS);
    $this->assertFalse($reached);
    $this->assertSame('cookies:event', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-adapter-error")'));
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
  }

  /**
   * Opens the widget's settings and returns one service's switch.
   *
   * @param string $service
   *   The service key.
   */
  protected function openServiceSwitch(string $service): NodeElement {
    $this->getSession()->executeScript('window.location.hash = "#editCookieSettings";');
    $this->assertSession()->waitForElementVisible('css', '.cookiesjsr-layer', 15000);
    $group = $this->getSession()->getPage()->find('xpath', '//*[contains(@class, "cookiesjsr-service-group--tab") and contains(normalize-space(.), "Marketing")]');
    if ($group !== NULL) {
      $group->click();
    }
    $switch = $this->assertSession()->waitForElement('css', 'input[aria-describedby="desc_' . $service . '"]');
    $this->assertNotNull($switch, "The widget lists $service.");
    $this->assertJsCondition(sprintf('document.querySelector(%s).hasAttribute("aria-description")', json_encode('input[aria-describedby="desc_' . $service . '"]')));
    return $switch;
  }

  /**
   * Saves the widget's settings.
   */
  protected function saveLayer(): void {
    $save = $this->assertSession()->waitForElementVisible('css', '.cookiesjsr-layer .cookiesjsr-btn.save');
    $this->assertNotNull($save);
    $save->click();
  }

}
