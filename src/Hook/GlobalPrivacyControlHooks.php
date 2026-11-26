<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Hook;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Asset\AssetQueryStringInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\global_privacy_control\ClientSettings;
use Drupal\global_privacy_control\NoticeBuilder;

/**
 * Page-level hooks: the signal script, the notice, the theme hook and help.
 */
final class GlobalPrivacyControlHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\global_privacy_control\ClientSettings $clientSettings
   *   The browser settings builder.
   * @param \Drupal\global_privacy_control\NoticeBuilder $noticeBuilder
   *   The status notice builder.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list, for this module's path.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator.
   * @param \Drupal\Core\Asset\AssetQueryStringInterface $assetQueryString
   *   The asset cache-busting query string.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ClientSettings $clientSettings,
    protected NoticeBuilder $noticeBuilder,
    protected ModuleExtensionList $moduleList,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected AssetQueryStringInterface $assetQueryString,
  ) {}

  /**
   * Implements hook_page_attachments().
   *
   * The script goes on every page because the signal belongs to the browser,
   * not to any one page; it is the same for every visitor, so it caches.
   *
   * @param array<mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $cacheability = CacheableMetadata::createFromRenderArray($attachments)
      ->addCacheableDependency($this->configFactory->get('global_privacy_control.settings'));
    if ($this->clientSettings->isEnabled()) {
      $built = $this->clientSettings->build();
      $cacheability->addCacheableDependency($built['cacheability']);
      $attachments['#attached']['library'][] = 'global_privacy_control/signal';
      $attachments['#attached']['drupalSettings']['globalPrivacyControl'] = $built['settings'];
      if ($built['settings']['consentMode']) {
        $attachments['#attached']['html_head'][] = [
          $this->consentModeScript($built['settings']),
          'global_privacy_control_consent_mode',
        ];
      }
    }
    $cacheability->applyTo($attachments);
  }

  /**
   * Builds the early script that denies Consent Mode.
   *
   * Libraries print after every html_head element, and a Google tag pasted
   * into the head, or attached there by another module, would read the data
   * layer before any library ran. So the denial is an html_head script of
   * its own at a very low weight. It is a file, not inline code, so a
   * Content-Security-Policy allowing the site's own scripts allows it; it is
   * the same for every visitor, so the page still caches.
   *
   * @param array<string, mixed> $settings
   *   The browser settings.
   *
   * @return array<string, mixed>
   *   The html_tag element.
   */
  protected function consentModeScript(array $settings): array {
    $path = $this->moduleList->getPath('global_privacy_control') . '/js/gpc-consent-mode.js';
    return [
      '#type' => 'html_tag',
      '#tag' => 'script',
      '#attributes' => [
        'src' => $this->fileUrlGenerator->generateString($path) . '?' . $this->assetQueryString->get(),
        'data-gpc' => Json::encode(['accountCookie' => $settings['accountCookie']] + $settings['consentMode']),
      ],
      // Before every head element core and contrib modules usually add.
      '#weight' => -1000,
    ];
  }

  /**
   * Implements hook_page_bottom().
   *
   * @param array<mixed> $page_bottom
   *   The page bottom region.
   */
  #[Hook('page_bottom')]
  public function pageBottom(array &$page_bottom): void {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $page_bottom['global_privacy_control_notice'] = $config->get('notice.placement') === 'page_bottom'
      ? $this->noticeBuilder->build()
      : ['#cache' => ['tags' => $config->getCacheTags()]];
  }

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   Theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'global_privacy_control_notice' => [
        'variables' => [
          'honored_text' => '',
          'partial_text' => '',
          'manage_text' => '',
        ],
      ],
    ];
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.global_privacy_control') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t("Global Privacy Control (GPC) is a browser setting that asks every site not to sell or share the visitor's personal information. Laws in several jurisdictions, among them about a dozen US states, require businesses to honor it. This module reads the signal in the browser, so cached pages work for everyone, and applies it to your consent manager, Google Consent Mode and a status notice.") . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Keeping sale and sharing services off') . '</dt>';
    $output .= '<dd>' . $this->t('Enable the adapter for your consent manager (Klaro, EU Cookie Compliance or COOKiES), then choose on the <a href=":settings">settings page</a> which of its services sell or share personal information or serve targeted advertising. For a GPC visitor those services stay off, including after "Accept all", before any of their scripts run.', [':settings' => Url::fromRoute('global_privacy_control.settings')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Showing the status') . '</dt>';
    $output .= '<dd>' . $this->t('California requires a business to display whether it processed the signal. Once you switch it on, the notice ("Opt-Out Request Honored" by default) appears only to opted-out visitors, at the bottom of the page or in the "Global Privacy Control status" block.') . '</dd>';
    $output .= '<dt>' . $this->t('Remembering signed-in visitors') . '</dt>';
    $output .= '<dd>' . $this->t("When a signed-in visitor's browser sends the signal, the opt-out is recorded on their account and applies on their other devices too. People can see and change it on their account edit form.") . '</dd>';
    $output .= '<dt>' . $this->t('Checking the setup') . '</dt>';
    $output .= '<dd>' . $this->t('The <a href=":status">status report</a> and the <code>drush global-privacy-control:status</code> command list anything that would stop the signal from being honored.', [':status' => Url::fromRoute('system.status')->toString()]) . '</dd>';
    $output .= '</dl>';
    return $output;
  }

}
