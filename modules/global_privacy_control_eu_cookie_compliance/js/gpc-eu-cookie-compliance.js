/**
 * @file
 * Keeps the selected EU Cookie Compliance categories off for GPC visitors.
 *
 * EU Cookie Compliance removes the scripts in its "Disabled JavaScripts" list
 * from the page and adds them back through window.euCookieComplianceLoadScripts,
 * a function defined by a generated, deferred script. Every load passes through
 * it, so the adapter gates it. The adapter also filters the stored and
 * in-memory categories, so that hasAgreed(category) and
 * hasAgreedWithCategory() tell the truth to other scripts. hasAgreed() without
 * a category only reports that the visitor answered the banner, and EU Cookie
 * Compliance relies on that itself, so it is left alone: a site script that
 * loads a tracker on it alone is not covered.
 *
 * This file runs straight after eu_cookie_compliance.js, during parsing: before
 * the deferred loader is defined and before document ready, where scripts are
 * first loaded. eu_cookie_compliance.js calls its own functions through the
 * Drupal.eu_cookie_compliance namespace, and binds its buttons only when the
 * banner is created, so replacing namespace members here takes effect
 * everywhere.
 *
 * The loader gate needs nothing from the namespace, so it is installed first,
 * whatever else has changed. If a namespace function this relies on is
 * missing, nothing the visitor does counts as a choice about a selected
 * category, and the error is reported through
 * Drupal.globalPrivacyControl.reportError().
 *
 * Written against EU Cookie Compliance 8.x-1.29.
 */
((Drupal, drupalSettings, window, document) => {
  const ADAPTER = 'eu_cookie_compliance';
  const UNCATEGORIZED = '_uncategorized';
  const gpc = Drupal.globalPrivacyControl;
  if (!gpc || !gpc.optedOut || !drupalSettings.eu_cookie_compliance) {
    return;
  }

  const selected = gpc.blocked(ADAPTER);
  if (!selected.length) {
    return;
  }
  const isBlocked = (id) => gpc.isBlocked(ADAPTER, id);
  const blockedNow = () => selected.filter(isBlocked);
  const allowed = (categories) =>
    (Array.isArray(categories) ? categories : []).filter(
      (category) => !isBlocked(category),
    );

  // 1. The script loader. Its file is deferred, so it is assigned after this
  // runs; an accessor wraps whatever is assigned.
  let loader =
    typeof window.euCookieComplianceLoadScripts === 'function'
      ? window.euCookieComplianceLoadScripts
      : null;
  function gatedLoader(category) {
    if (isBlocked(category || UNCATEGORIZED)) {
      return undefined;
    }
    return loader(category);
  }
  Object.defineProperty(window, 'euCookieComplianceLoadScripts', {
    configurable: true,
    get() {
      return loader ? gatedLoader : undefined;
    },
    set(value) {
      loader = typeof value === 'function' ? value : null;
    },
  });
  // Deferred scripts have all run by the load event. If EU Cookie
  // Compliance's generated script is on the page but never handed over its
  // loader, it loads scripts some other way now, past this gate.
  window.addEventListener('load', () => {
    if (
      loader === null &&
      document.querySelector('script[src*="eu_cookie_compliance.script.js"]')
    ) {
      gpc.reportError(ADAPTER, 'loader');
    }
  });

  const eucc = Drupal.eu_cookie_compliance;
  if (typeof eucc !== 'function') {
    gpc.reportError(ADAPTER, 'namespace');
    return;
  }

  // 2. Category state. A ticked category counts as an explicit choice only
  // when the visitor saves it themselves; "Accept all" ticks every box, and
  // EU Cookie Compliance also sets categories on its own (outside the EU,
  // for example), and neither of those is a choice about this category.
  let bulk = 0;
  let explicit = 0;
  // Without the "accept all" function to tell bulk from explicit, nothing is
  // trusted as a choice about a selected category.
  let trusted = true;

  /**
   * Replaces a namespace function with a wrapper.
   *
   * @param {string} name
   *   The function's name on Drupal.eu_cookie_compliance.
   * @param {function} wrapper
   *   Receives the original function and the call's arguments.
   */
  function wrap(name, wrapper) {
    const original = eucc[name];
    if (typeof original !== 'function') {
      trusted = false;
      gpc.reportError(ADAPTER, name);
      return;
    }
    eucc[name] = function gpcWrapped(...args) {
      return wrapper.call(this, original, args);
    };
  }

  /**
   * Marks the duration of a visitor action.
   *
   * @param {string} name
   *   The function's name on Drupal.eu_cookie_compliance.
   * @param {boolean} isBulk
   *   TRUE for "accept all", FALSE for actions on individual categories.
   */
  function markAction(name, isBulk) {
    wrap(name, function action(original, args) {
      if (isBulk) {
        bulk += 1;
      } else {
        explicit += 1;
      }
      try {
        return original.apply(this, args);
      } finally {
        if (isBulk) {
          bulk -= 1;
        } else {
          explicit -= 1;
        }
      }
    });
  }

  /**
   * Explains, beside each selected category, why it is off.
   */
  function noteCategories() {
    const canOptIn = gpc.allowsExplicitOptIn(ADAPTER);
    selected.forEach((id) => {
      const box = document.getElementById(`cookie-category-${id}`);
      if (!box) {
        return;
      }
      const blocked = isBlocked(id);
      if (blocked) {
        box.checked = false;
      }
      box.disabled = blocked && !canOptIn;
      const noteId = `gpc-eucc-note-${id}`;
      let note = document.getElementById(noteId);
      if (!note) {
        note = document.createElement('span');
        note.id = noteId;
        note.className = 'gpc-eucc-note';
        const label = box.parentNode.querySelector(`label[for="${box.id}"]`);
        (label || box).insertAdjacentElement('afterend', note);
        const describedBy = box.getAttribute('aria-describedby');
        box.setAttribute(
          'aria-describedby',
          describedBy ? `${describedBy} ${noteId}` : noteId,
        );
      }
      if (!blocked) {
        note.textContent = Drupal.t(
          'You switched this on although your browser sends a Global Privacy Control signal.',
        );
      } else if (canOptIn) {
        note.textContent = Drupal.t(
          'Off because your browser sent a Global Privacy Control signal. Ticking it and saving allows these cookies to sell or share your personal information despite that signal.',
        );
      } else {
        note.textContent = Drupal.t(
          'Off because your browser sent a Global Privacy Control signal, which asks us not to sell or share your personal information.',
        );
      }
    });
  }

  markAction('acceptAllAction', true);
  [
    'acceptAction',
    'savePreferencesAction',
    'rejectAllAction',
    'withdrawAction',
  ].forEach((name) => markAction(name, false));

  wrap('setAcceptedCategories', function setAccepted(original, args) {
    const categories = Array.isArray(args[0]) ? args[0].slice() : [];
    if (trusted && explicit && !bulk) {
      selected.forEach((id) => {
        if (categories.indexOf(id) !== -1) {
          gpc.allow(ADAPTER, id);
        } else {
          gpc.revoke(ADAPTER, id);
        }
      });
    }
    const result = original.apply(
      this,
      [allowed(categories)].concat(args.slice(1)),
    );
    noteCategories();
    gpc.applied(ADAPTER, blockedNow());
    return result;
  });

  wrap('loadCategoryScripts', function loadCategory(original, args) {
    return original.apply(this, [allowed(args[0])].concat(args.slice(1)));
  });

  wrap('setPreferenceCheckboxes', function setCheckboxes(original, args) {
    const result = original.apply(this, args);
    noteCategories();
    return result;
  });

  wrap('createPopup', function createPopup(original, args) {
    const result = original.apply(this, args);
    noteCategories();
    return result;
  });

  // 3. Categories read from the cookie. The stored list may predate GPC, so
  // the in-memory list is corrected at once and the cookie right after.
  let correctStored = false;
  try {
    eucc('postPreferencesLoad', (state) => {
      const current = Array.isArray(state.currentCategories)
        ? state.currentCategories
        : [];
      const filtered = allowed(current);
      if (filtered.length === current.length) {
        return;
      }
      if (typeof eucc.updateSelectedCategories === 'function') {
        eucc.updateSelectedCategories(filtered);
      } else {
        // The loader gate still keeps the scripts off; only what other
        // scripts read from hasAgreed() is left uncorrected.
        gpc.reportError(ADAPTER, 'updateSelectedCategories');
      }
      correctStored = true;
    });
  } catch (e) {
    gpc.reportError(ADAPTER, 'postPreferencesLoad');
  }

  /**
   * Finishes setup once EU Cookie Compliance has initialized.
   *
   * This behavior is defined after EU Cookie Compliance's, so it runs after
   * that behavior has read the stored consent and built the banner.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.globalPrivacyControlEuCookieCompliance = {
    attach() {
      if (correctStored) {
        // Reading again fires postPreferencesLoad, which sets the flag again.
        correctStored = false;
        if (typeof eucc.getAcceptedCategories === 'function') {
          eucc.setAcceptedCategories(eucc.getAcceptedCategories());
        } else {
          gpc.reportError(ADAPTER, 'getAcceptedCategories');
        }
      }
      noteCategories();
      if (
        document.getElementById('sliding-popup') &&
        typeof eucc.toggleWithdrawBanner === 'function'
      ) {
        gpc.registerPreferences(ADAPTER, () => {
          eucc.toggleWithdrawBanner();
        });
      }
      gpc.applied(ADAPTER, blockedNow());
    },
  };
})(Drupal, drupalSettings, window, document);
