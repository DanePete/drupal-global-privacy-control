/**
 * @file
 * Hides EU Cookie Compliance's namespace from the adapter.
 */
window.gpcTestEucc = window.Drupal.eu_cookie_compliance;
delete window.Drupal.eu_cookie_compliance;
