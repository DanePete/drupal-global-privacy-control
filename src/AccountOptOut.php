<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\user\UserDataInterface;

/**
 * Keeps account opt-out records in user.data.
 *
 * Core removes user.data rows when the account is deleted and when this
 * module is uninstalled, so the module leaves nothing behind.
 */
class AccountOptOut implements AccountOptOutInterface {

  /**
   * The user.data name the record is stored under.
   */
  protected const NAME = 'opt_out';

  /**
   * The user.data name the last withdrawn record is kept under.
   */
  protected const WITHDRAWN = 'opt_out_withdrawn';

  /**
   * Constructs the service.
   *
   * @param \Drupal\user\UserDataInterface $userData
   *   The user data service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection, used only to count records.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    protected UserDataInterface $userData,
    protected TimeInterface $time,
    protected Connection $database,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isOptedOut(int $uid): bool {
    return $this->getRecord($uid) !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getRecord(int $uid): ?array {
    if ($uid <= 0) {
      return NULL;
    }
    $value = $this->userData->get('global_privacy_control', $uid, static::NAME);
    if (!is_array($value) || !isset($value['time'], $value['source'])) {
      return NULL;
    }
    $record = ['time' => (int) $value['time'], 'source' => (string) $value['source']];
    if (isset($value['by'])) {
      $record['by'] = (int) $value['by'];
    }
    return $record;
  }

  /**
   * {@inheritdoc}
   */
  public function getWithdrawal(int $uid): ?array {
    if ($uid <= 0) {
      return NULL;
    }
    $value = $this->userData->get('global_privacy_control', $uid, static::WITHDRAWN);
    if (!is_array($value) || !isset($value['time'], $value['source'], $value['withdrawn'])) {
      return NULL;
    }
    $withdrawal = [
      'time' => (int) $value['time'],
      'source' => (string) $value['source'],
      'withdrawn' => (int) $value['withdrawn'],
    ];
    if (isset($value['by'])) {
      $withdrawal['by'] = (int) $value['by'];
    }
    return $withdrawal;
  }

  /**
   * {@inheritdoc}
   */
  public function record(int $uid, string $source, ?int $by = NULL): bool {
    if ($uid <= 0 || $this->isOptedOut($uid)) {
      return FALSE;
    }
    if (!in_array($source, [static::SOURCE_SIGNAL, static::SOURCE_FORM, static::SOURCE_ADMIN], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown opt-out source "%s".', $source));
    }
    $value = ['time' => $this->time->getRequestTime(), 'source' => $source];
    if ($source === static::SOURCE_ADMIN && $by !== NULL) {
      $value['by'] = $by;
    }
    $this->userData->set('global_privacy_control', $uid, static::NAME, $value);
    $this->cacheTagsInvalidator->invalidateTags($this->getCacheTags($uid));
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function withdraw(int $uid): void {
    $record = $this->getRecord($uid);
    if ($record === NULL) {
      return;
    }
    // The withdrawn request is kept, overwriting any earlier one, so the site
    // can show when an opt-out was made and when it ended.
    $this->userData->set('global_privacy_control', $uid, static::WITHDRAWN, $record + ['withdrawn' => $this->time->getRequestTime()]);
    $this->userData->delete('global_privacy_control', $uid, static::NAME);
    $this->cacheTagsInvalidator->invalidateTags($this->getCacheTags($uid));
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(int $uid): array {
    return ['global_privacy_control_opt_out:' . $uid];
  }

  /**
   * {@inheritdoc}
   */
  public function count(): int {
    $result = $this->database->select('users_data', 'd')
      ->condition('d.module', 'global_privacy_control')
      ->condition('d.name', static::NAME)
      ->countQuery()
      ->execute();
    return $result !== NULL ? (int) $result->fetchField() : 0;
  }

}
