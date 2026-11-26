<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests opt-outs recorded on accounts and carried to other devices.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class AccountOptOutTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'dblog', 'dynamic_page_cache', 'global_privacy_control_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Returns the record for an account, read fresh from the database.
   *
   * @param int $uid
   *   The user ID.
   *
   * @return array{time: int, source: string, by?: int}|null
   *   The record.
   *
   * @phpstan-impure
   */
  protected function record(int $uid): ?array {
    return $this->container->get(AccountOptOutInterface::class)->getRecord($uid);
  }

  /**
   * Returns the Set-Cookie header lines of the last response.
   *
   * @return list<string>
   *   Header values.
   */
  protected function setCookies(): array {
    $lines = [];
    foreach ($this->getSession()->getResponseHeaders() as $name => $values) {
      if (strtolower((string) $name) === 'set-cookie') {
        array_push($lines, ...array_map('strval', (array) $values));
      }
    }
    return $lines;
  }

  /**
   * Tests recording from the signal and carrying it to a new session.
   */
  public function testSignalRecordsAndTravels(): void {
    $account = $this->drupalCreateUser();
    $uid = (int) $account->id();
    $this->drupalLogin($account);
    $this->assertNull($this->record($uid));

    // A request from a browser that sends GPC records the opt-out and tells
    // the browser through the session cookie.
    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/user/' . $uid);
    $record = $this->record($uid);
    $this->assertNotNull($record);
    $this->assertSame(AccountOptOutInterface::SOURCE_SIGNAL, $record['source']);
    $this->assertNotEmpty(array_filter($this->setCookies(), static fn (string $line): bool => str_starts_with($line, 'gpc_account_opt_out=1')));
    $this->assertSame('1', $this->getSession()->getCookie('gpc_account_opt_out'));

    // Further requests leave the record and the cookie alone.
    $this->drupalGet('/user/' . $uid);
    $this->assertSame([], array_filter($this->setCookies(), static fn (string $line): bool => str_starts_with($line, 'gpc_account_opt_out')));
    $this->assertSame($record, $this->record($uid));

    // Another device, without GPC: signing in brings the opt-out along.
    $this->drupalLogout();
    $this->getSession()->setCookie('gpc_account_opt_out', NULL);
    $this->getSession()->setRequestHeader('Sec-GPC', '0');
    $this->drupalLogin($account);
    $this->assertSame('1', $this->getSession()->getCookie('gpc_account_opt_out'));
  }

  /**
   * Tests the account form: seeing, withdrawing and making a record.
   */
  public function testAccountForm(): void {
    $account = $this->drupalCreateUser();
    $uid = (int) $account->id();
    $this->drupalLogin($account);
    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->checkboxChecked('global_privacy_control_opt_out');
    $this->assertSession()->pageTextContains('because the browser sent a Global Privacy Control signal');

    // Withdrawing from a browser without the signal clears the cookie.
    $this->getSession()->setRequestHeader('Sec-GPC', '0');
    $this->submitForm(['global_privacy_control_opt_out' => FALSE], 'Save');
    $this->assertNull($this->record($uid));
    $this->assertNull($this->getSession()->getCookie('gpc_account_opt_out'));

    // Opting out on the form records it as a form opt-out.
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->checkboxNotChecked('global_privacy_control_opt_out');
    $this->submitForm(['global_privacy_control_opt_out' => TRUE], 'Save');
    $this->assertSame(AccountOptOutInterface::SOURCE_FORM, $this->record($uid)['source'] ?? NULL);
    $this->assertSame('1', $this->getSession()->getCookie('gpc_account_opt_out'));
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->pageTextContains('on this form');
  }

  /**
   * Tests that an administrator can record an opt-out but never end one.
   *
   * Only the consumer's own consent ends an opt-out (11 CCR § 7025(c)(3),
   * § 7026(k)), and the business must be able to show who did what.
   */
  public function testAdministrators(): void {
    $member = $this->drupalCreateUser();
    $uid = (int) $member->id();
    $admin = $this->drupalCreateUser(['administer users']);
    $this->drupalLogin($admin);
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->fieldEnabled('global_privacy_control_opt_out');
    $this->submitForm(['global_privacy_control_opt_out' => TRUE], 'Save');
    $record = $this->record($uid);
    $this->assertSame(AccountOptOutInterface::SOURCE_ADMIN, $record['source'] ?? NULL);
    $this->assertSame((int) $admin->id(), $record['by'] ?? NULL);
    // The administrator's own browser is not marked: it is not their opt-out.
    $this->assertNull($this->getSession()->getCookie('gpc_account_opt_out'));

    // The log says who did what, by user ID only.
    $message = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['variables'])
      ->condition('type', 'global_privacy_control')
      ->condition('message', 'Opt-out of sale and sharing recorded for user @uid by user @by.')
      ->execute()
      ?->fetchField();
    $this->assertIsString($message);
    $this->assertSame(['@uid' => $uid, '@by' => (int) $admin->id()], unserialize($message, ['allowed_classes' => FALSE]));

    // The administrator cannot withdraw it: the box is locked, and the
    // submitted form leaves the record as it is.
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->fieldDisabled('global_privacy_control_opt_out');
    $this->assertSession()->checkboxChecked('global_privacy_control_opt_out');
    $this->assertSession()->pageTextContains('by an administrator, on request');
    $this->assertSession()->pageTextContains('Only the account holder can withdraw it.');
    $this->submitForm([], 'Save');
    $this->assertSame($record, $this->record($uid));

    // The account holder can.
    $this->drupalLogin($member);
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->fieldEnabled('global_privacy_control_opt_out');
    $this->assertSession()->pageTextContains('by an administrator, on request');
    $this->submitForm(['global_privacy_control_opt_out' => FALSE], 'Save');
    $this->assertNull($this->record($uid));
    $this->drupalGet('/user/' . $uid . '/edit');
    $this->assertSession()->pageTextContains('An earlier opt-out was withdrawn on');
    $this->assertSame(1, (int) \Drupal::database()->select('watchdog', 'w')
      ->condition('type', 'global_privacy_control')
      ->condition('message', 'Opt-out of sale and sharing withdrawn by user @uid, the account holder.')
      ->countQuery()
      ->execute()
      ?->fetchField());
  }

  /**
   * Tests that a cached render follows the record (review H2).
   *
   * The block is built once and kept by the render cache; recording or
   * withdrawing the opt-out elsewhere must still change it.
   */
  public function testRecordReachesCachedRender(): void {
    $this->drupalPlaceBlock('global_privacy_control_test_account', ['region' => 'content']);
    $account = $this->drupalCreateUser();
    $uid = (int) $account->id();
    $this->drupalLogin($account);
    $this->drupalGet('/user/' . $uid);
    $this->assertSession()->pageTextContains('account-probe: not opted out');
    // The record's tag reaches the response, so every cache holding the
    // block is invalidated with the record.
    $this->drupalGet('/user/' . $uid);
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'global_privacy_control_opt_out:' . $uid);

    // Opted out on another device.
    $this->container->get(AccountOptOutInterface::class)->record($uid, AccountOptOutInterface::SOURCE_FORM);
    $this->drupalGet('/user/' . $uid);
    $this->assertSession()->pageTextContains('account-probe: opted out');

    // And withdrawn there again.
    $this->container->get(AccountOptOutInterface::class)->withdraw($uid);
    $this->drupalGet('/user/' . $uid);
    $this->assertSession()->pageTextContains('account-probe: not opted out');
  }

  /**
   * Tests that switching the feature off stops recording and hides the form.
   */
  public function testDisabled(): void {
    $this->config('global_privacy_control.settings')->set('account.enabled', FALSE)->save();
    $account = $this->drupalCreateUser();
    $this->drupalLogin($account);
    $this->getSession()->setRequestHeader('Sec-GPC', '1');
    $this->drupalGet('/user/' . $account->id() . '/edit');
    $this->assertSession()->fieldNotExists('global_privacy_control_opt_out');
    $this->assertNull($this->record((int) $account->id()));
    $this->assertNull($this->getSession()->getCookie('gpc_account_opt_out'));
  }

}
