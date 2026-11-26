<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_eu_cookie_compliance\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Attaches the adapter wherever EU Cookie Compliance attaches its banner.
 */
final class EuCookieComplianceAdapterHooks {

  /**
   * Implements hook_page_attachments_alter().
   *
   * EU Cookie Compliance decides per request whether to attach its library
   * (excluded paths, administrators, AMP), and its script fails without its
   * settings. Following its decision, instead of attaching unconditionally,
   * keeps the adapter from ever loading its script where it chose not to.
   * Every hook_page_attachments() has run by now, so the order among alter
   * implementations does not matter.
   *
   * @param array<string, mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments): void {
    foreach ($attachments['#attached']['library'] ?? [] as $library) {
      if (is_string($library) && str_starts_with($library, 'eu_cookie_compliance/eu_cookie_compliance')) {
        $attachments['#attached']['library'][] = 'global_privacy_control_eu_cookie_compliance/adapter';
        return;
      }
    }
  }

}
