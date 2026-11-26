# Offering an adapter upstream

Each adapter is written so that a consent manager's maintainers can take it
as a merge request without taking this module. This page says what each
adapter would become.

What stays in this module after an adapter moves upstream: the cross-library
policy (which services count as sale or sharing), Google Consent Mode, the
status notice, the account record, `/.well-known/gpc.json` and the
server-side helper. An upstream implementation only needs the part that
keeps services off.

## What every adapter does

1. Before the library applies stored consent, set the selected services to
   "off" in the library's configuration and in its stored consent.
2. After the library is running, refuse "Accept all" for those services, and
   optionally accept a per-service switch after a notice.
3. Explain, beside each such service in the library's own dialog, why it is
   off.

The only dependency on this module is `Drupal.globalPrivacyControl`. An
upstream version replaces it with
`navigator.globalPrivacyControl === true` and the library's own setting for
which services to keep off.

## Klaro

- **Setting.** A "Honor Global Privacy Control" checkbox on the Klaro
  service form (`klaro_app`), exported in `processDrupalSettings()` as
  `service.gpc = true`.
- **Script.** In `klaro.drupal.js`, before `klaro.getManager()` in
  `proceed()`: the configuration and stored-consent rewrite from
  `gpc-klaro.js` step 1 and 2. Klaro's own JavaScript could do this more
  simply inside `ConsentManager.loadConsents()`, where stored consent is
  already parsed; that would be a klaro-js pull request.
- **After setup.** The `changeAll()` wrapper and the `consents` watcher from
  step 4 belong in the same place. Inside Klaro, the click-target listener
  from step 3 is not needed: the "enable all" handler (`toggleAll`) and one
  service's `onToggle` can say which they are, so an honored service is
  skipped by the former and allowed by the latter.
- **Status check.** The "required and opt-out" error belongs on Klaro's
  service form as a validation message when `gpc` is ticked.

## EU Cookie Compliance

- **Setting.** A "Honor Global Privacy Control" checkbox on the cookie
  category form, and one in the settings form for scripts without a category.
- **Script.** `eu_cookie_compliance.js` would check the signal in
  `getAcceptedCategories()` and `setAcceptedCategories()` directly, and the
  generated `euCookieComplianceLoadScripts()` would skip honored categories.
  No accessor trap or wrapping is needed when the code lives there.
- **Accept all.** `acceptAllAction()` would leave honored categories
  cleared.

## COOKiES

- **Setting.** A "Honor Global Privacy Control" checkbox on the COOKiES
  service form (`cookies_service`), passed to cookiesjsr as part of the
  service definition.
- **Script.** cookiesjsr's consent service, `serviceActivationStatus()` and
  `setServices()`, would force honored services to `false` before writing the
  cookie and firing `cookiesjsrUserConsent`. The capture-phase listener and
  the corrective `cookiesjsrSetService` event are then not needed.
- **Widget.** The switch component would render a note and refuse the switch
  unless explicit opt-in is allowed.

## Tests to bring along

The FunctionalJavascript tests in `tests/src/FunctionalJavascript` use only
the consent manager, a test module that fakes the signal and two fake
trackers. `KlaroAdapterTest`, `EuCookieComplianceAdapterTest` and
`CookiesAdapterTest` move with their adapter almost unchanged.
