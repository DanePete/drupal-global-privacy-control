<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_test\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;
use Drupal\Core\State\StateInterface;

/**
 * Simulates the browser signal and adds fake trackers to every page.
 */
final class TestHooks {

  /**
   * Defines navigator.globalPrivacyControl from a cookie, before all scripts.
   *
   * A cookie, rather than a server-side switch, keeps the page identical for
   * every request, exactly like production: only the browser differs.
   */
  public const SIGNAL_SCRIPT = <<<'JS'
(function () {
  var on = document.cookie.split(';').some(function (part) {
    return part.trim() === 'gpc_test_signal=1';
  });
  Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', {
    configurable: true,
    get: function () { return on; }
  });
  window.gpcTestTrackers = window.gpcTestTrackers || [];
}());
JS;

  /**
   * A Google tag pasted into the head, as many sites have one.
   *
   * It records what the data layer held when it ran, then grants consent and
   * configures a tag, as a tag set up for visitors outside the US would.
   */
  public const HEAD_TAG_SCRIPT = <<<'JS'
(function () {
  window.dataLayer = window.dataLayer || [];
  window.gpcTestHeadTagSaw = window.dataLayer.map(function (entry) {
    return Object.prototype.toString.call(entry) === '[object Arguments]' ? Array.prototype.slice.call(entry) : entry;
  });
  function gtag() { window.dataLayer.push(arguments); }
  gtag('consent', 'default', { ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', analytics_storage: 'granted' });
  gtag('config', 'G-EXAMPLE');
}());
JS;

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list.
   */
  public function __construct(
    protected StateInterface $state,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_page_attachments().
   *
   * @param array<string, mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $attachments['#attached']['html_head'][] = [
      [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#value' => Markup::create(static::SIGNAL_SCRIPT),
        // Before everything, the module's own Consent Mode script included,
        // as a browser's own navigator.globalPrivacyControl would be.
        '#weight' => -10000,
      ],
      'global_privacy_control_test_signal',
    ];

    if ($this->state->get('global_privacy_control_test.count_builds', FALSE)) {
      // A page served from the page cache never gets here, so the count
      // tells a test whether the page it saw was cached.
      $this->state->set('global_privacy_control_test.builds', (int) $this->state->get('global_privacy_control_test.builds', 0) + 1);
    }

    if ($this->state->get('global_privacy_control_test.head_tag', FALSE)) {
      $attachments['#attached']['html_head'][] = [
        [
          '#type' => 'html_tag',
          '#tag' => 'script',
          '#value' => Markup::create(static::HEAD_TAG_SCRIPT),
          '#weight' => -10,
        ],
        'global_privacy_control_test_head_tag',
      ];
    }

    if ($this->state->get('global_privacy_control_test.head_tracker', FALSE)) {
      // A tracker another module attaches to the head, which consent
      // managers know by its attachment identifier.
      $attachments['#attached']['html_head'][] = [
        [
          '#type' => 'html_tag',
          '#tag' => 'script',
          '#attributes' => [
            'src' => base_path() . $this->moduleList->getPath('global_privacy_control_test') . '/js/acme-ads.js',
          ],
          '#value' => '',
        ],
        'global_privacy_control_test_head_acme_ads',
      ];
    }

    $trackers = $this->state->get('global_privacy_control_test.trackers', 'none');
    if ($trackers === 'libraries') {
      // Blocked by the consent manager's own server-side rules (Klaro's
      // javascripts patterns, EU Cookie Compliance's disabled scripts).
      $attachments['#attached']['library'][] = 'global_privacy_control_test/acme_ads';
      $attachments['#attached']['library'][] = 'global_privacy_control_test/northwind_stats';
    }
    elseif ($trackers === 'knocked_out') {
      // Knocked out the way COOKiES service modules do it.
      $base = base_path() . $this->moduleList->getPath('global_privacy_control_test') . '/js/';
      foreach (['acme_ads' => 'acme-ads.js', 'northwind_stats' => 'northwind-stats.js'] as $id => $file) {
        $attachments['#attached']['html_head'][] = [
          [
            '#type' => 'html_tag',
            '#tag' => 'script',
            '#attributes' => [
              'type' => 'text/plain',
              'id' => 'gpc_test_' . $id,
              'data-src' => $base . $file,
            ],
            '#value' => '',
          ],
          'global_privacy_control_test_' . $id,
        ];
      }
      $attachments['#attached']['library'][] = 'global_privacy_control_test/cookies_activation';
    }

    if ($this->state->get('global_privacy_control_test.fake_gtag', FALSE)) {
      $attachments['#attached']['library'][] = 'global_privacy_control_test/fake_gtag';
    }

    $drift = $this->state->get('global_privacy_control_test.drift');
    if ($drift === 'klaro') {
      $attachments['#attached']['library'][] = 'global_privacy_control_test/klaro_drift';
    }
    elseif ($drift === 'eucc') {
      $attachments['#attached']['library'][] = 'global_privacy_control_test/eucc_restore';
    }
  }

  /**
   * Implements hook_library_info_alter().
   *
   * Puts the namespace-hiding script between EU Cookie Compliance's own and
   * the adapter, for the library drift test.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The extension's libraries.
   * @param string $extension
   *   The extension.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension === 'global_privacy_control_eu_cookie_compliance' && isset($libraries['adapter']) && $this->state->get('global_privacy_control_test.drift') === 'eucc') {
      $libraries['adapter']['dependencies'][] = 'global_privacy_control_test/eucc_hide';
    }
  }

}
