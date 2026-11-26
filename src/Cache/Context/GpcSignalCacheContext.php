<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Cache\Context;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\global_privacy_control\RequestSignal;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Varies on whether the request carries a valid Sec-GPC header.
 *
 * Cache context ID: 'gpc_signal'.
 *
 * The context has two values, signal or none, following the GPC
 * specification's rule for which header values count (see
 * RequestSignal::headerIsSet()), instead of headers:Sec-GPC's one value per
 * distinct header string.
 *
 * A response carrying this context is never stored by the anonymous page
 * cache (SignalResponsePolicy) and is sent with "Vary: Sec-GPC".
 */
final class GpcSignalCacheContext implements CacheContextInterface {

  /**
   * Constructs the cache context.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel(): TranslatableMarkup {
    return new TranslatableMarkup('Global Privacy Control signal');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext(): string {
    $request = $this->requestStack->getCurrentRequest();
    return $request !== NULL && RequestSignal::headerIsSet($request) ? '1' : '0';
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return new CacheableMetadata();
  }

}
