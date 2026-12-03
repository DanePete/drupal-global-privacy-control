/**
 * @file
 * Reads the Global Privacy Control signal and applies it.
 *
 * This runs synchronously in <head>, before every deferred consent library,
 * so the decision exists before any of them could act without it. It reads
 * the signal in the browser because the page itself is the same for every
 * visitor and may come from any cache. The Consent Mode denial comes earlier
 * still, from gpc-consent-mode.js, printed before the page's libraries.
 *
 * Adapters for consent managers use Drupal.globalPrivacyControl to learn which
 * services must stay off, and report back through applied().
 */
((Drupal, drupalSettings, window, document) => {
  const settings = drupalSettings.globalPrivacyControl;
  if (!settings) {
    return;
  }

  // Keyed by base path: sites sharing an origin in subdirectories share
  // localStorage, and an opt-in given on one must not unlock another.
  const STORAGE_KEY = `Drupal.globalPrivacyControl.allowed:${
    (drupalSettings.path && drupalSettings.path.baseUrl) || '/'
  }`;

  /**
   * Reads one cookie.
   *
   * @param {string} name
   *   The cookie name; empty means "not configured".
   *
   * @return {string|null}
   *   The value, or null.
   */
  function readCookie(name) {
    if (!name) {
      return null;
    }
    const prefix = `${name}=`;
    const found = document.cookie
      .split(';')
      .map((part) => part.trim())
      .find((part) => part.indexOf(prefix) === 0);
    return found ? found.substring(prefix.length) : null;
  }

  /**
   * Reads the visitor's explicit per-service opt-ins.
   *
   * @return {Object<string, Object<string, number>>}
   *   Opt-in times keyed by adapter, then service ID.
   */
  function readAllowed() {
    try {
      const parsed = JSON.parse(
        window.localStorage.getItem(STORAGE_KEY) || '{}',
      );
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) {
      // Storage blocked or corrupt: no opt-ins, so everything stays off.
      return {};
    }
  }

  /**
   * Stores the visitor's explicit per-service opt-ins.
   *
   * @param {Object<string, Object<string, number>>} allowed
   *   Opt-in times keyed by adapter, then service ID.
   */
  function writeAllowed(allowed) {
    try {
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(allowed));
    } catch (e) {
      // Storage blocked: the opt-in lasts for this page only.
    }
  }

  const signal = window.navigator.globalPrivacyControl === true;
  const accountOptOut = readCookie(settings.accountCookie) === '1';
  const optedOut = signal || accountOptOut;
  const adapters = settings.adapters || {};
  const consentMode = settings.consentMode || null;
  const preferenceOpeners = {};
  const appliedAdapters = [];
  const adapterErrors = [];
  // Set once an adapter reports that its consent manager changed: the page
  // then keeps services off by a cruder route, and the notice must not claim
  // more than that.
  let noticeWithheld = false;
  let allowed = readAllowed();
  // What this page started with, to tell whether a page restored from the
  // back/forward cache is out of date.
  const startState = () =>
    JSON.stringify([
      window.navigator.globalPrivacyControl === true,
      readCookie(settings.accountCookie) === '1',
      readAllowed(),
    ]);
  let started = startState();

  /**
   * Returns one adapter's settings, or safe defaults.
   *
   * @param {string} adapter
   *   The adapter ID.
   *
   * @return {{blocked: string[], allowExplicitOptIn: boolean}}
   *   The adapter settings.
   */
  function adapterSettings(adapter) {
    return adapters[adapter] || { blocked: [], allowExplicitOptIn: false };
  }

  /**
   * Whether the visitor switched on any blocked service after the notice.
   *
   * @return {boolean}
   *   TRUE when at least one explicit opt-in is in force.
   */
  function hasExplicitOptIns() {
    // Only opt-ins for services still selected count: an opt-in stored for a
    // service the site has since deselected says nothing about this page.
    return Object.keys(allowed).some((adapter) => {
      const current = adapterSettings(adapter);
      return (
        current.allowExplicitOptIn === true &&
        Object.keys(allowed[adapter] || {}).some(
          (id) => current.blocked.indexOf(id) !== -1,
        )
      );
    });
  }

  /**
   * Returns the data layer, creating it if nothing has yet.
   *
   * @return {Array|null}
   *   The data layer, or null when the configured name is taken by something
   *   that is not one (a built-in window property, for example).
   */
  function dataLayer() {
    const name = consentMode.dataLayer;
    if (typeof window[name] === 'undefined') {
      window[name] = [];
    }
    const layer = window[name];
    return layer && typeof layer.push === 'function' ? layer : null;
  }

  /**
   * Pushes one gtag() command onto the data layer.
   */
  function gtag() {
    const layer = dataLayer();
    if (layer) {
      // gtag.js reads commands only from Arguments objects, never arrays.
      // eslint-disable-next-line prefer-rest-params
      layer.push(arguments);
    }
  }

  /**
   * Builds the Consent Mode state that denies every configured type.
   *
   * @return {Object<string, string>}
   *   Consent types mapped to "denied".
   */
  function deniedState() {
    const state = {};
    consentMode.types.forEach((type) => {
      state[type] = 'denied';
    });
    return state;
  }

  /**
   * Shows the status notice to opted-out visitors and keeps it truthful.
   *
   * After an adapter error the notice is withheld on the page: a claim that
   * the request was honored must not be shown where enforcement is weaker.
   *
   * @param {boolean} announce
   *   Whether to announce a change to screen reader users. Only changes made
   *   after the page loaded are announced; repeating the status on every page
   *   view would be noise.
   */
  function updateNotice(announce) {
    const partial = hasExplicitOptIns();
    const openers = Object.keys(preferenceOpeners);
    document.querySelectorAll('[data-gpc-notice]').forEach((notice) => {
      if (!optedOut || noticeWithheld) {
        notice.hidden = true;
        return;
      }
      // A theme's own template may leave out any of these; enforcement must
      // not depend on how the notice is themed.
      const honored = notice.querySelector('[data-gpc-notice-honored]');
      const partialText = notice.querySelector('[data-gpc-notice-partial]');
      const showPartial = partial && partialText !== null;
      if (honored) {
        honored.hidden = showPartial;
      }
      if (partialText) {
        partialText.hidden = !showPartial;
      }
      const manage = notice.querySelector('[data-gpc-notice-manage]');
      if (manage) {
        manage.hidden = openers.length === 0;
        if (!manage.hasAttribute('data-gpc-bound')) {
          manage.setAttribute('data-gpc-bound', '');
          manage.addEventListener('click', () => {
            const first = Object.keys(preferenceOpeners)[0];
            if (first) {
              preferenceOpeners[first]();
            }
          });
        }
      }
      const live = notice.querySelector('[data-gpc-notice-live]');
      const shown = showPartial ? partialText : honored;
      if (announce && !notice.hidden && live && shown) {
        live.textContent = shown.textContent;
      }
      notice.hidden = false;
    });
  }

  /**
   * The public API used by adapters and site scripts.
   *
   * @namespace
   */
  const api = {
    /**
     * TRUE when the browser sends GPC.
     *
     * @type {boolean}
     */
    signal,

    /**
     * TRUE when the signed-in account has an opt-out record.
     *
     * @type {boolean}
     */
    accountOptOut,

    /**
     * TRUE when the visitor is opted out by either.
     *
     * @type {boolean}
     */
    optedOut,

    /**
     * Returns the IDs an adapter must keep off for an opted-out visitor.
     *
     * @param {string} adapter
     *   The adapter ID.
     *
     * @return {string[]}
     *   Service IDs.
     */
    blocked(adapter) {
      return adapterSettings(adapter).blocked.slice();
    },

    /**
     * Whether the site allows a per-service opt-in after the notice.
     *
     * @param {string} adapter
     *   The adapter ID.
     *
     * @return {boolean}
     *   TRUE when allowed.
     */
    allowsExplicitOptIn(adapter) {
      return adapterSettings(adapter).allowExplicitOptIn === true;
    },

    /**
     * Whether the visitor switched this service on after the notice.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string} id
     *   The service ID.
     *
     * @return {boolean}
     *   TRUE when an explicit opt-in is in force.
     */
    isAllowed(adapter, id) {
      return (
        api.allowsExplicitOptIn(adapter) &&
        Boolean(allowed[adapter] && allowed[adapter][id])
      );
    },

    /**
     * Whether a service must stay off.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string} id
     *   The service ID.
     *
     * @return {boolean}
     *   TRUE when the service must stay off.
     */
    isBlocked(adapter, id) {
      return (
        optedOut &&
        adapterSettings(adapter).blocked.indexOf(id) !== -1 &&
        !api.isAllowed(adapter, id)
      );
    },

    /**
     * Records an explicit opt-in, if the site allows it.
     *
     * Adapters call this while handling the visitor's own click on one
     * service's switch. Where the browser can tell, a call made without a
     * recent click or key press is refused, so no script can opt the visitor
     * in on its own. (Any script already running on the page could load a
     * tracker itself, so this is a guard against mistakes, not a boundary.)
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string} id
     *   The service ID.
     *
     * @return {boolean}
     *   TRUE when recorded.
     */
    allow(adapter, id) {
      if (!api.allowsExplicitOptIn(adapter)) {
        return false;
      }
      const activation = window.navigator.userActivation;
      if (activation && !activation.isActive) {
        return false;
      }
      allowed = readAllowed();
      allowed[adapter] = allowed[adapter] || {};
      if (!allowed[adapter][id]) {
        allowed[adapter][id] = Date.now();
        writeAllowed(allowed);
        started = startState();
        updateNotice(true);
      }
      return true;
    },

    /**
     * Removes an explicit opt-in.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string} id
     *   The service ID.
     */
    revoke(adapter, id) {
      allowed = readAllowed();
      if (allowed[adapter] && allowed[adapter][id]) {
        delete allowed[adapter][id];
        writeAllowed(allowed);
        started = startState();
        updateNotice(true);
      }
    },

    /**
     * Reports that an adapter enforced the opt-out.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string[]} blockedIds
     *   The services it kept off.
     */
    applied(adapter, blockedIds) {
      if (appliedAdapters.indexOf(adapter) === -1) {
        appliedAdapters.push(adapter);
        document.documentElement.setAttribute(
          'data-gpc-applied',
          appliedAdapters.join(' '),
        );
      }
      api.denyConsentMode();
      document.dispatchEvent(
        new CustomEvent('globalPrivacyControl:applied', {
          detail: { adapter, blocked: blockedIds.slice() },
        }),
      );
    },

    /**
     * Lets the notice's button open a consent manager's dialog.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {function} open
     *   Opens the dialog.
     */
    registerPreferences(adapter, open) {
      preferenceOpeners[adapter] = open;
      updateNotice(false);
    },

    /**
     * Reports that an adapter could not hook into its consent manager.
     *
     * Adapters call this when the consent library no longer offers what they
     * rely on, after falling back to keeping the selected services off. The
     * error is shown in the console, marked on <html> as
     * data-gpc-adapter-error and announced as a globalPrivacyControl:error
     * event, so monitoring and tests can see it. The status notice is
     * withheld on the page from then on.
     *
     * @param {string} adapter
     *   The adapter ID.
     * @param {string} code
     *   A short code naming what is missing.
     */
    reportError(adapter, code) {
      const entry = `${adapter}:${code}`;
      if (adapterErrors.indexOf(entry) !== -1) {
        return;
      }
      adapterErrors.push(entry);
      noticeWithheld = true;
      updateNotice(false);
      // eslint-disable-next-line no-console
      console.error(
        `Global Privacy Control: the ${adapter} adapter could not hook into its consent manager (${code}). The selected services are kept off instead, and the status notice is not shown on this page.`,
      );
      document.documentElement.setAttribute(
        'data-gpc-adapter-error',
        adapterErrors.join(' '),
      );
      document.dispatchEvent(
        new CustomEvent('globalPrivacyControl:error', {
          detail: { adapter, code },
        }),
      );
    },

    /**
     * Repeats the Consent Mode denial.
     *
     * gpc-consent-mode.js already keeps the configured types denied in the
     * data layer, whoever asks to grant them. This repeats the denial after
     * each consent change, for a data layer replaced by another array.
     * Consent Mode stays denied after a per-service opt-in too: one service
     * switched on is not consent for every Google tag.
     */
    denyConsentMode() {
      if (optedOut && consentMode) {
        gtag('consent', 'update', deniedState());
      }
    },
  };

  Drupal.globalPrivacyControl = api;

  if (optedOut) {
    document.documentElement.setAttribute('data-gpc', 'opt-out');
    // Normally gpc-consent-mode.js has already denied Consent Mode, earlier
    // in <head>. This is the fallback for a page built without it.
    if (
      consentMode &&
      !document.documentElement.hasAttribute('data-gpc-consent-mode')
    ) {
      // "default" first, for tags that read only defaults, then "update",
      // which outranks defaults set later by other code. Google documents
      // precedence only between regions, so the update is repeated below.
      gtag('consent', 'default', deniedState());
      gtag('consent', 'update', deniedState());
      if (consentMode.adsDataRedaction) {
        gtag('set', 'ads_data_redaction', true);
      }
      if (consentMode.restrictedDataProcessing) {
        gtag('set', 'restricted_data_processing', true);
      }
      const layer = dataLayer();
      if (layer) {
        layer.push({
          event: 'gpc_opt_out',
          gpc_opt_out: true,
          gpc_source: signal ? 'signal' : 'account',
        });
      }
      document.addEventListener('DOMContentLoaded', () => {
        api.denyConsentMode();
      });
    }
  }

  // A page restored from the back/forward cache keeps running whatever it
  // started; if the account's opt-out or the visitor's opt-ins changed since,
  // only a fresh page applies them.
  window.addEventListener('pageshow', (event) => {
    if (event.persisted && startState() !== started) {
      window.location.reload();
    }
  });

  /**
   * Reveals the status notice, including notices added later by AJAX.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.globalPrivacyControlNotice = {
    attach() {
      updateNotice(false);
    },
  };
})(Drupal, drupalSettings, window, document);
