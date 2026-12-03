<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\eu_cookie_compliance\Entity\CookieCategory;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\global_privacy_control\Traits\ConsentManagerTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the notice is left out where a consent manager is switched off.
 *
 * On those pages the selected services run for every visitor, so "Opt-Out
 * Request Honored" would not be true. The decision depends on the page only:
 * these tests also check that the page cache keeps each page's own answer.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class NoticeWithheldTest extends BrowserTestBase {

  use ConsentManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['dblog', 'page_cache', 'dynamic_page_cache', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->save();
  }

  /**
   * Installs modules on the site under test.
   *
   * @param list<string> $modules
   *   Module names.
   */
  protected function enable(array $modules): void {
    \Drupal::service('module_installer')->install($modules);
    $this->rebuildAll();
  }

  /**
   * Asserts whether the page carries the notice.
   *
   * @param bool $expected
   *   Whether the notice is expected.
   * @param string $message
   *   What is being checked.
   */
  protected function assertNotice(bool $expected, string $message): void {
    $count = count($this->getSession()->getPage()->findAll('css', '[data-gpc-notice]'));
    $this->assertSame($expected ? 1 : 0, $count, $message);
  }

  /**
   * Counts the log lines about a withheld notice.
   */
  protected function withheldLogLines(): int {
    return (int) \Drupal::database()->select('watchdog', 'w')
      ->condition('w.type', 'global_privacy_control')
      ->condition('w.message', 'Status notice withheld%', 'LIKE')
      ->countQuery()
      ->execute()
      ?->fetchField();
  }

  /**
   * Tests Klaro's "disable" URLs.
   */
  public function testKlaroDisabledUrl(): void {
    $this->enable(['klaro', 'global_privacy_control_klaro']);
    // Klaro wraps each pattern in slashes and matches it against the request
    // URI, query string included.
    $this->config('klaro.settings')->set('disable_urls', ['promo='])->save();

    $this->drupalGet('/user/login');
    $this->assertNotice(TRUE, 'Shown where Klaro is active.');
    $this->drupalGet('/user/login', ['query' => ['promo' => 'spring']]);
    $this->assertNotice(FALSE, 'Withheld where Klaro is switched off.');
    // Each URL keeps its own answer in the page cache.
    $this->drupalGet('/user/login');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertNotice(TRUE, 'Still shown, from the page cache.');
    $this->drupalGet('/user/login', ['query' => ['promo' => 'spring']]);
    $this->assertNotice(FALSE, 'Still withheld, from the page cache.');
    $this->drupalGet('/user/login', ['query' => ['promo' => 'autumn']]);
    $this->assertNotice(FALSE, 'Withheld on another matching URL.');
    $this->assertSame(1, $this->withheldLogLines(), 'The reason is logged once.');

    // For a signed-in visitor too, through the dynamic page cache.
    $this->drupalLogin($this->drupalCreateUser());
    $this->drupalGet('/user/password', ['query' => ['promo' => 'spring']]);
    $this->assertNotice(FALSE, 'Withheld for a signed-in visitor.');
    $this->drupalGet('/user/password');
    $this->assertNotice(TRUE, 'Shown for a signed-in visitor.');
    $this->drupalGet('/user/password', ['query' => ['promo' => 'spring']]);
    $this->assertNotice(FALSE, 'Still withheld from the dynamic page cache.');
    $this->drupalLogout();

    // Without patterns the notice is back, at once.
    $this->config('klaro.settings')->set('disable_urls', [])->save();
    $this->drupalGet('/user/login', ['query' => ['promo' => 'spring']]);
    $this->assertNotice(TRUE, 'Shown again once Klaro is active there.');
  }

  /**
   * Tests EU Cookie Compliance's "Exclude paths".
   */
  public function testEuCookieComplianceExcludedPath(): void {
    static::skipWithoutConsentManager('eu_cookie_compliance');
    $this->enable(['eu_cookie_compliance', 'global_privacy_control_eu_cookie_compliance']);
    CookieCategory::create([
      'id' => 'marketing',
      'label' => 'Marketing',
      'checkbox_default_state' => 'unchecked',
    ])->save();
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', ['marketing'])->save();
    $shipped = (string) $this->config('eu_cookie_compliance.settings')->get('exclude_paths');
    $this->config('eu_cookie_compliance.settings')->set('exclude_paths', $shipped . "\r\n/user/password")->save();

    $this->drupalGet('/user/login');
    $this->assertNotice(TRUE, 'Shown where EU Cookie Compliance holds scripts back.');
    $this->drupalGet('/user/password');
    $this->assertNotice(FALSE, 'Withheld on an excluded path.');
    $this->drupalGet('/user/password');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertNotice(FALSE, 'Still withheld, from the page cache.');
    $this->drupalGet('/user/login');
    $this->assertNotice(TRUE, 'Still shown on the other page.');
    $this->assertSame(1, $this->withheldLogLines(), 'The reason is logged once.');

    // With nothing selected there is no claim to protect, and the status
    // report flags the empty selection instead.
    $this->config('global_privacy_control_eu_cookie_compliance.settings')->set('services', [])->save();
    $this->drupalGet('/user/password');
    $this->assertNotice(TRUE, 'Not withheld when nothing is selected.');
  }

}
