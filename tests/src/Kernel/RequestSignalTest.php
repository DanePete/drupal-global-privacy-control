<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\global_privacy_control\AccountOptOut;
use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\global_privacy_control\Cache\Context\GpcSignalCacheContext;
use Drupal\global_privacy_control\RequestSignal;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the server-side signal helper, its cache context and account records.
 */
#[CoversClass(RequestSignal::class)]
#[CoversClass(GpcSignalCacheContext::class)]
#[CoversClass(AccountOptOut::class)]
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class RequestSignalTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['global_privacy_control']);
  }

  /**
   * Builds a request as the page cache would see it.
   *
   * @param string|null $header
   *   The Sec-GPC value, or NULL for none.
   * @param string $method
   *   The HTTP method.
   */
  protected function pushRequest(?string $header, string $method = 'GET'): Request {
    $request = Request::create('/example', $method);
    if ($header !== NULL) {
      $request->headers->set('Sec-GPC', $header);
    }
    $request->setSession(new Session(new MockArraySessionStorage()));
    \Drupal::service('request_stack')->push($request);
    return $request;
  }

  /**
   * Whether the page cache kill switch was triggered.
   */
  protected function killSwitchTriggered(Request $request): bool {
    return \Drupal::service('page_cache_kill_switch')->check(new Response(), $request) === ResponsePolicyInterface::DENY;
  }

  /**
   * Builds the helper with a page cache policy that allows caching.
   *
   * Under the command line the real policy never allows the page cache, so
   * the anonymous web request it guards is reproduced explicitly here; the
   * functional tests cover the real policy over HTTP.
   */
  protected function helperForCacheableRequests(): RequestSignal {
    $allow = new class() implements RequestPolicyInterface {

      /**
       * {@inheritdoc}
       */
      public function check(Request $request): string {
        return $request->isMethodCacheable() ? static::ALLOW : static::DENY;
      }

    };
    return new RequestSignal(
      \Drupal::service('config.factory'),
      \Drupal::service('request_stack'),
      \Drupal::service('current_user'),
      \Drupal::service(AccountOptOutInterface::class),
      \Drupal::service('page_cache_kill_switch'),
      $allow,
    );
  }

  /**
   * Tests the signal, its cacheability and the page cache protection.
   */
  public function testHasSignal(): void {
    $helper = $this->helperForCacheableRequests();

    $request = $this->pushRequest('1');
    $cacheability = new CacheableMetadata();
    $this->assertTrue($helper->hasSignal($cacheability));
    $this->assertSame(['gpc_signal'], $cacheability->getCacheContexts());
    $this->assertContains('config:global_privacy_control.settings', $cacheability->getCacheTags());
    // An anonymous GET could be stored by the page cache, which ignores
    // contexts, so it must not be stored at all.
    $this->assertTrue($this->killSwitchTriggered($request));
    $this->assertTrue($request->attributes->get(RequestSignal::VARY_ATTRIBUTE));

    $this->assertFalse($helper->hasSignal(new CacheableMetadata(), Request::create('/', 'GET', [], [], [], ['HTTP_SEC_GPC' => 'true'])));
  }

  /**
   * Tests that requests the page cache never stores do not trigger it.
   */
  public function testKillSwitchOnlyWhenCacheable(): void {
    $helper = $this->helperForCacheableRequests();
    $request = $this->pushRequest('1', 'POST');
    $this->assertTrue($helper->hasSignal(new CacheableMetadata()));
    $this->assertFalse($this->killSwitchTriggered($request));
  }

  /**
   * Tests that switching honoring off makes the helper say no.
   */
  public function testDisabled(): void {
    $this->config('global_privacy_control.settings')->set('enabled', FALSE)->save();
    $request = $this->pushRequest('1');
    $cacheability = new CacheableMetadata();
    $this->assertFalse($this->helperForCacheableRequests()->hasSignal($cacheability));
    $this->assertContains('config:global_privacy_control.settings', $cacheability->getCacheTags());
    $this->assertFalse($this->killSwitchTriggered($request));
  }

  /**
   * Tests the cache context values.
   */
  public function testCacheContext(): void {
    $context = \Drupal::service('cache_context.gpc_signal');
    $this->pushRequest('1');
    $this->assertSame('1', $context->getContext());
    $this->pushRequest('0');
    $this->assertSame('0', $context->getContext());
    $this->pushRequest(NULL);
    $this->assertSame('0', $context->getContext());
    $manager = \Drupal::service('cache_contexts_manager');
    $this->assertTrue($manager->assertValidTokens(['gpc_signal']));
    $this->assertSame(['[gpc_signal]=0'], $manager->convertTokensToKeys(['gpc_signal'])->getKeys());
    $this->pushRequest('1');
    $this->assertSame(['[gpc_signal]=1'], $manager->convertTokensToKeys(['gpc_signal'])->getKeys());
  }

  /**
   * Tests opt-outs recorded on accounts.
   */
  public function testAccountRecords(): void {
    $records = \Drupal::service(AccountOptOutInterface::class);
    $account = $this->createUser();
    $uid = (int) $account->id();
    $this->assertFalse($records->isOptedOut($uid));
    $this->assertSame(0, $records->count());

    $this->assertTrue($records->record($uid, AccountOptOutInterface::SOURCE_SIGNAL));
    $this->assertFalse($records->record($uid, AccountOptOutInterface::SOURCE_FORM), 'An existing record is kept.');
    $this->assertSame([
      'time' => \Drupal::service('datetime.time')->getRequestTime(),
      'source' => AccountOptOutInterface::SOURCE_SIGNAL,
    ], $records->getRecord($uid));
    $this->assertSame(1, $records->count());

    $this->assertFalse($records->record(0, AccountOptOutInterface::SOURCE_SIGNAL), 'Anonymous has no account to record on.');
    $this->assertFalse($records->isOptedOut(0));

    // Withdrawing ends the opt-out but keeps the request on record
    // (11 CCR § 7101), and every change invalidates the account's tag.
    $checksum = \Drupal::service('cache_tags.invalidator.checksum');
    $tags = $records->getCacheTags($uid);
    $this->assertSame(['global_privacy_control_opt_out:' . $uid], $tags);
    $before = $checksum->getCurrentChecksum($tags);
    $records->withdraw($uid);
    $this->assertGreaterThan($before, $checksum->getCurrentChecksum($tags));
    $this->assertNull($records->getRecord($uid));
    $this->assertSame(0, $records->count());
    $this->assertSame([
      'time' => \Drupal::service('datetime.time')->getRequestTime(),
      'source' => AccountOptOutInterface::SOURCE_SIGNAL,
      'withdrawn' => \Drupal::service('datetime.time')->getRequestTime(),
    ], $records->getWithdrawal($uid));

    // An administrator's record names the administrator.
    $before = $checksum->getCurrentChecksum($tags);
    $this->assertTrue($records->record($uid, AccountOptOutInterface::SOURCE_ADMIN, 1));
    $this->assertGreaterThan($before, $checksum->getCurrentChecksum($tags));
    $this->assertSame(['time', 'source', 'by'], array_keys((array) $records->getRecord($uid)));
    $this->assertSame(1, $records->getRecord($uid)['by'] ?? NULL);
    // The earlier withdrawal stays until the next one replaces it.
    $this->assertNotNull($records->getWithdrawal($uid));

    $this->expectException(\InvalidArgumentException::class);
    $records->record((int) $this->createUser()->id(), 'guess');
  }

  /**
   * Tests that a malformed stored record is treated as none.
   */
  public function testMalformedRecord(): void {
    \Drupal::service('user.data')->set('global_privacy_control', 3, 'opt_out', 'yes');
    $this->assertNull(\Drupal::service(AccountOptOutInterface::class)->getRecord(3));
  }

  /**
   * Tests that the account record counts as an opt-out, with the user context.
   */
  public function testIsOptedOutByAccount(): void {
    $account = $this->createUser();
    \Drupal::service(AccountOptOutInterface::class)->record((int) $account->id(), AccountOptOutInterface::SOURCE_FORM);
    $this->pushRequest(NULL);
    $helper = \Drupal::service('global_privacy_control.request_signal');

    $cacheability = new CacheableMetadata();
    $this->assertTrue($helper->isOptedOut($cacheability, NULL, $account));
    $this->assertEqualsCanonicalizing(['gpc_signal', 'user'], $cacheability->getCacheContexts());
    // The record's own tag, so a cached answer changes with the record.
    $this->assertContains('global_privacy_control_opt_out:' . $account->id(), $cacheability->getCacheTags());

    $other = $this->createUser();
    $this->assertFalse($helper->isOptedOut(new CacheableMetadata(), NULL, $other));

    $this->config('global_privacy_control.settings')->set('account.enabled', FALSE)->save();
    $cacheability = new CacheableMetadata();
    $this->assertFalse($helper->isOptedOut($cacheability, NULL, $account));
    $this->assertSame(['gpc_signal'], $cacheability->getCacheContexts());
  }

}
