/**
 * @file
 * Keeps the selected COOKiES services off for Global Privacy Control visitors.
 *
 * cookiesjsr reports consent with a "cookiesjsrUserConsent" event on document,
 * fired when its deferred preloader runs, again at DOMContentLoaded and at
 * load, and after every change. COOKiES service modules start their services
 * from listeners on document. A capture-phase listener on window runs before
 * every one of those, whatever order they were added in, and corrects the
 * event's consent before any service sees it. The correction is then stored
 * through cookiesjsr's own "cookiesjsrSetService" event, so its cookie, its
 * callback and its later events agree.
 *
 * A switch counts as an explicit choice only when the visitor clicks it: one
 * service's switch, or one group's when the widget asks for consent by group.
 * If the event no longer carries the consent in the shape this expects, it is
 * stopped before any service sees it, and the error is reported through
 * Drupal.globalPrivacyControl.reportError(). If the event stops coming at
 * all, that is reported too.
 *
 * Written against COOKiES 1.2.17 and cookiesjsr 1.0.13.
 */
((Drupal, drupalSettings, window, document) => {
  const ADAPTER = 'cookies';
  const gpc = Drupal.globalPrivacyControl;
  if (!gpc || !gpc.optedOut) {
    return;
  }
  const selected = gpc.blocked(ADAPTER);
  if (!selected.length) {
    return;
  }
  const adapterSettings =
    (drupalSettings.globalPrivacyControl.adapters || {})[ADAPTER] || {};
  const groupOf = adapterSettings.groupOf || {};
  const isSelected = (id) => selected.indexOf(id) !== -1;
  const blockedNow = () => selected.filter((id) => gpc.isBlocked(ADAPTER, id));
  const canOptIn = gpc.allowsExplicitOptIn(ADAPTER);

  // Built on first use: this file runs in <head>, possibly before the
  // interface translations are loaded.
  const notes = {};
  function note(kind) {
    if (!notes.blocked) {
      notes.blocked = canOptIn
        ? Drupal.t(
            'Off because your browser sent a Global Privacy Control signal. Switching it on allows this service to sell or share your personal information despite that signal.',
          )
        : Drupal.t(
            'Off because your browser sent a Global Privacy Control signal, which asks us not to sell or share your personal information.',
          );
      notes.allowed = Drupal.t(
        'You switched this on although your browser sends a Global Privacy Control signal.',
      );
    }
    return notes[kind];
  }

  // Services the visitor has just switched on individually; the next consent
  // event that carries them is an explicit choice.
  const pending = [];

  /**
   * Returns the selected services a widget switch controls.
   *
   * @param {string} key
   *   A service key, or a group ID when the widget uses group consent.
   *
   * @return {string[]}
   *   Selected service IDs.
   */
  function servicesForSwitch(key) {
    if (isSelected(key)) {
      return [key];
    }
    return selected.filter((id) => groupOf[id] === key);
  }

  /**
   * Adds the explanation to the widget and to blocked-content overlays.
   */
  function decorate() {
    document
      .querySelectorAll(
        '#cookiesjsr input[type="checkbox"][aria-describedby^="desc_"]',
      )
      .forEach((input) => {
        const key = input.getAttribute('aria-describedby').substring(5);
        const ids = servicesForSwitch(key);
        if (!ids.length) {
          return;
        }
        const blocked = ids.some((id) => gpc.isBlocked(ADAPTER, id));
        const text = note(blocked ? 'blocked' : 'allowed');
        if (input.getAttribute('aria-description') !== text) {
          input.setAttribute('aria-description', text);
        }
        if (blocked && !canOptIn) {
          input.setAttribute('aria-disabled', 'true');
        } else {
          input.removeAttribute('aria-disabled');
        }
        const heading = document.getElementById(`desc_${key}`);
        const description = heading
          ? heading.closest('.cookiesjsr-service--description')
          : null;
        if (description && description.getAttribute('data-gpc-note') !== text) {
          description.setAttribute('data-gpc-note', text);
        }
      });
    selected.forEach((id) => {
      if (!gpc.isBlocked(ADAPTER, id)) {
        return;
      }
      document
        .querySelectorAll(`.cookies-fallback--${CSS.escape(id)}--overlay`)
        .forEach((overlay) => {
          if (overlay.querySelector('.gpc-cookies-note')) {
            return;
          }
          const paragraph = document.createElement('p');
          paragraph.className = 'gpc-cookies-note';
          paragraph.textContent = note('blocked');
          overlay.appendChild(paragraph);
        });
    });
  }

  // Individual switches in the widget. React reads checkbox changes from
  // click events, so the capture phase sees them first.
  window.addEventListener(
    'click',
    (event) => {
      const input =
        event.target && event.target.closest
          ? event.target.closest(
              '#cookiesjsr input[type="checkbox"][aria-describedby^="desc_"]',
            )
          : null;
      if (!input) {
        return;
      }
      const ids = servicesForSwitch(
        input.getAttribute('aria-describedby').substring(5),
      ).filter((id) => gpc.isBlocked(ADAPTER, id));
      if (!ids.length || !input.checked) {
        return;
      }
      if (!canOptIn) {
        // The click has already checked the box; cancelling it clears it
        // again, and stopping it here keeps React from recording the change.
        event.preventDefault();
        event.stopPropagation();
        return;
      }
      ids.forEach((id) => {
        if (pending.indexOf(id) === -1) {
          pending.push(id);
        }
      });
    },
    true,
  );

  // "Only accept this service" buttons on blocked-content overlays.
  window.addEventListener(
    'cookiesjsrSetService',
    (event) => {
      const detail = event.detail || {};
      if (typeof detail.all === 'boolean' || detail.groups || !canOptIn) {
        return;
      }
      const requested = detail.services || {};
      Object.keys(requested).forEach((id) => {
        if (
          requested[id] === true &&
          gpc.isBlocked(ADAPTER, id) &&
          pending.indexOf(id) === -1
        ) {
          pending.push(id);
        }
      });
    },
    true,
  );

  // The gate.
  let gated = false;
  window.addEventListener(
    'cookiesjsrUserConsent',
    (event) => {
      gated = true;
      const services =
        event.detail &&
        event.detail.services &&
        typeof event.detail.services === 'object'
          ? event.detail.services
          : null;
      if (!services) {
        // Not the consent this was written for: no service may act on it.
        event.stopImmediatePropagation();
        gpc.reportError(ADAPTER, 'event');
        return;
      }
      const corrections = {};
      selected.forEach((id) => {
        if (services[id] !== true) {
          if (services[id] === false && gpc.isAllowed(ADAPTER, id)) {
            gpc.revoke(ADAPTER, id);
          }
          return;
        }
        if (gpc.isAllowed(ADAPTER, id)) {
          return;
        }
        const index = pending.indexOf(id);
        if (index !== -1) {
          pending.splice(index, 1);
          // allow() refuses a request no visitor made; then it is corrected
          // like any other.
          if (canOptIn && gpc.allow(ADAPTER, id)) {
            return;
          }
        }
        services[id] = false;
        corrections[id] = false;
      });
      if (Object.keys(corrections).length) {
        // After this event has reached every listener, store the correction.
        // cookiesjsr then fires the event again with the corrected values,
        // which this listener passes through unchanged.
        Promise.resolve().then(() => {
          document.dispatchEvent(
            new CustomEvent('cookiesjsrSetService', {
              detail: { services: corrections },
            }),
          );
        });
      }
      gpc.applied(ADAPTER, blockedNow());
      decorate();
    },
    true,
  );

  // cookiesjsr announces consent as soon as it runs, and again at load, so a
  // page that has the widget but never announced it has a cookiesjsr this
  // was not written for.
  window.addEventListener('load', () => {
    window.setTimeout(() => {
      if (!gated && document.getElementById('cookiesjsr')) {
        gpc.reportError(ADAPTER, 'no-event');
      }
    }, 0);
  });

  // At most one pass per frame, however busy the page is.
  let scheduled = false;
  function scheduleDecorate() {
    if (scheduled) {
      return;
    }
    scheduled = true;
    window.requestAnimationFrame(() => {
      scheduled = false;
      decorate();
    });
  }

  /**
   * Watches for the widget and overlays, which are rendered after load.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.globalPrivacyControlCookies = {
    attach() {
      decorate();
      if (document.documentElement.hasAttribute('data-gpc-cookies-watching')) {
        return;
      }
      document.documentElement.setAttribute('data-gpc-cookies-watching', '');
      new MutationObserver(scheduleDecorate).observe(document.body, {
        childList: true,
        subtree: true,
      });
      if (
        adapterSettings.openSettingsHash &&
        document.getElementById('cookiesjsr')
      ) {
        gpc.registerPreferences(ADAPTER, () => {
          window.location.hash = adapterSettings.openSettingsHash;
        });
      }
    },
  };
})(Drupal, drupalSettings, window, document);
