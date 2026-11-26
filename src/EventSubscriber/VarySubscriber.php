<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\EventSubscriber;

use Drupal\global_privacy_control\PageCache\SignalResponsePolicy;
use Drupal\global_privacy_control\RequestSignal;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds "Vary: Sec-GPC" to responses that depend on the signal.
 *
 * The gpc_signal cache context bubbles up from render-cache and dynamic page
 * cache hits, so it marks a dependent response even when the helper did not
 * run on this request.
 *
 * Runs after FinishResponseSubscriber, which only adds "Vary: Cookie" when the
 * response has no Vary header yet; adding ours first would silently drop it.
 */
final class VarySubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Appends Sec-GPC to Vary when the response depends on the signal.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if ($event->getRequest()->attributes->get(RequestSignal::VARY_ATTRIBUTE) || SignalResponsePolicy::dependsOnSignal($response)) {
      $response->setVary('Sec-GPC', FALSE);
    }
  }

}
