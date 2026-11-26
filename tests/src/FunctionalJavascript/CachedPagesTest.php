<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests enforcement on pages from the page cache and streamed by BigPipe.
 *
 * Most sites run both, as the standard profile does. The page a GPC visitor
 * gets must be the same cached page everyone gets, and still keep the
 * selected trackers off.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class CachedPagesTest extends GpcJavascriptTestBase {

  use KlaroFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'page_cache',
    'dynamic_page_cache',
    'big_pipe',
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
   * Returns how many pages the site has built since counting began.
   */
  protected function builds(): int {
    $state = $this->container->get('state');
    $state->resetCache();
    return (int) $state->get('global_privacy_control_test.builds', 0);
  }

  /**
   * Tests a GPC visitor served the page everyone else is served.
   */
  public function testFromPageCache(): void {
    $this->container->get('state')->set('global_privacy_control_test.count_builds', TRUE);
    $this->setRawCookie('klaro', $this->acceptAllCookie());

    // Warm the page cache without the signal; both trackers run.
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('acme_ads');
    $builds = $this->builds();

    // The GPC visitor's page comes from the cache without being built, and
    // the advertising tracker still stays off.
    $this->setSignal(TRUE);
    $this->drupalGet('<front>');
    $this->waitForKlaro();
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertSame($builds, $this->builds(), 'The page came from the page cache.');
    $this->assertNoAdapterError();
  }

  /**
   * Tests a signed-in GPC visitor on a page BigPipe streams.
   */
  public function testWithBigPipe(): void {
    $role = Role::load(RoleInterface::AUTHENTICATED_ID);
    $this->assertInstanceOf(Role::class, $role);
    $this->grantPermissions($role, ['use klaro']);
    // Placeholdered and never cached, so BigPipe streams it on every view.
    $this->drupalPlaceBlock('global_privacy_control_test_streamed', ['region' => 'content']);
    $account = $this->drupalCreateUser();
    $this->drupalLogin($account);
    $this->setRawCookie('klaro', $this->acceptAllCookie());
    $this->setSignal(TRUE);

    $this->drupalGet('/user/' . $account->id());
    $this->waitForKlaro();
    $this->assertNotNull($this->assertSession()->waitForElement('css', 'script[data-big-pipe-event="stop"]'), 'BigPipe streamed the page.');
    $this->assertSession()->pageTextContains('streamed-probe');
    $this->waitForTracker('northwind_stats');
    $this->assertTrackerBlocked('acme_ads', 'acme-ads.js');
    $this->assertSame('klaro', $this->getSession()->evaluateScript('document.documentElement.getAttribute("data-gpc-applied")'));
    $this->assertNoAdapterError();
  }

}
