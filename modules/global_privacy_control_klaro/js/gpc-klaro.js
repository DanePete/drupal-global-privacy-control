/**
 * @file
 * Keeps the selected Klaro services off for Global Privacy Control visitors.
 *
 * Klaro's ConsentManager applies stored consent in its constructor, which
 * Drupal.behaviors.klaro calls at DOMContentLoaded. This script runs
 * synchronously before that (it is a dependency of klaro/klaro), so it can
 * correct both inputs the constructor reads: the service configuration and the
 * stored consent. Once the manager exists, it filters later changes, so "Accept
 * all" and the "enable all" switches cannot switch a selected service back
 * on. Where the site allows it, only the visitor's own click on one service's
 * switch, on one purpose's switch or on a service's placeholder counts as a
 * choice, as ticking one category does in the other adapters.
 *
 * If Klaro no longer offers what this relies on, the selected services are
 * removed from its configuration instead, so Klaro never runs them, and the
 * error is reported through Drupal.globalPrivacyControl.reportError().
 *
 * Written against klaro-js 0.7.22 as shipped for the Drupal Klaro module 3.1.
 */
((Drupal, drupalSettings, window, document) => {
  const ADAPTER = 'klaro';
  const gpc = Drupal.globalPrivacyControl;
  const klaroSettings = drupalSettings.klaro;
  if (!gpc || !gpc.optedOut || !klaroSettings || !klaroSettings.config) {
    return;
  }

  const config = klaroSettings.config;
  const selected = gpc.blocked(ADAPTER);
  if (!selected.length) {
    return;
  }
  if (!Array.isArray(config.services)) {
    gpc.reportError(ADAPTER, 'config');
    return;
  }
  // The very array Klaro's manager reads, so changes here reach it.
  const services = config.services;
  const isSelected = (name) => selected.indexOf(name) !== -1;
  const blockedNow = () =>
    services
      .map((service) => service.name)
      .filter((name) => gpc.isBlocked(ADAPTER, name));

  /**
   * Escapes text when Klaro renders descriptions as HTML.
   *
   * @param {string} text
   *   Plain text.
   *
   * @return {string}
   *   Text safe for the configured rendering.
   */
  const asKlaroText = (text) =>
    config.htmlTexts ? Drupal.checkPlain(text) : text;

  const blockedNote = gpc.allowsExplicitOptIn(ADAPTER)
    ? Drupal.t(
        'Off because your browser sent a Global Privacy Control signal. Switching it on allows this service to sell or share your personal information despite that signal.',
      )
    : Drupal.t(
        'Off because your browser sent a Global Privacy Control signal, which asks us not to sell or share your personal information.',
      );
  const allowedNote = Drupal.t(
    'You switched this on although your browser sends a Global Privacy Control signal.',
  );

  // 1. The configuration the manager will read. Service-level values win over
  // Klaro's global defaults, so set all three explicitly.
  services.forEach((service) => {
    if (!isSelected(service.name)) {
      return;
    }
    const note = gpc.isBlocked(ADAPTER, service.name)
      ? blockedNote
      : allowedNote;
    if (gpc.isBlocked(ADAPTER, service.name)) {
      service.required = false;
      service.optOut = false;
      service.default = false;
    }
    service.description = service.description
      ? `${service.description} ${asKlaroText(note)}`
      : asKlaroText(note);
  });

  // 2. The consent Klaro stored earlier, perhaps from an "Accept all" before
  // the visitor switched GPC on. Read and written exactly as Klaro's own
  // stores do, so the same cookie or storage entry is replaced, not shadowed.
  const storageName = config.storageName || config.cookieName || 'klaro';
  const storageMethod = config.storageMethod || 'cookie';

  /**
   * Reads Klaro's stored consent.
   *
   * @return {string|null}
   *   The raw stored value, or null.
   */
  function readStored() {
    if (storageMethod === 'cookie') {
      const pattern = /^\s*([^=]+)\s*=\s*(.*?)$/;
      const cookies = document.cookie.split(';');
      for (let i = 0; i < cookies.length; i++) {
        const match = pattern.exec(cookies[i]);
        if (match && match[1] === storageName) {
          return match[2];
        }
      }
      return null;
    }
    if (
      storageMethod === 'localStorage' ||
      storageMethod === 'sessionStorage'
    ) {
      try {
        return window[storageMethod].getItem(storageName);
      } catch (e) {
        return null;
      }
    }
    return null;
  }

  /**
   * Writes Klaro's stored consent.
   *
   * @param {string} value
   *   The encoded consent.
   */
  function writeStored(value) {
    if (storageMethod === 'cookie') {
      const days = config.cookieExpiresAfterDays || 120;
      const expires = new Date(Date.now() + days * 24 * 60 * 60 * 1000);
      let attributes = `; expires=${expires.toUTCString()}`;
      if (config.cookieDomain) {
        attributes += `; domain=${config.cookieDomain}`;
      }
      attributes += `; path=${config.cookiePath || '/'}`;
      document.cookie = `${storageName}=${value}${attributes}; SameSite=Lax`;
      return;
    }
    try {
      window[storageMethod].setItem(storageName, value);
    } catch (e) {
      // Storage blocked: Klaro cannot read it either.
    }
  }

  const stored = readStored();
  if (stored !== null) {
    try {
      const consents = JSON.parse(decodeURIComponent(stored));
      let changed = false;
      blockedNow().forEach((name) => {
        if (consents[name] === true) {
          consents[name] = false;
          changed = true;
        }
      });
      if (changed) {
        writeStored(encodeURIComponent(JSON.stringify(consents)));
      }
    } catch (e) {
      // Unreadable consent: Klaro falls back to defaults, which are off.
    }
  }

  /**
   * Keeps the blocked services away from Klaro altogether.
   *
   * Klaro only ever runs the services in its configuration, and its manager
   * reads this same array, so a removed service can no longer be switched on
   * by anything, including the visitor.
   *
   * @param {string} code
   *   What was missing, for the error report.
   */
  function failClosed(code) {
    for (let i = services.length - 1; i >= 0; i--) {
      if (gpc.isBlocked(ADAPTER, services[i].name)) {
        services.splice(i, 1);
      }
    }
    gpc.reportError(ADAPTER, code);
  }

  // 3. Which services the visitor's own click or key press is aimed at.
  // Klaro gives no other way to tell one switch from an "enable all" switch:
  // both call updateConsent() once per service.
  const SWITCH = /^(service|purpose)-item-(.+)$/;
  let explicitTargets = [];

  /**
   * Returns the services a click lands on, if it is one service or purpose.
   *
   * @param {EventTarget} element
   *   The click target.
   *
   * @return {string[]}
   *   Service names; empty for anything else, "enable all" included.
   */
  function servicesOf(element) {
    if (!element || typeof element.closest !== 'function') {
      return [];
    }
    const control = element.closest(
      'input[id^="service-item-"], input[id^="purpose-item-"], label[for^="service-item-"], label[for^="purpose-item-"]',
    );
    const match = control
      ? SWITCH.exec(control.id || control.getAttribute('for') || '')
      : null;
    if (match && match[2] !== 'disableAll') {
      return match[1] === 'service'
        ? [match[2]]
        : services
            .filter(
              (service) =>
                Array.isArray(service.purposes) &&
                service.purposes.indexOf(match[2]) !== -1,
            )
            .map((service) => service.name);
    }
    if (match) {
      return [];
    }
    const placeholder = element.closest('[data-type="placeholder"][data-name]');
    return placeholder ? [placeholder.getAttribute('data-name')] : [];
  }

  if (gpc.allowsExplicitOptIn(ADAPTER)) {
    // Capture phase, so this runs before Klaro's own handlers. A key press on
    // a switch reaches here as a click too. The click on a label and the one
    // it passes on to its input both run in the same task, and so does
    // Klaro's handling of them, so the target is forgotten afterwards.
    document.addEventListener(
      'click',
      (event) => {
        explicitTargets = servicesOf(event.target);
        if (explicitTargets.length) {
          window.setTimeout(() => {
            explicitTargets = [];
          }, 0);
        }
      },
      true,
    );
  }

  // 4. Later changes, once the manager exists.
  const guarded = new WeakSet();

  /**
   * Filters consent changes on a Klaro manager.
   *
   * @param {object} manager
   *   Klaro's ConsentManager.
   */
  function guard(manager) {
    if (!manager || guarded.has(manager)) {
      return;
    }
    guarded.add(manager);
    if (
      typeof manager.watch !== 'function' ||
      typeof manager.changeAll !== 'function' ||
      typeof manager.updateConsent !== 'function'
    ) {
      failClosed('manager');
      return;
    }

    // "Accept all" and "Decline all" go through changeAll(); single switches
    // and contextual "accept" buttons call updateConsent() directly. Only the
    // latter can be an explicit, per-service choice.
    let bulk = 0;
    const changeAll = manager.changeAll;
    manager.changeAll = function gpcChangeAll(...args) {
      bulk += 1;
      try {
        return changeAll.apply(this, args);
      } finally {
        bulk -= 1;
      }
    };

    const pending = [];
    let enforcing = false;
    manager.watch({
      update(watched, eventType) {
        if (eventType === 'consents' && !enforcing) {
          enforcing = true;
          try {
            selected.forEach((name) => {
              if (watched.consents[name] !== true) {
                return;
              }
              if (gpc.isAllowed(ADAPTER, name)) {
                return;
              }
              if (
                !bulk &&
                explicitTargets.indexOf(name) !== -1 &&
                gpc.allowsExplicitOptIn(ADAPTER)
              ) {
                if (pending.indexOf(name) === -1) {
                  pending.push(name);
                }
                return;
              }
              watched.updateConsent(name, false);
            });
          } finally {
            enforcing = false;
          }
        }
        if (eventType === 'saveConsents') {
          let refused = false;
          pending.splice(0).forEach((name) => {
            // allow() refuses a save no visitor made; the service goes back
            // off, before Klaro applies the consent it just saved.
            if (watched.consents[name] === true && !gpc.allow(ADAPTER, name)) {
              watched.updateConsent(name, false);
              refused = true;
            }
          });
          if (refused && typeof watched.saveConsents === 'function') {
            watched.saveConsents();
          }
          selected.forEach((name) => {
            if (
              gpc.isAllowed(ADAPTER, name) &&
              watched.consents[name] !== true
            ) {
              gpc.revoke(ADAPTER, name);
            }
          });
        }
        if (eventType === 'applyConsents') {
          gpc.applied(ADAPTER, blockedNow());
        }
      },
    });

    // The second argument opens Klaro's full dialog rather than its notice.
    gpc.registerPreferences(ADAPTER, () => {
      window.klaro.show(
        (Drupal.behaviors.klaro && Drupal.behaviors.klaro.config) || config,
        true,
      );
    });
    // The constructor already applied consent, before this watcher existed.
    gpc.applied(ADAPTER, blockedNow());
  }

  /**
   * Explains blocked contextual placeholders (embedded videos, maps).
   */
  function notePlaceholders() {
    document
      .querySelectorAll('[data-type="placeholder"][data-name]')
      .forEach((placeholder) => {
        const name = placeholder.getAttribute('data-name');
        if (!gpc.isBlocked(ADAPTER, name)) {
          return;
        }
        if (placeholder.querySelector('.gpc-klaro-note')) {
          return;
        }
        const note = document.createElement('p');
        note.className = 'gpc-klaro-note';
        note.textContent = blockedNote;
        placeholder.appendChild(note);
      });
  }

  let watching = false;

  /**
   * Starts watching Klaro once its library has loaded.
   *
   * @return {boolean}
   *   TRUE when Klaro was found.
   */
  function watchKlaro() {
    if (watching) {
      return true;
    }
    if (!window.klaro) {
      return false;
    }
    watching = true;
    if (
      typeof window.klaro.addEventListener !== 'function' ||
      typeof window.klaro.getManager !== 'function'
    ) {
      failClosed('api');
      return true;
    }
    // Klaro replays earlier "render" events to late listeners, and every
    // setup() call renders, so this sees the manager whenever it is created.
    window.klaro.addEventListener('render', (renderedConfig) => {
      try {
        guard(window.klaro.getManager(renderedConfig));
      } catch (e) {
        failClosed('guard');
      }
      notePlaceholders();
    });
    // At most one scan per frame, however busy the page is.
    let scheduled = false;
    new MutationObserver(() => {
      if (scheduled) {
        return;
      }
      scheduled = true;
      window.requestAnimationFrame(() => {
        scheduled = false;
        notePlaceholders();
      });
    }).observe(document.documentElement, { childList: true, subtree: true });
    return true;
  }

  /**
   * Hooks into Klaro before its own behavior creates the manager.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.globalPrivacyControlKlaro = {
    attach() {
      if (watchKlaro()) {
        return;
      }
      const script = document.getElementById('klaro-js');
      if (script && !script.hasAttribute('data-gpc-waiting')) {
        script.setAttribute('data-gpc-waiting', '');
        script.addEventListener('load', watchKlaro);
      }
    },
  };
})(Drupal, drupalSettings, window, document);
