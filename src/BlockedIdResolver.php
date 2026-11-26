<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control;

/**
 * Works out which consent services must stay off for an opted-out visitor.
 *
 * Kept free of Drupal services so the rule can be unit tested on its own:
 * a service is blocked when it is selected directly, or when any grouping it
 * belongs to is selected. Selections that no longer exist are ignored rather
 * than sent to the browser, where they could match nothing or, worse, a
 * service created later under a reused ID without anyone choosing it.
 */
final class BlockedIdResolver {

  /**
   * Resolves the blocked service IDs.
   *
   * @param list<string> $selected_services
   *   Service IDs selected directly.
   * @param list<string> $selected_groups
   *   Grouping IDs selected.
   * @param array<array-key, list<string>> $membership
   *   Every service the consent manager knows, keyed by service ID, with the
   *   groupings it belongs to. Numeric IDs arrive as integer keys, as PHP
   *   stores them.
   *
   * @return list<string>
   *   Blocked service IDs, in the consent manager's order, without duplicates.
   */
  public static function resolve(array $selected_services, array $selected_groups, array $membership): array {
    $services = array_fill_keys($selected_services, TRUE);
    $groups = array_fill_keys($selected_groups, TRUE);
    $blocked = [];
    foreach ($membership as $service_id => $service_groups) {
      $service_id = (string) $service_id;
      if (isset($services[$service_id]) || array_intersect_key($groups, array_flip($service_groups))) {
        $blocked[] = $service_id;
      }
    }
    return $blocked;
  }

  /**
   * Returns the selected IDs that are not among the known ones.
   *
   * @param list<string> $selected
   *   Selected IDs.
   * @param array<array-key, mixed> $known
   *   Known IDs as keys.
   *
   * @return list<string>
   *   The unknown selected IDs.
   */
  public static function unknown(array $selected, array $known): array {
    return array_values(array_filter(
      $selected,
      static fn (string $id): bool => !array_key_exists($id, $known),
    ));
  }

}
