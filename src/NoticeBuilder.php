<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Builds the "Opt-Out Request Honored" status notice.
 *
 * The notice is rendered for everyone, hidden, and revealed by the browser
 * when the visitor is opted out. Rendering it only for GPC visitors would
 * need the server to vary cached pages on the signal.
 *
 * It is plain inline text, never a dialog: California lets a business that
 * processes the signal in a "frictionless manner" display whether the visitor
 * opted out, and nothing else (11 CCR § 7025(f)(3)).
 *
 * It is left out of pages where a consent manager is switched off, because
 * there the selected services run and the notice would not be true. That
 * depends on the page only, so pages stay the same for everyone at a URL.
 */
class NoticeBuilder {

  /**
   * Constructs the builder.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\global_privacy_control\GpcAdapterManager $adapterManager
   *   The adapter plugin manager.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match, named in the log.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache that remembers which reasons have been logged.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected GpcAdapterManager $adapterManager,
    protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'logger.channel.global_privacy_control')]
    protected LoggerInterface $logger,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Builds the notice render array.
   *
   * @return array<string, mixed>
   *   A render array; empty apart from cache metadata when the notice is off
   *   or withheld on this page.
   */
  public function build(): array {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $cacheability = CacheableMetadata::createFromObject($config);
    $build = [];
    if ($config->get('enabled') && $config->get('notice.enabled') && $this->pageGap($cacheability) === NULL) {
      $build = [
        '#theme' => 'global_privacy_control_notice',
        '#honored_text' => (string) $config->get('notice.honored_text'),
        '#partial_text' => (string) $config->get('notice.partial_text'),
        '#manage_text' => (string) $config->get('notice.manage_text'),
        '#attached' => ['library' => ['global_privacy_control/notice']],
      ];
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Returns why a consent manager is switched off on this page, if one is.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Receives what the answer depends on.
   *
   * @return string|null
   *   The first adapter's reason, or NULL.
   */
  protected function pageGap(CacheableMetadata $cacheability): ?string {
    foreach ($this->adapterManager->getAdapters() as $adapter) {
      if (!$adapter instanceof PageEnforcementInterface) {
        continue;
      }
      $reason = $adapter->getPageGap($cacheability);
      if ($reason !== NULL) {
        $this->logOnce($reason);
        return $reason;
      }
    }
    return NULL;
  }

  /**
   * Logs a withheld notice once per reason and route.
   *
   * The notice is built on cache misses only, but a pattern can match many
   * URLs; remembering what was logged keeps the log to one line per kind of
   * page until the caches are cleared.
   *
   * @param string $reason
   *   The adapter's reason.
   */
  protected function logOnce(string $reason): void {
    $route = (string) ($this->routeMatch->getRouteName() ?? '');
    $cid = 'global_privacy_control:notice_withheld:' . $reason . ':' . $route;
    if ($this->cache->get($cid) !== FALSE) {
      return;
    }
    $this->cache->set($cid, TRUE);
    // The route name only: no URL, so nothing about the visitor is logged.
    $this->logger->notice('Status notice withheld on route @route: @reason. The consent manager is switched off on such pages, so the notice would not be true there.', [
      '@route' => $route !== '' ? $route : '-',
      '@reason' => $reason,
    ]);
  }

}
