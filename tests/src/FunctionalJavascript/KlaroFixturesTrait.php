<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\FunctionalJavascript;

use Drupal\klaro\Entity\KlaroApp;

/**
 * Klaro services and helpers shared by the browser tests that use Klaro.
 */
trait KlaroFixturesTrait {

  /**
   * Creates an advertising and an analytics service with their trackers.
   *
   * The advertising one is selected by the adapter's default "advertising"
   * purpose; the analytics one is what GPC must leave alone, and serves as
   * the witness that Klaro's release pass ran.
   */
  protected function createKlaroFixtures(): void {
    $this->container->get('state')->set('global_privacy_control_test.trackers', 'libraries');
    $this->grantAnonymous(['use klaro']);

    $path = $this->container->get('extension.list.module')->getPath('global_privacy_control_test');
    KlaroApp::create([
      'id' => 'acme_ads',
      'label' => 'Acme Ads',
      'description' => 'Shows Acme advertising.',
      'status' => TRUE,
      'purposes' => ['advertising'],
      'javascripts' => [$path . '/js/acme-ads.js'],
      'weight' => 1,
    ])->save();
    KlaroApp::create([
      'id' => 'northwind_stats',
      'label' => 'Northwind Stats',
      'description' => 'Counts visits.',
      'status' => TRUE,
      'purposes' => ['analytics'],
      'javascripts' => [$path . '/js/northwind-stats.js'],
      'weight' => 2,
    ])->save();

    $this->config('klaro.settings')
      ->set('dialog_mode', 'notice')
      ->set('library.accept_all', TRUE)
      ->save();
  }

  /**
   * Builds Klaro's stored consent with every enabled service accepted.
   *
   * Klaro treats stored consent as confirmed only when it covers every
   * configured service, so the value lists them all.
   */
  protected function acceptAllCookie(): string {
    $ids = $this->container->get('entity_type.manager')->getStorage('klaro_app')->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', TRUE)
      ->execute();
    return rawurlencode((string) json_encode(array_fill_keys(array_values($ids), TRUE)));
  }

  /**
   * Waits for Klaro to have created its manager and applied consent.
   */
  protected function waitForKlaro(): void {
    $this->waitForLoad();
    $this->assertJsCondition('Drupal.behaviors.klaro && Drupal.behaviors.klaro.ready === true', 10000);
  }

  /**
   * Reads Klaro's stored consent.
   *
   * @return array<string, bool>
   *   Consent by service.
   */
  protected function storedConsent(): array {
    $raw = $this->readRawCookie('klaro');
    $this->assertNotNull($raw, 'Klaro stored its consent.');
    return json_decode(rawurldecode($raw), TRUE);
  }

}
