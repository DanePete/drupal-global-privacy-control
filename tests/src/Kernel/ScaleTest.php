<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Kernel;

use Drupal\Core\Database\Database;
use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\global_privacy_control\ClientSettings;
use Drupal\global_privacy_control\EventSubscriber\AccountOptOutSubscriber;
use Drupal\KernelTests\KernelTestBase;
use Drupal\klaro\Entity\KlaroApp;
use Drupal\klaro\Entity\KlaroPurpose;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Guards the server-side cost with query counts and time budgets.
 *
 * Set GPC_MEASURE_DIR to a writable directory to record the figures.
 */
#[CoversClass(AccountOptOutSubscriber::class)]
#[CoversClass(ClientSettings::class)]
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class ScaleTest extends KernelTestBase {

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
   * Records a measurement when asked to.
   *
   * @param string $name
   *   What was measured.
   * @param array<string, int|float> $figures
   *   The figures.
   */
  protected function record(string $name, array $figures): void {
    $dir = getenv('GPC_MEASURE_DIR');
    if (is_string($dir) && $dir !== '' && is_dir($dir)) {
      file_put_contents("$dir/$name.json", json_encode($figures, JSON_PRETTY_PRINT));
    }
  }

  /**
   * Runs the account subscriber on one request and counts its queries.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array{0: int, 1: \Symfony\Component\HttpFoundation\Response}
   *   The number of queries and the response.
   */
  protected function respond(Request $request): array {
    $kernel = \Drupal::service('http_kernel');
    $response = new Response();
    $subscriber = \Drupal::service('global_privacy_control.account_opt_out_subscriber');
    // Log only this request, so queries made by the test never count.
    $log = Database::startLog('gpc_scale');
    $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
    $count = count($log->get('gpc_scale'));
    $log->end('gpc_scale');
    return [$count, $response];
  }

  /**
   * Tests that a signed-in request reads the database once per session.
   */
  public function testAccountSubscriberQueries(): void {
    $this->setUpCurrentUser();

    // A client signed in without a session cookie (HTTP Basic, say) is left
    // alone: no query, no cookie, and no session started on its behalf.
    $api = Request::create('/');
    $api->setSession(new Session(new MockArraySessionStorage()));
    $api->headers->set('Sec-GPC', '1');
    [$api_queries, $api_response] = $this->respond($api);
    $this->assertSame(0, $api_queries);
    $this->assertSame([], $api_response->headers->getCookies());
    $this->assertFalse($api->getSession()->isStarted());
    $this->assertNull(\Drupal::service(AccountOptOutInterface::class)->getRecord((int) \Drupal::service('current_user')->id()));

    $request = Request::create('/');
    $session = new Session(new MockArraySessionStorage());
    $request->setSession($session);
    // The browser's session cookie, as a signed-in browser sends it.
    $request->cookies->set($session->getName(), 'session-id');

    [$first] = $this->respond($request);
    $this->assertLessThanOrEqual(1, $first, 'The first response reads the record once.');
    [$second, $response] = $this->respond($request);
    $this->assertSame(0, $second, 'Later responses read nothing.');
    $this->assertSame([], $response->headers->getCookies(), 'No opt-out, no cookie.');

    // A signal records once, then the session knows.
    $request->headers->set('Sec-GPC', '1');
    [$recording, $response] = $this->respond($request);
    $this->assertGreaterThan(0, $recording);
    $this->assertSame(ClientSettings::ACCOUNT_COOKIE, $response->headers->getCookies()[0]->getName());
    $this->assertNotNull(\Drupal::service(AccountOptOutInterface::class)->getRecord((int) \Drupal::service('current_user')->id()));
    $request->cookies->set(ClientSettings::ACCOUNT_COOKIE, '1');
    [$after] = $this->respond($request);
    $this->assertSame(0, $after);

    $this->record('account-subscriber-queries', [
      'first' => $first,
      'steady' => $second,
      'recording' => $recording,
      'after' => $after,
    ]);
  }

  /**
   * Tests that a change made on another device reaches a live session.
   *
   * California allows at most 15 business days, and asks for immediate effect
   * where the technology allows it (11 CCR § 7026(f)); a session trusts its
   * copy of the record for a minute only.
   */
  public function testAccountChangeReachesOtherSessions(): void {
    $this->setUpCurrentUser();
    $uid = (int) \Drupal::service('current_user')->id();
    $records = \Drupal::service(AccountOptOutInterface::class);
    $now = \Drupal::service('datetime.time')->getRequestTime();

    // Device B: signed in, no opt-out, no signal.
    $request = Request::create('/');
    $session = new Session(new MockArraySessionStorage());
    $request->setSession($session);
    $request->cookies->set($session->getName(), 'session-id');
    [, $response] = $this->respond($request);
    $this->assertSame([], $response->headers->getCookies());

    // Device A opts out. Within the minute, device B's session still has its
    // copy and reads nothing.
    $records->record($uid, AccountOptOutInterface::SOURCE_SIGNAL);
    [$queries, $response] = $this->respond($request);
    $this->assertSame(0, $queries);
    $this->assertSame([], $response->headers->getCookies());

    // A minute on, device B reads the record again and gets the cookie.
    $age = static function (Session $session, int $now): void {
      $state = $session->get(AccountOptOutSubscriber::SESSION_KEY);
      $state['checked'] = $now - AccountOptOutSubscriber::REVALIDATE_AFTER;
      $session->set(AccountOptOutSubscriber::SESSION_KEY, $state);
    };
    $age($session, $now);
    [$queries, $response] = $this->respond($request);
    $this->assertSame(1, $queries);
    $cookies = $response->headers->getCookies();
    $this->assertCount(1, $cookies);
    $this->assertSame(ClientSettings::ACCOUNT_COOKIE, $cookies[0]->getName());
    $this->assertSame('1', $cookies[0]->getValue());
    $request->cookies->set(ClientSettings::ACCOUNT_COOKIE, '1');

    // Withdrawn on device A: a minute later device B's cookie is cleared.
    $records->withdraw($uid);
    $age($session, $now);
    [, $response] = $this->respond($request);
    $cookies = $response->headers->getCookies();
    $this->assertCount(1, $cookies);
    $this->assertTrue($cookies[0]->isCleared());
  }

  /**
   * Tests the browser settings with 500 Klaro services stay cheap.
   */
  public function testClientSettingsWithManyServices(): void {
    \Drupal::service('module_installer')->install(['klaro', 'global_privacy_control_klaro']);
    for ($p = 0; $p < 20; $p++) {
      KlaroPurpose::create(['id' => "purpose_$p", 'label' => "Purpose $p", 'weight' => $p])->save();
    }
    for ($i = 0; $i < 500; $i++) {
      KlaroApp::create([
        'id' => "service_$i",
        'label' => "Service $i",
        'status' => TRUE,
        'purposes' => ['purpose_' . ($i % 20)],
        'weight' => $i,
      ])->save();
    }
    $this->config('global_privacy_control_klaro.settings')
      ->set('groups', array_map(static fn (int $p): string => "purpose_$p", range(0, 9)))
      ->set('services', ['service_19'])
      ->save();

    $settings = \Drupal::service(ClientSettings::class);
    $start = hrtime(TRUE);
    $cold = $settings->build();
    $cold_ms = (hrtime(TRUE) - $start) / 1e6;
    $start = hrtime(TRUE);
    $warm = $settings->build();
    $warm_ms = (hrtime(TRUE) - $start) / 1e6;

    // Ten purposes of twenty cover half the services, plus one picked alone.
    $this->assertCount(251, $cold['settings']['adapters']['klaro']['blocked']);
    $this->assertSame($cold['settings'], $warm['settings']);
    // Generous budgets: the measured figures are a fraction of these.
    $this->assertLessThan(2000, $cold_ms);
    $this->assertLessThan(500, $warm_ms);
    $this->record('client-settings-500-services', [
      'cold_ms' => round($cold_ms, 2),
      'warm_ms' => round($warm_ms, 2),
      'blocked' => count($cold['settings']['adapters']['klaro']['blocked']),
      'json_bytes' => strlen((string) json_encode($cold['settings'])),
    ]);
  }

}
