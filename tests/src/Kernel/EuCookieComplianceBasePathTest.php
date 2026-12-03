<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Kernel;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\global_privacy_control\GpcAdapterInterface;
use Drupal\global_privacy_control\Status\StatusItem;
use Drupal\global_privacy_control_eu_cookie_compliance\Plugin\GpcAdapter\EuCookieComplianceAdapter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\eu_cookie_compliance\Entity\CookieCategory;
use Drupal\Tests\global_privacy_control\Traits\ConsentManagerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests what the status report says about a site in a subdirectory.
 *
 * EU Cookie Compliance 1.29 puts the base path in front of the paths and
 * categories it reads from "Disabled JavaScripts", so on a site at "/web/" its
 * own hook_js_alter() unsets keys no asset has. The adapter cannot correct
 * that from outside, so it reports it. These tests run the real hook chain
 * through the asset resolver, so the report is checked against what a page
 * would actually load; no web server in a subdirectory is needed. Once EU
 * Cookie Compliance is fixed, the scripts are held back and the finding is
 * gone, and these tests still pass. The same way, they check what the report
 * says about pages EU Cookie Compliance excludes.
 */
#[CoversClass(EuCookieComplianceAdapter::class)]
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class EuCookieComplianceBasePathTest extends KernelTestBase {

  use ConsentManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'global_privacy_control'];

  /**
   * The libraries the page attaches, each with one script.
   */
  protected const LIBRARIES = [
    'global_privacy_control_test/acme_ads',
    'global_privacy_control_test/northwind_stats',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    static::skipWithoutConsentManager('eu_cookie_compliance');
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'global_privacy_control']);
    \Drupal::service('module_installer')->install([
      'eu_cookie_compliance',
      'global_privacy_control_eu_cookie_compliance',
      'global_privacy_control_test',
    ]);
    CookieCategory::create([
      'id' => 'marketing',
      'label' => 'Marketing',
      'checkbox_default_state' => 'unchecked',
    ])->save();
  }

  /**
   * Makes the site look like it is installed under a base path.
   *
   * Does what DrupalKernel does for a request: puts the request on the stack
   * and sets the global that base_path() reads, which is what the file URL
   * generator and so EU Cookie Compliance use.
   *
   * @param string $base_path
   *   The base path, "/" for the web root.
   */
  protected function installAt(string $base_path): void {
    $directory = trim($base_path, '/');
    $script = $directory === '' ? '/index.php' : "/$directory/index.php";
    $request = Request::create("http://localhost$script/node", 'GET', [], [], [], [
      'SCRIPT_NAME' => $script,
      'SCRIPT_FILENAME' => DRUPAL_ROOT . '/index.php',
      'PHP_SELF' => "$script/node",
    ]);
    $this->assertSame($directory === '' ? '' : "/$directory", $request->getBasePath());
    $request->setSession(new Session(new MockArraySessionStorage()));
    \Drupal::service('request_stack')->push($request);
    $GLOBALS['base_path'] = $directory === '' ? '/' : "/$directory/";
  }

  /**
   * Returns the keys of every script the asset resolver would output.
   *
   * @return list<string>
   *   Script keys: local paths without a leading slash, or full URLs.
   */
  protected function resolvedScripts(): array {
    // The resolver caches its result, alterations included, under the
    // library_info tag. A site clears it when settings change; do the same.
    Cache::invalidateTags(['library_info']);
    $assets = AttachedAssets::createFromRenderArray(['#attached' => ['library' => static::LIBRARIES]]);
    $resolver = \Drupal::service('asset.resolver');
    $language = \Drupal::languageManager()->getCurrentLanguage();
    [$header, $footer] = $resolver->getJsAssets($assets, FALSE, $language);
    return array_keys($header + $footer);
  }

  /**
   * Returns a library's script path as the asset resolver keys it.
   *
   * @param string $name
   *   The library name in the test module.
   */
  protected function scriptOf(string $name): string {
    $library = \Drupal::service('library.discovery')->getLibraryByName('global_privacy_control_test', $name);
    $this->assertIsArray($library);
    return $library['js'][0]['data'];
  }

  /**
   * Tests that the report names exactly the scripts a page still loads.
   *
   * @param string $base_path
   *   The base path the site is installed at.
   * @param string $entry
   *   A "Disabled JavaScripts" line; {acme} stands for the script's path.
   */
  #[DataProvider('entryProvider')]
  public function testReportMatchesWhatLoads(string $base_path, string $entry): void {
    $this->installAt($base_path);
    $acme = $this->scriptOf('acme_ads');
    $northwind = $this->scriptOf('northwind_stats');
    $this->assertContains($acme, $this->resolvedScripts(), 'Nothing is blocked yet.');

    $this->config('global_privacy_control_eu_cookie_compliance.settings')
      ->set('services', ['marketing', EuCookieComplianceAdapter::UNCATEGORIZED])
      ->save();
    $this->config('eu_cookie_compliance.settings')
      ->set('method', 'categories')
      ->set('disabled_javascripts', str_replace('{acme}', $acme, $entry))
      ->save();

    $scripts = $this->resolvedScripts();
    $this->assertContains($northwind, $scripts, 'A script that is not blocked stays.');
    $finding = $this->finding();
    if ($base_path === '/') {
      $this->assertNotContains($acme, $scripts, 'At the web root EU Cookie Compliance holds the script back.');
      $this->assertNull($finding, 'Nothing is reported at the web root.');
      return;
    }
    if (in_array($acme, $scripts, TRUE)) {
      $this->assertNotNull($finding, 'A script that still loads is reported.');
      $this->assertSame('Selected scripts load anyway', (string) $finding->value);
      $this->assertStringContainsString("including visitors who send the signal: $acme.", (string) $finding->description);
    }
    else {
      // Held back, which is what EU Cookie Compliance does once fixed.
      $this->assertStringNotContainsString("signal: $acme", (string) $finding?->description);
    }
  }

  /**
   * Tests that pages EU Cookie Compliance excludes are reported.
   *
   * On a page that matches one of its "Exclude paths", EU Cookie Compliance's
   * hook_js_alter() holds back no script, so a selected category's scripts
   * run there for every visitor, GPC visitors included. Its shipped list
   * covers back-office paths only; anything a site adds is named.
   */
  public function testExcludedPathsReported(): void {
    $this->installAt('/');
    $acme = $this->scriptOf('acme_ads');
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', ['marketing'])->save();
    $this->config('eu_cookie_compliance.settings')
      ->set('method', 'categories')
      ->set('disabled_javascripts', "marketing:$acme")
      ->save();
    $shipped = (string) $this->config('eu_cookie_compliance.settings')->get('exclude_paths');
    $this->assertNotSame('', $shipped);
    $this->assertNotContains($acme, $this->resolvedScripts(), 'Held back on an ordinary page.');
    $this->assertNull($this->finding('adapter_eu_cookie_compliance_exclude_paths'), "EU Cookie Compliance's own back-office list is not reported.");

    $this->config('eu_cookie_compliance.settings')->set('exclude_paths', $shipped . "\r\n/promo/*")->save();
    \Drupal::service('path.current')->setPath('/promo/spring');
    $this->assertContains($acme, $this->resolvedScripts(), 'EU Cookie Compliance holds back nothing on an excluded page.');
    $finding = $this->finding('adapter_eu_cookie_compliance_exclude_paths');
    $this->assertNotNull($finding, 'An excluded page where selected scripts run is reported.');
    $this->assertSame(RequirementSeverity::Warning, $finding->severity);
    $this->assertStringContainsString('/promo/*', (string) $finding->description);
    $this->assertStringNotContainsString('/admin/*', (string) $finding->description);
  }

  /**
   * Returns one finding of the adapter, if it is reported.
   *
   * @param string $id
   *   The finding's ID.
   */
  protected function finding(string $id = 'adapter_eu_cookie_compliance_base_path'): ?StatusItem {
    $adapter = \Drupal::service('plugin.manager.global_privacy_control.adapter')->createInstance('eu_cookie_compliance');
    $this->assertInstanceOf(GpcAdapterInterface::class, $adapter);
    foreach ($adapter->checkStatus() as $item) {
      if ($item->id === $id) {
        return $item;
      }
    }
    return NULL;
  }

  /**
   * Provides base paths with the ways of writing a disabled script.
   *
   * @return array<string, array{string, string}>
   *   Base path and "Disabled JavaScripts" line.
   */
  public static function entryProvider(): array {
    $entries = [
      'category, relative path' => 'marketing:{acme}',
      'category, root-relative path' => 'marketing:/{acme}',
      'no category, relative path' => '{acme}',
      'no category, root-relative path' => '/{acme}',
      'among other lines' => "marketing:{acme}\r\nhttps://cdn.example.test/tag.js\r\nmarketing:https://cdn.example.test/pixel.js",
    ];
    $cases = [];
    foreach (['/', '/web/', '/acme/shop/'] as $base_path) {
      foreach ($entries as $label => $entry) {
        $cases["$base_path, $label"] = [$base_path, $entry];
      }
    }
    return $cases;
  }

}
