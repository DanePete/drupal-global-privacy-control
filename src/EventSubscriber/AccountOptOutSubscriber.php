<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\global_privacy_control\ClientSettings;
use Drupal\global_privacy_control\RequestSignal;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records signed-in visitors' GPC opt-outs and tells their browsers.
 *
 * Recording happens on an ordinary request because browsers do not let
 * scripts set "Sec-" headers: a request carrying Sec-GPC: 1 can only come from
 * the visitor's own browser with GPC switched on, so no form or token is
 * needed to trust it, and a forged cross-site request cannot opt anyone out.
 *
 * The browser learns about the record through a session cookie that the
 * page's script reads, because the cached page itself must stay the same for
 * everyone. The account's state is kept in the session and read again from
 * the database at most once a minute, so an opt-out made on another device
 * reaches every signed-in session within a minute, at the cost of one query
 * per session per minute.
 */
final class AccountOptOutSubscriber implements EventSubscriberInterface {

  /**
   * Session key holding the account's opt-out state.
   */
  public const SESSION_KEY = 'global_privacy_control.account_opt_out';

  /**
   * Seconds a session trusts its copy of the account's state.
   */
  public const REVALIDATE_AFTER = 60;

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\global_privacy_control\AccountOptOutInterface $accountOptOut
   *   The account opt-out records.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AccountProxyInterface $currentUser,
    protected AccountOptOutInterface $accountOptOut,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After AuthenticationSubscriber (300), so the user is known, and before
    // the dynamic page cache (27), whose hits end the event: the record must
    // be made on cached pages too, and before a page is built so that the
    // page already reflects it.
    return [
      KernelEvents::REQUEST => ['onRequest', 50],
      KernelEvents::RESPONSE => ['onResponse', -50],
    ];
  }

  /**
   * Records the opt-out when a signed-in visitor's browser sends the signal.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$this->applies($request)) {
      return;
    }
    $uid = (int) $this->currentUser->id();
    if (!$this->getState($request, $uid) && RequestSignal::headerIsSet($request)) {
      $this->accountOptOut->record($uid, AccountOptOutInterface::SOURCE_SIGNAL);
      static::setState($request, $uid, TRUE, $this->time->getRequestTime());
    }
  }

  /**
   * Keeps the browser's cookie in step with the account's record.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$this->applies($request)) {
      return;
    }
    $this->syncCookie($request, $event->getResponse(), $this->getState($request, (int) $this->currentUser->id()));
  }

  /**
   * Whether the feature applies to this request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  protected function applies(Request $request): bool {
    // Only browsers with a session cookie: writing to the session of a
    // client signed in some other way (HTTP Basic, for example) would start a
    // session and send it a cookie it never asked for.
    if ($this->currentUser->isAnonymous() || !$request->hasSession() || !$request->hasPreviousSession()) {
      return FALSE;
    }
    $config = $this->configFactory->get('global_privacy_control.settings');
    return $config->get('enabled') && $config->get('account.enabled');
  }

  /**
   * Stores the account's state in the session.
   *
   * The account form calls this after changing the record, so the change
   * reaches the browser on the very next response.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request whose session to update.
   * @param int $uid
   *   The account the state belongs to.
   * @param bool $opted_out
   *   Whether the account has an opt-out record.
   * @param int $checked
   *   When the record was read, as a Unix timestamp.
   */
  public static function setState(Request $request, int $uid, bool $opted_out, int $checked): void {
    if ($request->hasSession()) {
      $request->getSession()->set(static::SESSION_KEY, ['uid' => $uid, 'opted_out' => $opted_out, 'checked' => $checked]);
    }
  }

  /**
   * Returns the account's state, reading the record at most once a minute.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param int $uid
   *   The signed-in account.
   */
  protected function getState(Request $request, int $uid): bool {
    $now = $this->time->getRequestTime();
    $state = $request->getSession()->get(static::SESSION_KEY);
    if (is_array($state) && ($state['uid'] ?? NULL) === $uid && $now - (int) ($state['checked'] ?? 0) < static::REVALIDATE_AFTER) {
      return (bool) $state['opted_out'];
    }
    $opted_out = $this->accountOptOut->isOptedOut($uid);
    static::setState($request, $uid, $opted_out, $now);
    return $opted_out;
  }

  /**
   * Sets or clears the cookie when it disagrees with the account.
   *
   * The cookie is a session cookie: it outlives sign-out until the browser
   * closes, which errs toward the opt-out a known consumer asked for.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   * @param bool $opted_out
   *   Whether the account has an opt-out record.
   */
  protected function syncCookie(Request $request, Response $response, bool $opted_out): void {
    $has_cookie = $request->cookies->get(ClientSettings::ACCOUNT_COOKIE) === '1';
    if ($opted_out === $has_cookie) {
      return;
    }
    $path = rtrim($request->getBasePath(), '/') . '/';
    if ($opted_out) {
      $response->headers->setCookie(Cookie::create(ClientSettings::ACCOUNT_COOKIE, '1', 0, $path, NULL, $request->isSecure(), FALSE, FALSE, Cookie::SAMESITE_LAX));
    }
    else {
      $response->headers->clearCookie(ClientSettings::ACCOUNT_COOKIE, $path, NULL, $request->isSecure(), FALSE, Cookie::SAMESITE_LAX);
    }
  }

}
