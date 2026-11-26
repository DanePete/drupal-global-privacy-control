<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

/**
 * Stores opt-outs of sale and sharing against user accounts.
 *
 * California's regulations treat the GPC signal as an opt-out for the
 * consumer, not just the browser, when the business knows who the consumer is
 * (11 CCR § 7025(c)(1)), and say that a later visit without the signal is not
 * consent (§ 7025(c)(5)). A record on the account carries the opt-out to the
 * person's other devices.
 *
 * Anything that renders or decides on a record must add getCacheTags(): every
 * change invalidates them.
 */
interface AccountOptOutInterface {

  /**
   * The record was made because the browser sent the GPC signal.
   */
  public const SOURCE_SIGNAL = 'signal';

  /**
   * The account holder made the record on the account form.
   */
  public const SOURCE_FORM = 'form';

  /**
   * An administrator made the record on the account holder's behalf.
   */
  public const SOURCE_ADMIN = 'admin';

  /**
   * Whether the account has an opt-out record.
   *
   * @param int $uid
   *   The user ID.
   *
   * @phpstan-impure
   */
  public function isOptedOut(int $uid): bool;

  /**
   * Returns the opt-out record.
   *
   * @param int $uid
   *   The user ID.
   *
   * @return array{time: int, source: string, by?: int}|null
   *   When and how the opt-out was recorded, and by whom when an
   *   administrator recorded it; NULL when there is none.
   *
   * @phpstan-impure
   */
  public function getRecord(int $uid): ?array;

  /**
   * Returns the last withdrawn opt-out, kept as a record of the request.
   *
   * @param int $uid
   *   The user ID.
   *
   * @return array{time: int, source: string, by?: int, withdrawn: int}|null
   *   The withdrawn record with the time it was withdrawn, or NULL.
   *
   * @phpstan-impure
   */
  public function getWithdrawal(int $uid): ?array;

  /**
   * Records an opt-out. An existing record is kept as it is.
   *
   * @param int $uid
   *   The user ID; 0 is ignored.
   * @param string $source
   *   One of the SOURCE_* constants.
   * @param int|null $by
   *   (optional) The administrator who made the record, for SOURCE_ADMIN.
   *
   * @return bool
   *   TRUE when a new record was made.
   */
  public function record(int $uid, string $source, ?int $by = NULL): bool;

  /**
   * Withdraws the opt-out, keeping it as the account's last withdrawal.
   *
   * Only the account holder's own choice may end an opt-out; callers must
   * make sure of that. The account form allows it to the account holder only.
   *
   * @param int $uid
   *   The user ID.
   */
  public function withdraw(int $uid): void;

  /**
   * Returns the cache tags that change with the account's record.
   *
   * @param int $uid
   *   The user ID.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function getCacheTags(int $uid): array;

  /**
   * Counts accounts with an opt-out record.
   *
   * Counts only; never identifies the accounts, so operators can see the
   * feature working without handling personal data.
   *
   * @phpstan-impure
   */
  public function count(): int;

}
