<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\DependencySerializationTrait;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\global_privacy_control\AccountOptOutInterface;
use Drupal\global_privacy_control\EventSubscriber\AccountOptOutSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Shows the account's opt-out record on the user edit form.
 *
 * People must be able to see that their opt-out was recorded, and to opt out
 * directly. Administrators handling a request on someone's behalf can record
 * an opt-out, but cannot withdraw one: only the consumer's own consent ends
 * an opt-out (11 CCR § 7025(c)(3), § 7026(k)).
 */
final class UserFormHooks {

  // The submit handler below is stored in the form cache with this object.
  use DependencySerializationTrait;
  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\global_privacy_control\AccountOptOutInterface $accountOptOut
   *   The account opt-out records.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AccountProxyInterface $currentUser,
    protected AccountOptOutInterface $accountOptOut,
    protected DateFormatterInterface $dateFormatter,
    protected RequestStack $requestStack,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.global_privacy_control')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for user_form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_user_form_alter')]
  public function userFormAlter(array &$form, FormStateInterface $form_state): void {
    $config = $this->configFactory->get('global_privacy_control.settings');
    $form['#cache']['tags'][] = 'config:global_privacy_control.settings';
    if (!$config->get('enabled') || !$config->get('account.enabled')) {
      return;
    }
    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface) {
      return;
    }
    $account = $form_object->getEntity();
    if ($account->isNew()) {
      return;
    }
    $uid = (int) $account->id();
    $own = $uid === (int) $this->currentUser->id();
    if (!$own && !$this->currentUser->hasPermission('administer users')) {
      return;
    }

    $record = $this->accountOptOut->getRecord($uid);
    $description = $this->t('Applies to this account on every device. While a browser sends the Global Privacy Control signal, the opt-out also applies to that browser, whatever this setting says.');
    if ($record !== NULL) {
      $args = ['@date' => $this->dateFormatter->format($record['time'], 'long'), '@general' => $description];
      $description = match ($record['source']) {
        AccountOptOutInterface::SOURCE_SIGNAL => $this->t('Recorded on @date because the browser sent a Global Privacy Control signal. @general', $args),
        AccountOptOutInterface::SOURCE_ADMIN => $this->t('Recorded on @date by an administrator, on request. @general', $args),
        default => $this->t('Recorded on @date on this form. @general', $args),
      };
      if (!$own) {
        $description = $this->t('@description Only the account holder can withdraw it.', ['@description' => $description]);
      }
    }
    else {
      $withdrawal = $this->accountOptOut->getWithdrawal($uid);
      if ($withdrawal !== NULL) {
        $description = $this->t('An earlier opt-out was withdrawn on @date. @general', [
          '@date' => $this->dateFormatter->format($withdrawal['withdrawn'], 'long'),
          '@general' => $description,
        ]);
      }
    }

    $form['global_privacy_control'] = [
      '#type' => 'details',
      '#title' => $this->t('Sale and sharing of personal information'),
      '#open' => TRUE,
      '#weight' => 10,
      '#cache' => ['tags' => $this->accountOptOut->getCacheTags($uid)],
      'global_privacy_control_opt_out' => [
        '#type' => 'checkbox',
        '#title' => $own ? $this->t('Do not sell or share my personal information') : $this->t("Do not sell or share this person's personal information"),
        '#default_value' => $record !== NULL,
        '#description' => $description,
        // An administrator may record a request, never end one.
        '#disabled' => !$own && $record !== NULL,
      ],
    ];
    $form['actions']['submit']['#submit'][] = [$this, 'submitOptOut'];
  }

  /**
   * Saves the opt-out choice.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitOptOut(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface || !$form_state->hasValue('global_privacy_control_opt_out')) {
      return;
    }
    $uid = (int) $form_object->getEntity()->id();
    $own = $uid === (int) $this->currentUser->id();
    $opted_out = (bool) $form_state->getValue('global_privacy_control_opt_out');
    // User IDs only: the log is a trace of who acted, not personal data.
    $args = ['@uid' => $uid, '@by' => (int) $this->currentUser->id()];
    if ($opted_out) {
      $recorded = $own
        ? $this->accountOptOut->record($uid, AccountOptOutInterface::SOURCE_FORM)
        : $this->accountOptOut->record($uid, AccountOptOutInterface::SOURCE_ADMIN, $args['@by']);
      if ($recorded) {
        $this->logger->notice('Opt-out of sale and sharing recorded for user @uid by user @by.', $args);
      }
    }
    elseif ($own && $this->accountOptOut->isOptedOut($uid)) {
      $this->accountOptOut->withdraw($uid);
      $this->logger->notice('Opt-out of sale and sharing withdrawn by user @uid, the account holder.', $args);
    }
    $request = $this->requestStack->getCurrentRequest();
    if ($request !== NULL && $own) {
      AccountOptOutSubscriber::setState($request, $uid, $opted_out, $this->time->getRequestTime());
    }
  }

}
