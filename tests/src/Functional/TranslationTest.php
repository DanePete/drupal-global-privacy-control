<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Functional;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests translating the notice through core's configuration translation.
 */
#[Group('global_privacy_control')]
#[RunTestsInSeparateProcesses]
final class TranslationTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['config_translation', 'global_privacy_control'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the shipped mapping, the translated notice and the policy.
   */
  public function testNoticeTranslation(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('global_privacy_control.settings')->set('notice.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer global privacy control',
      'translate configuration',
    ]));

    // The settings page offers a translation, through the shipped mapping.
    $this->drupalGet('/admin/config/system/global-privacy-control/translate');
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet('/admin/config/system/global-privacy-control/translate/fr/add');
    $this->assertSession()->statusCodeEquals(200);
    $prefix = 'translation[config_names][global_privacy_control.settings][notice]';
    $this->submitForm([
      $prefix . '[honored_text]' => 'Demande de retrait honorée',
      $prefix . '[manage_text]' => 'Gérer mes préférences',
    ], 'Save translation');
    $this->assertSession()->pageTextContains('Successfully saved French translation.');
    $this->drupalLogout();

    // The notice in French, and the default language unchanged.
    $this->drupalGet('/fr/user/login');
    $notice = $this->assertSession()->elementExists('css', '[data-gpc-notice-honored]');
    $this->assertSame('Demande de retrait honorée', trim($notice->getText()));
    $this->assertSession()->elementTextContains('css', '[data-gpc-notice-manage]', 'Gérer mes préférences');
    $this->drupalGet('/user/login');
    $this->assertSame('Opt-Out Request Honored', trim($this->assertSession()->elementExists('css', '[data-gpc-notice-honored]')->getText()));

    // Decoupled front ends get the same texts per language.
    $this->drupalGet('/fr/global-privacy-control/policy.json');
    $policy = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame('Demande de retrait honorée', $policy['notice']['honoredText']);
    $this->drupalGet('/global-privacy-control/policy.json');
    $policy = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame('Opt-Out Request Honored', $policy['notice']['honoredText']);
  }

}
