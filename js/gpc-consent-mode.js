/**
 * @file
 * Denies Google Consent Mode's advertising types for opted-out visitors.
 *
 * Google tags read consent from the data layer in the order commands arrive,
 * so the denial must come before any tag's own commands. This file is printed
 * as an early <head> script (html_head, weight -1000), before the page's
 * libraries and before most other head scripts. It runs before Drupal's own
 * JavaScript, so it takes its settings from its own data-gpc attribute and
 * uses nothing else.
 *
 * While the visitor is opted out it also guards the data layer: a later
 * "consent" command that grants a denied type is rewritten to deny it, so no
 * consent manager, tag or site script can grant it back, before or after
 * Google's tag has loaded.
 */
((window, document) => {
  const script = document.currentScript;
  let config;
  try {
    config = JSON.parse(script.getAttribute('data-gpc'));
  } catch (e) {
    return;
  }
  if (!config || !config.dataLayer || !Array.isArray(config.types)) {
    return;
  }

  /**
   * Reads one cookie.
   *
   * @param {string} name
   *   The cookie name; empty means "not configured".
   *
   * @return {string|null}
   *   The value, or null.
   */
  const readCookie = (name) => {
    if (!name) {
      return null;
    }
    const prefix = `${name}=`;
    const found = document.cookie
      .split(';')
      .map((part) => part.trim())
      .find((part) => part.indexOf(prefix) === 0);
    return found ? found.substring(prefix.length) : null;
  };

  const signal = window.navigator.globalPrivacyControl === true;
  const account = readCookie(config.accountCookie) === '1';
  if (!signal && !account) {
    return;
  }

  if (typeof window[config.dataLayer] === 'undefined') {
    window[config.dataLayer] = [];
  }
  const layer = window[config.dataLayer];
  if (!layer || typeof layer.push !== 'function') {
    // The name belongs to something else (a built-in window property, for
    // example); gpc.js reports nothing either, and the site sees no denial.
    return;
  }

  const types = config.types;
  const denied = () =>
    types.reduce((state, type) => {
      state[type] = 'denied';
      return state;
    }, {});

  /**
   * Builds a gtag() command.
   *
   * gtag.js reads commands only from Arguments objects, never arrays.
   *
   * @return {Arguments}
   *   The command.
   */
  function command() {
    // eslint-disable-next-line prefer-rest-params
    return arguments;
  }

  /**
   * Returns a consent command with every configured type kept denied.
   *
   * @param {*} entry
   *   One data layer entry.
   *
   * @return {*}
   *   The entry, or a corrected copy.
   */
  const correct = (entry) => {
    if (
      !entry ||
      typeof entry !== 'object' ||
      entry[0] !== 'consent' ||
      (entry[1] !== 'update' && entry[1] !== 'default') ||
      !entry[2] ||
      typeof entry[2] !== 'object'
    ) {
      return entry;
    }
    const granted = types.filter((type) => entry[2][type] === 'granted');
    if (!granted.length) {
      return entry;
    }
    const state = { ...entry[2] };
    granted.forEach((type) => {
      state[type] = 'denied';
    });
    return command(
      'consent',
      entry[1],
      state,
      ...Array.prototype.slice.call(entry, 3),
    );
  };

  /**
   * Wraps one push() so every entry is corrected before it is read.
   *
   * @param {function} push
   *   The push() to wrap.
   *
   * @return {function}
   *   The guarded push().
   */
  const guarded = (push) =>
    function gpcPush(...entries) {
      return push.apply(this, entries.map(correct));
    };

  // Tag Manager and gtag.js replace push() when they load, and call the
  // function they replaced. A guard is built around each replacement, so the
  // chain of replacements still ends at the array's own push(), once, and
  // nothing reads an entry before it is corrected.
  let wrapped = guarded(layer.push);
  try {
    Object.defineProperty(layer, 'push', {
      configurable: true,
      enumerable: false,
      get: () => wrapped,
      set: (push) => {
        wrapped = typeof push === 'function' ? guarded(push) : push;
      },
    });
  } catch (e) {
    // A frozen or exotic data layer: the denial below still comes first.
  }

  layer.push(command('consent', 'default', denied()));
  layer.push(command('consent', 'update', denied()));
  if (config.adsDataRedaction) {
    layer.push(command('set', 'ads_data_redaction', true));
  }
  if (config.restrictedDataProcessing) {
    layer.push(command('set', 'restricted_data_processing', true));
  }
  layer.push({
    event: 'gpc_opt_out',
    gpc_opt_out: true,
    gpc_source: signal ? 'signal' : 'account',
  });
  // Tells gpc.js the denial is in place, so it does not repeat it.
  document.documentElement.setAttribute('data-gpc-consent-mode', 'denied');
})(window, document);
