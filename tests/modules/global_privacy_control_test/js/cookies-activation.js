/**
 * @file
 * Starts knocked-out test scripts on COOKiES consent, as service modules do.
 */
document.addEventListener('cookiesjsrUserConsent', (event) => {
  const services = (event.detail && event.detail.services) || {};
  ['acme_ads', 'northwind_stats'].forEach((id) => {
    if (services[id] !== true) {
      return;
    }
    const blocked = document.getElementById(`gpc_test_${id}`);
    if (!blocked || blocked.type !== 'text/plain') {
      return;
    }
    const script = document.createElement('script');
    script.src = blocked.getAttribute('data-src');
    blocked.parentNode.replaceChild(script, blocked);
  });
});
