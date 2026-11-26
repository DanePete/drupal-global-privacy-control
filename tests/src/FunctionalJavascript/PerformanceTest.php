<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures the browser cost of the scripts against stated budgets.
 *
 * Each script is fetched from the site and run many times with settings of
 * a large site: 200 selected services per consent manager. Budgets are set
 * at 25 times or more the measured figures (see the best-in-class report), so
 * a loaded CI machine does not fail them but a regression of that size does.
 * The figures are written to the browser output directory for the build
 * report. A pipeline that cannot spare the time, or whose
 * machines are slower still, can leave the test out with
 * --exclude-group global_privacy_control_performance.
 */
#[Group('global_privacy_control')]
#[Group('global_privacy_control_performance')]
#[RunTestsInSeparateProcesses]
final class PerformanceTest extends GpcJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['global_privacy_control_test'];

  /**
   * Budgets: the median run must stay under these, in milliseconds.
   */
  private const BUDGETS = [
    'gpc-consent-mode.js' => 5.0,
    'gpc.js' => 10.0,
    'gpc-klaro.js' => 25.0,
    'gpc-eu-cookie-compliance.js' => 15.0,
    'gpc-cookies.js' => 15.0,
  ];

  /**
   * Runs one script repeatedly and returns timing statistics.
   *
   * @param string $url
   *   The script URL on the site.
   * @param string $setup
   *   JavaScript that builds `settings` (drupalSettings) before each run.
   * @param int $runs
   *   How many runs.
   *
   * @return array{median: float, p95: float, bytes: int}
   *   Milliseconds per run and the script's size.
   */
  protected function measure(string $url, string $setup, int $runs = 300): array {
    // WebDriver's Execute Script waits for a returned promise to settle.
    $script = <<<JS
      (function () { return fetch(%s).then(function (response) { return response.text(); }).then(function (source) {
        var run = new Function('Drupal', 'drupalSettings', 'window', 'document', source);
        var times = [];
        for (var i = 0; i < %d; i++) {
          var settings;
          %s
          var drupal = { behaviors: {}, t: function (s) { return s; }, checkPlain: function (s) { return s; }, globalPrivacyControl: window.gpcBenchApi, eu_cookie_compliance: window.gpcBenchEucc };
          var start = performance.now();
          run(drupal, settings, window, document);
          times.push(performance.now() - start);
          if (drupal.globalPrivacyControl && !window.gpcBenchApi) { window.gpcBenchApi = drupal.globalPrivacyControl; }
        }
        times.sort(function (a, b) { return a - b; });
        return JSON.stringify({ median: times[Math.floor(times.length / 2)], p95: times[Math.floor(times.length * 0.95)], bytes: source.length });
      }); })()
      JS;
    $result = $this->getSession()->evaluateScript(sprintf($script, json_encode($url), $runs, $setup));
    $decoded = json_decode((string) $result, TRUE);
    $this->assertIsArray($decoded);
    return [
      'median' => (float) $decoded['median'],
      'p95' => (float) $decoded['p95'],
      'bytes' => (int) $decoded['bytes'],
    ];
  }

  /**
   * Tests every script against its budget.
   */
  public function testBudgets(): void {
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForLoad();
    $base = $this->getSession()->evaluateScript('drupalSettings.path.baseUrl');
    $module = $base . $this->container->get('extension.list.module')->getPath('global_privacy_control');

    $ids = "var ids = []; for (var n = 0; n < 200; n++) { ids.push('service_' + n); }";
    $core_settings = "settings = { globalPrivacyControl: { accountCookie: '', consentMode: { dataLayer: 'gpcBenchLayer', types: ['ad_storage', 'ad_user_data', 'ad_personalization'], adsDataRedaction: true, restrictedDataProcessing: true }, adapters: { klaro: { blocked: ids, allowExplicitOptIn: false }, eu_cookie_compliance: { blocked: ids, allowExplicitOptIn: false }, cookies: { blocked: ids, allowExplicitOptIn: false, groupOf: {} } } } };";

    $results = [];
    // The early script reads its settings from its own element, which does
    // not exist when the source runs from a Function; one is lent to it, and
    // a fresh data layer is used every run.
    $results['gpc-consent-mode.js'] = $this->measure(
      "$module/js/gpc-consent-mode.js",
      "delete window.gpcBenchEarlyLayer; var element = document.createElement('script'); element.setAttribute('data-gpc', JSON.stringify({ accountCookie: '', dataLayer: 'gpcBenchEarlyLayer', types: ['ad_storage', 'ad_user_data', 'ad_personalization'], adsDataRedaction: true, restrictedDataProcessing: true })); Object.defineProperty(document, 'currentScript', { configurable: true, get: function () { return element; } });",
    );
    $this->getSession()->executeScript('delete document.currentScript;');
    $this->assertGreaterThan(0, $this->getSession()->evaluateScript('window.gpcBenchEarlyLayer.length'), 'The early script ran in the measurement.');
    $results['gpc.js'] = $this->measure("$module/js/gpc.js", "$ids $core_settings");
    // Klaro: 200 services in Klaro's config, all selected, and a stored
    // consent accepting all of them that has to be rewritten every run.
    $results['gpc-klaro.js'] = $this->measure(
      "$module/modules/global_privacy_control_klaro/js/gpc-klaro.js",
      "$ids $core_settings settings.klaro = { config: { storageMethod: 'localStorage', storageName: 'gpc_bench_klaro', services: ids.map(function (id) { return { name: id, description: 'A service.', required: false, optOut: true, default: true }; }) } }; var all = {}; ids.forEach(function (id) { all[id] = true; }); localStorage.setItem('gpc_bench_klaro', encodeURIComponent(JSON.stringify(all)));",
    );
    $results['gpc-eu-cookie-compliance.js'] = $this->measure(
      "$module/modules/global_privacy_control_eu_cookie_compliance/js/gpc-eu-cookie-compliance.js",
      "$ids $core_settings settings.eu_cookie_compliance = {}; window.gpcBenchEucc = function () { (window.gpcBenchEucc.queue = window.gpcBenchEucc.queue || []).push(arguments); }; ['acceptAllAction', 'acceptAction', 'savePreferencesAction', 'rejectAllAction', 'withdrawAction', 'setAcceptedCategories', 'loadCategoryScripts', 'setPreferenceCheckboxes', 'createPopup'].forEach(function (name) { window.gpcBenchEucc[name] = function () {}; });",
    );
    $results['gpc-cookies.js'] = $this->measure(
      "$module/modules/global_privacy_control_cookies/js/gpc-cookies.js",
      "$ids $core_settings",
      100,
    );

    $output = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (is_string($output) && $output !== '' && is_dir($output)) {
      file_put_contents($output . '/gpc-performance.json', json_encode($results, JSON_PRETTY_PRINT));
    }
    foreach (self::BUDGETS as $script => $budget) {
      $this->assertLessThan($budget, $results[$script]['median'], sprintf('%s median %.3f ms is within its %.1f ms budget.', $script, $results[$script]['median'], $budget));
    }
    // Weight budget: the core script stays small, because it is in <head>.
    $this->assertLessThan(16000, $results['gpc.js']['bytes']);
  }

}
