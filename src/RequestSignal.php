<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Reads the GPC signal on the server.
 */
class RequestSignal implements RequestSignalInterface {

  /**
   * Request attribute set once the signal has been read for the request.
   *
   * VarySubscriber turns it into "Vary: Sec-GPC" on the response.
   */
  public const VARY_ATTRIBUTE = '_global_privacy_control_vary';

  /**
   * Constructs the service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\global_privacy_control\AccountOptOutInterface $accountOptOut
   *   The account opt-out records.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   The page cache kill switch.
   * @param \Drupal\Core\PageCache\RequestPolicyInterface $pageCacheRequestPolicy
   *   The policy that decides whether the page cache may store a request.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected RequestStack $requestStack,
    protected AccountProxyInterface $currentUser,
    protected AccountOptOutInterface $accountOptOut,
    #[Autowire(service: 'page_cache_kill_switch')]
    protected KillSwitch $pageCacheKillSwitch,
    #[Autowire(service: 'page_cache_request_policy')]
    protected RequestPolicyInterface $pageCacheRequestPolicy,
  ) {}

  /**
   * Whether a request carries a valid Sec-GPC header.
   *
   * A field value other than exactly "1" means no signal. When the header is
   * repeated, the specification (W3C GPC, section 3.3) counts it as a signal
   * if any one of them is "1". Web servers join repeated headers into one
   * comma-separated value, so each comma-separated part is checked.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  public static function headerIsSet(Request $request): bool {
    foreach ($request->headers->all('sec-gpc') as $value) {
      foreach (explode(',', (string) $value) as $part) {
        if (trim($part) === '1') {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function hasSignal(RefinableCacheableDependencyInterface $cacheability, ?Request $request = NULL): bool {
    $request ??= $this->requestStack->getCurrentRequest();
    $config = $this->configFactory->get('global_privacy_control.settings');
    $cacheability->addCacheableDependency($config);
    if (!$config->get('enabled') || $request === NULL) {
      return FALSE;
    }
    $cacheability->addCacheContexts(['gpc_signal']);
    $this->protect($request);
    return static::headerIsSet($request);
  }

  /**
   * {@inheritdoc}
   */
  public function isOptedOut(RefinableCacheableDependencyInterface $cacheability, ?Request $request = NULL, ?AccountInterface $account = NULL): bool {
    if ($this->hasSignal($cacheability, $request)) {
      return TRUE;
    }
    $config = $this->configFactory->get('global_privacy_control.settings');
    if (!$config->get('enabled') || !$config->get('account.enabled')) {
      return FALSE;
    }
    $account ??= $this->currentUser;
    $cacheability->addCacheContexts(['user']);
    if (!$account->isAuthenticated()) {
      return FALSE;
    }
    // Recording or withdrawing an opt-out invalidates this tag, so nothing
    // cached keeps the old answer.
    $cacheability->addCacheTags($this->accountOptOut->getCacheTags((int) $account->id()));
    return $this->accountOptOut->isOptedOut((int) $account->id());
  }

  /**
   * Keeps a signal-dependent response out of shared caches, at first sight.
   *
   * The anonymous page cache keys on the URL only, so a response that depends
   * on the header must not be stored there at all. This catches the request on
   * which the helper runs. A later request served from the render cache never
   * runs it, so SignalResponsePolicy and VarySubscriber also act on the
   * gpc_signal cache context the response carries, wherever it came from.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request whose response depends on the signal.
   */
  protected function protect(Request $request): void {
    $request->attributes->set(static::VARY_ATTRIBUTE, TRUE);
    if ($this->pageCacheRequestPolicy->check($request) === RequestPolicyInterface::ALLOW) {
      $this->pageCacheKillSwitch->trigger();
    }
  }

}
