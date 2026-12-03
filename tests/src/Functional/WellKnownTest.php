<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests /.well-known/gpc.json against the GPC specification.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class WellKnownTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the resource, its caching and switching it off.
   */
  public function testResource(): void {
    // Not served until the site switches it on: it is a public statement.
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(404);

    $this->config('global_privacy_control.settings')
      ->set('well_known.enabled', TRUE)
      ->set('well_known.last_update', '2026-11-01')
      ->save();

    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('Content-Type', 'application/json');
    $this->assertSession()->responseHeaderEquals('Access-Control-Allow-Origin', '*');
    $this->assertSame(['gpc' => TRUE, 'lastUpdate' => '2026-11-01'], json_decode($this->getSession()->getPage()->getContent(), TRUE));
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'config:global_privacy_control.settings');
    // The same for every visitor, so the page cache serves it.
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    // A change is visible at once.
    $this->config('global_privacy_control.settings')->set('well_known.last_update', '')->save();
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSame(['gpc' => TRUE], json_decode($this->getSession()->getPage()->getContent(), TRUE));

    $this->config('global_privacy_control.settings')->set('well_known.enabled', FALSE)->save();
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(404);

    // Switching it back on is not hidden behind a cached 404.
    $this->config('global_privacy_control.settings')->set('well_known.enabled', TRUE)->save();
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(200);

    // Honoring switched off withdraws the statement too.
    $this->config('global_privacy_control.settings')->set('enabled', FALSE)->save();
    $this->drupalGet('/.well-known/gpc.json');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Tests the policy served to decoupled front ends.
   */
  public function testPolicy(): void {
    $this->drupalGet('/global-privacy-control/policy.json');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('Content-Type', 'application/json');
    $policy = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame([
      'enabled' => TRUE,
      'accountCookie' => 'gpc_account_opt_out',
      'consentMode' => [
        'dataLayer' => 'dataLayer',
        'types' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
        'adsDataRedaction' => TRUE,
        'restrictedDataProcessing' => TRUE,
      ],
      'adapters' => [],
      'notice' => [
        'enabled' => FALSE,
        'honoredText' => 'Opt-Out Request Honored',
        'partialText' => 'Opt-Out Request Honored, except for services you allowed',
        'manageText' => 'Manage privacy preferences',
      ],
    ], $policy);
    // The same for everyone, so cached; and a change shows at once.
    $this->drupalGet('/global-privacy-control/policy.json');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->config('global_privacy_control.settings')->set('notice.honored_text', 'Request honored')->save();
    $this->drupalGet('/global-privacy-control/policy.json');
    $this->assertSame('Request honored', json_decode($this->getSession()->getPage()->getContent(), TRUE)['notice']['honoredText']);

    $this->config('global_privacy_control.settings')->set('enabled', FALSE)->save();
    $this->drupalGet('/global-privacy-control/policy.json');
    $this->assertSame(['enabled' => FALSE], json_decode($this->getSession()->getPage()->getContent(), TRUE));
  }

  /**
   * Tests the resource where every language has a URL prefix.
   *
   * User agents ask for /.well-known/gpc.json with no language prefix, so it
   * must be served there, with the same content, even when the default
   * language has a prefix.
   */
  public function testLanguagePrefixes(): void {
    \Drupal::service('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')->set('url.prefixes', ['en' => 'en', 'fr' => 'fr'])->save();
    $this->config('global_privacy_control.settings')
      ->set('well_known.enabled', TRUE)
      ->set('well_known.last_update', '2026-11-01')
      ->save();
    $this->rebuildAll();

    // Absolute URLs, so no outbound path processing adds a prefix.
    foreach (['', '/en', '/fr'] as $prefix) {
      $this->drupalGet($this->baseUrl . $prefix . '/.well-known/gpc.json');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSame($this->baseUrl . $prefix . '/.well-known/gpc.json', $this->getUrl(), 'Not redirected.');
      $this->assertSame(['gpc' => TRUE, 'lastUpdate' => '2026-11-01'], json_decode($this->getSession()->getPage()->getContent(), TRUE));
    }
  }

  /**
   * Tests that only GET and HEAD are answered.
   */
  public function testMethods(): void {
    $this->config('global_privacy_control.settings')->set('well_known.enabled', TRUE)->save();
    $client = $this->getHttpClient();
    $url = $this->buildUrl('/.well-known/gpc.json');
    $head = $client->request('HEAD', $url, ['http_errors' => FALSE]);
    $this->assertSame(200, $head->getStatusCode());
    $this->assertSame('', (string) $head->getBody());
    $post = $client->request('POST', $url, ['http_errors' => FALSE]);
    $this->assertSame(405, $post->getStatusCode());
  }

}
