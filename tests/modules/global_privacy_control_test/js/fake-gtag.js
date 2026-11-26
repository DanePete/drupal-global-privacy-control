/**
 * @file
 * Defines gtag() the way Google's snippet does, for consent managers' code.
 */
window.dataLayer = window.dataLayer || [];
window.gtag = function gtag() {
  // gtag.js reads commands only from Arguments objects.
  // eslint-disable-next-line prefer-rest-params
  window.dataLayer.push(arguments);
};
