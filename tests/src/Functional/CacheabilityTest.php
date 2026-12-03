<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that pages never vary on the signal, and the helper's protection.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class CacheabilityTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'page_cache', 'dynamic_page_cache', 'global_privacy_control_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Returns every Vary value of the last response, however many lines.
   *
   * The web server may add its own Vary line (Accept-Encoding) beside
   * Drupal's.
   */
  protected function vary(): string {
    $values = [];
    foreach ($this->getSession()->getResponseHeaders() as $name => $lines) {
      if (strtolower((string) $name) === 'vary') {
        array_push($values, ...array_map('strval', (array) $lines));
      }
    }
    return implode(', ', $values);
  }

  /**
   * Tests that ordinary pages are identical with and without the signal.
   *
   * This is the module's central promise for cached sites: a visitor with
   * GPC gets the very same cached page as everyone else.
   */
  public function testPagesDoNotVary(): void {
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->save();
    $this->drupalGet('/user/login');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $without = $this->getSession()->getPage()->getContent();
    $this->assertStringContainsString('"globalPrivacyControl":', $without);
    $this->assertStringContainsString('global_privacy_control/js/gpc.js', $without);
    $this->assertStringContainsString('data-gpc-notice', $without);
    $this->assertStringNotContainsString('Sec-GPC', $this->vary());

    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/user/login');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSame($without, $this->getSession()->getPage()->getContent());
  }

  /**
   * Tests the helper inside a block that the render cache keeps.
   *
   * The block is rendered once and served from the render cache afterwards,
   * so the helper does not run again; the page must still never reach the
   * page cache, and a GPC visitor must get the signal variant (review H1).
   */
  public function testHelperInRenderCachedBlock(): void {
    $this->drupalPlaceBlock('global_privacy_control_test_signal', [
      'region' => 'content',
      'visibility' => [
        'request_path' => [
          'id' => 'request_path',
          'pages' => '/user/login',
          'negate' => FALSE,
        ],
      ],
    ]);

    // 1: the block is built and the helper runs.
    $this->drupalGet('/user/login');
    $this->assertSession()->pageTextContains('signal-probe: no signal');
    $this->assertStringContainsString('Sec-GPC', $this->vary());
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));

    // 2: the block comes from the render cache and the helper does not run;
    // the page still stays out of the page cache and still varies.
    $this->drupalGet('/user/login');
    $this->assertSession()->pageTextContains('signal-probe: no signal');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->assertStringContainsString('Sec-GPC', $this->vary());
    // Shared caches that ignore Vary (several CDNs do) must not store it
    // either: the response is private and not cacheable.
    $cache_control = (string) $this->getSession()->getResponseHeader('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('no-cache', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);

    // 3: a GPC visitor gets the signal variant, not the cached one.
    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/user/login');
    $this->assertSession()->pageTextContains('signal-probe: signal');
    $this->assertSession()->pageTextNotContains('signal-probe: no signal');

    // 4: and the next visitor without it gets the other variant back.
    $this->getSession()->setRequestHeader('Sec-GPC', '0');
    $this->drupalGet('/user/login');
    $this->assertSession()->pageTextContains('signal-probe: no signal');

    // A page without the block, on the same site, is still cached and does
    // not vary.
    $this->drupalGet('/user/password');
    $this->drupalGet('/user/password');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertStringNotContainsString('Sec-GPC', $this->vary());
  }

  /**
   * Tests the server-side helper on a page that depends on the signal.
   */
  public function testServerSideHelper(): void {
    $this->drupalGet('/gpc-test/server-signal');
    $this->assertSession()->pageTextContains('gpc-server: not opted out');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->assertStringContainsString('Sec-GPC', $this->vary());
    $this->assertStringContainsString('no-cache', (string) $this->getSession()->getResponseHeader('Cache-Control'));

    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/gpc-test/server-signal');
    $this->assertSession()->pageTextContains('gpc-server: opted out');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));

    // Anything but exactly "1" is no signal.
    $this->getSession()->setRequestHeader('Sec-GPC', 'true');
    $this->drupalGet('/gpc-test/server-signal');
    $this->assertSession()->pageTextContains('gpc-server: not opted out');

    // A signed-in visitor's page varies by context in the dynamic page cache
    // instead, and each variant is right.
    $this->getSession()->setRequestHeader('Sec-GPC', '0');
    $this->drupalLogin($this->drupalCreateUser());
    $this->drupalGet('/gpc-test/server-signal');
    $this->assertSession()->pageTextContains('gpc-server: not opted out');
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Contexts', 'gpc_signal');
    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/gpc-test/server-signal');
    $this->assertSession()->pageTextContains('gpc-server: opted out');
  }

}
