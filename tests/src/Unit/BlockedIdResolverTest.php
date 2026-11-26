<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Unit;

use Drupal\global_privacy_control\BlockedIdResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which consent services end up blocked.
 */
#[CoversClass(BlockedIdResolver::class)]
#[Group('global_privacy_control')]
final class BlockedIdResolverTest extends UnitTestCase {

  /**
   * A small consent manager: services and the groups they belong to.
   */
  private const MEMBERSHIP = [
    'acme_ads' => ['advertising'],
    'northwind_stats' => ['analytics'],
    'contoso_pixel' => ['advertising', 'analytics'],
    'session' => [],
  ];

  /**
   * Tests resolution.
   *
   * @param list<string> $services
   *   Selected services.
   * @param list<string> $groups
   *   Selected groups.
   * @param list<string> $expected
   *   Expected blocked IDs.
   */
  #[DataProvider('providerResolve')]
  public function testResolve(array $services, array $groups, array $expected): void {
    $this->assertSame($expected, BlockedIdResolver::resolve($services, $groups, self::MEMBERSHIP));
  }

  /**
   * Provides resolution cases.
   *
   * @return array<string, array{list<string>, list<string>, list<string>}>
   *   Cases.
   */
  public static function providerResolve(): array {
    return [
      'nothing selected' => [[], [], []],
      'one service' => [['northwind_stats'], [], ['northwind_stats']],
      'a group expands to every member' => [[], ['advertising'], ['acme_ads', 'contoso_pixel']],
      'a service in two groups appears once' => [
        [],
        ['advertising', 'analytics'],
        ['acme_ads', 'northwind_stats', 'contoso_pixel'],
      ],
      'service and its group overlap' => [['acme_ads'], ['advertising'], ['acme_ads', 'contoso_pixel']],
      'order follows the consent manager, not the selection' => [
        ['contoso_pixel', 'acme_ads'],
        [],
        ['acme_ads', 'contoso_pixel'],
      ],
      'a deleted service is dropped' => [['deleted_service'], [], []],
      'a deleted group is dropped' => [[], ['deleted_group'], []],
      'a service without groups' => [['session'], ['advertising'], ['acme_ads', 'contoso_pixel', 'session']],
    ];
  }

  /**
   * Tests that numeric-looking service IDs survive PHP's integer keys.
   */
  public function testNumericIds(): void {
    $this->assertSame(['42'], BlockedIdResolver::resolve(['42'], [], ['42' => [], '7' => []]));
  }

  /**
   * Tests a large consent manager stays fast and exact.
   */
  public function testLargeSet(): void {
    $membership = [];
    for ($i = 0; $i < 20000; $i++) {
      $membership["service_$i"] = [$i % 2 ? 'odd' : 'even'];
    }
    $start = hrtime(TRUE);
    $blocked = BlockedIdResolver::resolve(['service_1'], ['even'], $membership);
    $elapsed_ms = (hrtime(TRUE) - $start) / 1e6;
    $this->assertCount(10001, $blocked);
    $this->assertSame('service_0', $blocked[0]);
    $this->assertSame('service_1', $blocked[1]);
    // Generous: the real figure is a few milliseconds.
    $this->assertLessThan(250, $elapsed_ms);
  }

  /**
   * Tests reporting of selections that no longer exist.
   */
  public function testUnknown(): void {
    $this->assertSame([], BlockedIdResolver::unknown([], self::MEMBERSHIP));
    $this->assertSame(['gone'], BlockedIdResolver::unknown(['acme_ads', 'gone'], self::MEMBERSHIP));
  }

}
