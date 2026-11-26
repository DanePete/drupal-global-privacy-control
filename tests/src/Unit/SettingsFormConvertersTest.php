<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Unit;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\global_privacy_control\Form\SettingsForm;
use Drupal\global_privacy_control\Status\StatusChecker;
use Drupal\global_privacy_control\Status\StatusItem;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the pure helpers of the settings form and status items.
 */
#[CoversClass(SettingsForm::class)]
#[CoversClass(StatusItem::class)]
#[CoversClass(StatusChecker::class)]
#[Group('global_privacy_control')]
final class SettingsFormConvertersTest extends UnitTestCase {

  /**
   * Tests checkboxes values become a clean list and back.
   */
  public function testListConversion(): void {
    $this->assertSame(['acme_ads', 'contoso_pixel'], SettingsForm::listToConfig([
      'acme_ads' => 'acme_ads',
      'northwind_stats' => 0,
      'contoso_pixel' => 'contoso_pixel',
    ]));
    $this->assertSame([], SettingsForm::listToConfig([]));
    $this->assertSame([], SettingsForm::listToConfig(NULL));
    $this->assertSame(['7'], SettingsForm::listToConfig([7 => 7]));
    $this->assertSame(['a', 'b'], SettingsForm::listFromConfig(['a', 'b']));
    $this->assertSame([], SettingsForm::listFromConfig(NULL));
  }

  /**
   * Tests the boolean radios round trip.
   */
  public function testBooleanConversion(): void {
    $this->assertSame(1, SettingsForm::intFromBool(TRUE));
    $this->assertSame(0, SettingsForm::intFromBool(NULL));
    $this->assertTrue(SettingsForm::boolFromInt('1'));
    $this->assertFalse(SettingsForm::boolFromInt('0'));
  }

  /**
   * Tests requirement arrays and error detection.
   */
  public function testStatusItems(): void {
    $ok = new StatusItem('a', 'Title', 'Value', RequirementSeverity::OK);
    $this->assertSame(['title' => 'Title', 'value' => 'Value', 'severity' => RequirementSeverity::OK], $ok->toRequirement());
    $error = new StatusItem('b', 'Title', 'Value', RequirementSeverity::Error, 'Fix it.');
    $this->assertSame([
      'title' => 'Title',
      'value' => 'Value',
      'severity' => RequirementSeverity::Error,
      'description' => 'Fix it.',
    ], $error->toRequirement());
    $this->assertFalse(StatusChecker::hasErrors([$ok]));
    $this->assertTrue(StatusChecker::hasErrors([$ok, $error]));
    $this->assertFalse(StatusChecker::hasErrors([]));
  }

}
