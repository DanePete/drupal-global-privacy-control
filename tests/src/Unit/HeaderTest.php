<?php

declare(strict_types=1);

namespace Drupal\Tests\global_privacy_control\Unit;

use Drupal\global_privacy_control\RequestSignal;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the Sec-GPC header rule from the GPC specification.
 */
#[CoversClass(RequestSignal::class)]
#[Group('global_privacy_control')]
final class HeaderTest extends UnitTestCase {

  /**
   * Tests single header values.
   *
   * @param string|null $value
   *   The header value, or NULL for no header.
   * @param bool $expected
   *   Whether it is a signal.
   */
  #[DataProvider('providerValues')]
  public function testValues(?string $value, bool $expected): void {
    $request = Request::create('/');
    if ($value !== NULL) {
      $request->headers->set('Sec-GPC', $value);
    }
    $this->assertSame($expected, RequestSignal::headerIsSet($request));
  }

  /**
   * Provides header values.
   *
   * @return array<string, array{string|null, bool}>
   *   Cases.
   */
  public static function providerValues(): array {
    return [
      'absent' => [NULL, FALSE],
      'exactly 1' => ['1', TRUE],
      'zero' => ['0', FALSE],
      'empty' => ['', FALSE],
      'true is not 1' => ['true', FALSE],
      'two digits' => ['11', FALSE],
      // Whitespace around a field value is not part of it (RFC 9110 § 5.5).
      'padded' => [' 1 ', TRUE],
      // A server or proxy joins repeated headers with commas (nginx 1.23 and
      // later, Apache); any one exactly "1" counts (GPC § 3.3).
      'joined repeats' => ['1, 1', TRUE],
      'joined with a zero first' => ['0, 1', TRUE],
      'joined zeros' => ['0, 0', FALSE],
      'joined, none exactly 1' => ['10,01', FALSE],
    ];
  }

  /**
   * Tests repeated headers, delivered as separate values.
   *
   * GPC § 3.3: "If there are multiple Sec-GPC headers and at least one has a
   * field value of exactly "1", the server MUST treat the request as if there
   * were only one Sec-GPC header with a field value of "1"".
   */
  public function testRepeated(): void {
    $request = Request::create('/');
    $request->headers->set('Sec-GPC', ['0', '1']);
    $this->assertTrue(RequestSignal::headerIsSet($request));
    $request->headers->set('Sec-GPC', ['0', 'true']);
    $this->assertFalse(RequestSignal::headerIsSet($request));
  }

  /**
   * Tests that the header name is case-insensitive, as HTTP requires.
   */
  public function testCaseInsensitiveName(): void {
    $request = Request::create('/', 'GET', [], [], [], ['HTTP_SEC_GPC' => '1']);
    $this->assertTrue(RequestSignal::headerIsSet($request));
  }

}
