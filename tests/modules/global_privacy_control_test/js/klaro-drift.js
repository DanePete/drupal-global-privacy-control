/**
 * @file
 * Replaces Klaro's API with a copy that lacks addEventListener.
 */
(() => {
  const real = window.klaro;
  const copy = {};
  Object.keys(real).forEach((key) => {
    if (key !== 'addEventListener') {
      copy[key] = real[key];
    }
  });
  window.klaro = copy;
})();
