# Global Privacy Control

## Introduction

Global Privacy Control (GPC) is a browser setting that tells every site a
person visits: do not sell or share my personal information. About a dozen
US states require businesses to honor it, California's regulations require a
site to show that it did, and from 1 January 2027 California requires every
browser to offer the setting.

This module applies the signal to what a Drupal site runs in the visitor's
browser, and to the visitor's account:

- It detects `navigator.globalPrivacyControl` in the browser, so pages stay
  cacheable for everyone. Nothing varies on the `Sec-GPC` header.
- Adapters for **Klaro** (the Drupal CMS consent manager),
  **EU Cookie Compliance** and **COOKiES** keep the services you mark as
  "sale, sharing or targeted advertising" switched off for GPC visitors,
  before any of their scripts can run. "Accept all", and switches that enable
  everything at once, do not switch them back on. Optionally, a visitor can
  still switch on one service at a time, after a notice that explains the
  conflict.
- It denies Google Consent Mode v2 advertising signals (`ad_storage`,
  `ad_user_data`, `ad_personalization`) from an early `<head>` script, and
  keeps them denied whoever asks to grant them later. It can also turn on ads
  data redaction and restricted data processing.
- Once you switch it on, it shows the "Opt-Out Request Honored" status that
  California's regulations require (11 CCR § 7025(c)(6)), and leaves it out
  of any page where it would not be true.
- It records the opt-out on the user account when a signed-in visitor sends
  the signal. The opt-out then follows the person to devices that do not send
  it (§ 7025(c)(1) and (c)(5)).
- It serves `/.well-known/gpc.json`, and the site's policy as JSON for
  decoupled front ends.
- It gives developers a server-side helper for the places where the signal
  must be read on the server, such as a server-side tag or an API call, with
  correct cache handling.

It does not reach what the site does elsewhere: see
[What this module does not cover](#what-this-module-does-not-cover).

## Requirements

- Drupal 11.3 or later, or Drupal 12, on any database Drupal supports
  (MySQL or MariaDB, PostgreSQL, SQLite), any host and any theme.
- One or more of these, for the adapters (all optional):
  - [Klaro Cookie & Consent Manager](https://www.drupal.org/project/klaro)
    3.1 or later, with its `klaro_js` library.
  - [EU Cookie Compliance](https://www.drupal.org/project/eu_cookie_compliance)
    1.29 or later.
  - [COOKiES](https://www.drupal.org/project/cookies) 1.2.17 or later, with
    the `cookiesjsr` library.

## Installation

Install as you would normally install a contributed Drupal module. For more
information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```bash
composer require drupal/global_privacy_control
drush en global_privacy_control
# Then the adapter for your consent manager, for example:
drush en global_privacy_control_klaro
```

With Klaro, also check that the anonymous and authenticated roles have
Klaro's "use klaro" permission. Klaro grants it to no role when it is
installed, and for users without it Klaro blocks nothing, so no consent
choice or GPC signal can keep a service off.

## Configuration

Go to **Configuration » System » Global Privacy Control**
(`/admin/config/system/global-privacy-control`). You need the
"Administer Global Privacy Control" permission.

1. **Signal.** Turn honoring the signal on or off for the whole site.
2. **Consent managers.** For each adapter you enabled, select the purposes,
   categories or groups, and any individual services, that sell or share
   personal information or serve targeted advertising. A selected purpose or
   group covers services added to it later. The choices come from that
   consent manager's own configuration; Klaro starts with its "Advertising"
   purpose selected and COOKiES with its "Marketing" group. EU Cookie
   Compliance starts with nothing, because its categories are the site's own.
   Then choose what a GPC visitor can do:
   - *Keep it off* (the default). "Accept all" and per-service switches
     both leave the service off.
   - *Allow it after a notice*. "Accept all" still leaves it off, but the
     visitor can switch one service on by itself. Next to that service, the
     consent dialog explains that doing so overrides their GPC signal. Only
     the visitor's own click on one service's switch counts, or on one
     purpose, category or group, never a switch that enables everything.

   Klaro ships its Tag Manager services (`gtm`, `gtm_consent_mode`) in the
   "Advertising" purpose. On a site that enables them, the default selection
   therefore switches off the whole Tag Manager container for GPC visitors,
   analytics included. That errs on the safe side. Once the container's tags
   respect Consent Mode and `gpc_opt_out` (see below), move it to a purpose
   you have not selected.

   With Klaro's "Block unknown resources" on, Klaro holds back external
   scripts and iframes it cannot match to a service under a service of its
   own, "Unknown services" (`unknown_app`), in its "External content"
   purpose. Selecting that purpose, or that service, keeps them off for GPC
   visitors too.
3. **Google Consent Mode.** Choose the consent types to deny and the data
   layer name, and whether to set ads data redaction and restricted data
   processing.
4. **Status notice.** The text shown to GPC visitors ("Opt-Out Request
   Honored" by default, the example in § 7025(c)(6)). Show it at the bottom of
   every page, or place the "Global Privacy Control status" block where you
   want it.

   The notice is left out wherever honoring is weaker, because a claim that
   is not true is worse than none:
   - on pages that match one of Klaro's "disable" URL patterns, or one of
     EU Cookie Compliance's "Exclude paths", where that consent manager holds
     back no script while something is selected for it. The module logs the
     reason once per reason and route (until caches are cleared). The
     decision depends on the URL only, so cached pages stay the same for
     everyone at a URL;
   - in the browser, on a page where an adapter reported that its consent
     library changed (`data-gpc-adapter-error`).
5. **Signed-in visitors.** Record the opt-out on the account of a signed-in
   user whose browser sends the signal.
6. **Well-known resource.** Serve `/.well-known/gpc.json` and set its
   `lastUpdate` date, which defaults to the day you switch it on.

The notice and the well-known resource are **off until you switch them on**.
Both are public statements that the site honors the signal, so the module
does not make them on your behalf before you have chosen what to keep off.

The status report (`/admin/reports/status`) flags misconfiguration, for
example: a consent manager installed without its adapter, an adapter with
nothing selected (an error), a selection that no longer exists, a Klaro
service that Klaro never blocks because it is both "required" and "opt-out",
visitors' roles without Klaro's "use klaro" permission, which Klaro grants
to no role when it is installed (an error: Klaro then blocks nothing for
them), Klaro's "Automatic attribution" processors switched off, a COOKiES UI
block that is missing or disabled (an error), pages added to EU Cookie
Compliance's "Exclude paths", or Google Consent Mode with no type to deny.
The settings are protected by a restricted permission, because they can
switch off a legal obligation and set the text every GPC visitor reads.

## Usage

Once configured there is nothing to do per page. To check a site:

```bash
drush global-privacy-control:status   # or: drush gpc-status
drush gpc-status --format=json        # for a deploy pipeline
```

It prints every check from the status report and exits non-zero when one is
an error, such as an adapter with nothing selected.

To try it in a browser, turn on GPC (Firefox: Settings » Privacy & Security »
"Tell websites not to sell or share my data"; Brave and DuckDuckGo send it by
default), visit the site and open the consent manager. The selected services
are off and say why.

## Architecture

The design follows from three facts.

1. **The signal is per browser, and most pages are cached.** Drupal's
   anonymous page cache keys on the URL alone and ignores cache contexts. A
   page varied on `Sec-GPC` would either fragment every shared cache (Varnish,
   CDNs) or serve one visitor's variant to another. So the module never varies
   a cached page. Pages carry the same HTML and settings for everyone, and a
   small header script reads `navigator.globalPrivacyControl === true`. The
   GPC specification requires the property and the header to agree. Anything
   that does depend on the header on the server goes through
   `RequestSignalInterface` (below), which accounts for both caches.

2. **The opt-out must take effect before any tracker runs.** Each consent
   manager blocks scripts server-side (`type="text/plain"`) and releases them
   in the browser once consent is known. Each adapter works at the exact
   point where its library releases them, and runs before that point:

   - **Klaro 3.1.2 with klaro-js 0.7.22.** Klaro's `ConsentManager`
     constructor calls `loadConsents()` and then `applyConsents()`. The
     constructor runs in `Drupal.behaviors.klaro` at DOMContentLoaded. The
     adapter runs earlier, as a synchronous script ordered before
     `klaro.drupal.js`. It sets `required`, `optOut` and `default` to false on
     the selected services in `drupalSettings.klaro.config`. It rewrites
     Klaro's stored consent (cookie, localStorage or sessionStorage, with
     Klaro's own attributes) to false for them. Once the manager exists, it
     wraps `changeAll()` ("Accept all") and watches `consents` updates, so
     later choices are filtered too. Klaro's "enable all" switch calls
     `updateConsent()` once per service, exactly like one service's switch,
     so the adapter tells them apart by the visitor's click: a capture-phase
     listener notes which switch (`service-item-<name>`,
     `purpose-item-<purpose>`) or placeholder it landed on. If Klaro no
     longer offers `addEventListener`, `getManager`, `watch` or `changeAll`,
     the adapter removes the selected services from Klaro's configuration
     instead, so Klaro never runs them.
   - **EU Cookie Compliance 1.29.** Scripts are released through the
     generated `window.euCookieComplianceLoadScripts(category)`, a deferred
     head script. `loadCategoryScripts()` and the document-ready code call
     it. The adapter runs straight after `eu_cookie_compliance.js`, before
     document ready and before the deferred loader exists. First, needing
     nothing else from the module, it traps the assignment of
     `euCookieComplianceLoadScripts`, so a blocked category, or the
     uncategorized group, never loads. It filters `setAcceptedCategories()`
     and `loadCategoryScripts()`, and registers a `postPreferencesLoad`
     handler, so stored and in-memory state agree. It wraps
     `acceptAllAction()` to tell "Accept all" apart from "Save preferences";
     if any of these functions is missing, nothing counts as a choice about a
     selected category.
   - **COOKiES 1.2.17 with cookiesjsr 1.0.13.** Service modules listen for
     `cookiesjsrUserConsent` on `document`. The library fires it as soon as
     its deferred preloader runs, then at DOMContentLoaded and at load. The
     adapter adds a capture-phase listener on `window`, which runs before
     every `document` listener whatever the order of registration. It sets
     the selected services to false in `event.detail.services`, then stores
     the correction through the library's own `cookiesjsrSetService` event.
     An event without `detail.services` is stopped before any service sees
     it.

   When an adapter finds its library changed, it reports the error in the
   browser console, as `data-gpc-adapter-error` on `<html>` and as a
   `globalPrivacyControl:error` event, after keeping the services off.

   The FunctionalJavascript tests prove the ordering with each real library.
   A stored "Accept all" from before GPC was switched on, and a click on
   "Accept all", both leave a selected tracker unexecuted. The same setup
   without GPC runs it, which proves the tests would notice a tracker
   running.

3. **The law says what "honored" means.** These rules come from the CCPA
   regulations (11 CCR § 7025) in effect from 1 January 2026:
   - The signal is a valid opt-out for the browser **and for the consumer, if
     known** ((c)(1)). Hence the account record.
   - When the signal conflicts with a consumer's earlier "accept", the
     business must process the signal, and may then offer a way to consent
     ((c)(3)). Hence "Accept all" never switches a selected service back on,
     and explicit opt-in is per service and optional.
   - A business must display whether it processed the signal ((c)(6)).
     A "frictionless" business may display that status and a link to a
     privacy settings page, and nothing more ((f)(3)). Hence the notice is
     inline text, never a pop-up, with at most a button that opens the
     consent manager's settings.
   - The absence of the signal later is not consent for a known consumer
     ((c)(5)). Hence the account record keeps applying on devices without
     GPC.

### Pieces

- `js/gpc-consent-mode.js`: printed as an `html_head` script at weight
  -1000, so before the page's libraries and before head scripts at higher
  weights, including a Google tag that another module attaches there. It
  takes its settings from its own `data-gpc` attribute. It is a file rather
  than inline code, so a Content-Security-Policy that allows the site's own
  scripts allows it.
- `js/gpc.js` (library `global_privacy_control/signal`): a header script,
  15 KB as written and most of that comments, 4.5 KB gzipped. It reads the
  signal and the account cookie, exposes `Drupal.globalPrivacyControl` and
  reveals the notice. It runs synchronously in `<head>`, before every
  deferred consent library.
- Adapters (`modules/global_privacy_control_*`). Each is a `GpcAdapter`
  plugin plus one script. The plugin lists options from the library's config
  entities, stores the selection and reports misconfiguration. The script
  depends only on its library's public surface and on
  `Drupal.globalPrivacyControl`. Each adapter owns its config object, so it
  can be lifted into its consent manager as a merge request.
- Google Consent Mode. `gtag('consent', 'default', …)` with every configured
  type denied goes first, then the same as an `update`, plus optional
  `gtag('set', 'ads_data_redaction', true)` and
  `gtag('set', 'restricted_data_processing', true)`, and a `gpc_opt_out`
  data layer event. Then the data layer's `push()` is guarded: any later
  `consent` command that grants a configured type is rewritten to deny it
  before anything reads it, including after Tag Manager or gtag.js replace
  `push()` with their own. A per-service opt-in does not lift the denial:
  one service switched on is not consent for every Google tag. The denial is
  repeated after every adapter change, for a data layer that something
  replaced with a new array.
- Account record: `user.data` (`global_privacy_control`, `opt_out`): when
  and how the opt-out was recorded, and by which administrator if one did.
  A `kernel.request` subscriber records it for signed-in requests that carry
  `Sec-GPC: 1`. Browsers forbid scripts from setting `Sec-` headers, so only
  the user's own browser can trigger it. The subscriber then keeps a session
  cookie in step, which `gpc.js` reads. Each session keeps a copy of the
  record and reads it again at most once a minute, so an opt-out made on one
  device reaches the person's other signed-in sessions within a minute. The
  user edit form shows the record and lets the person change it. An
  administrator can record an opt-out on someone's behalf, but only the
  account holder can withdraw it. A withdrawn opt-out is kept, with the time
  it was withdrawn, as `opt_out_withdrawn`, and each change made on the form
  is logged with user IDs only.
- `/.well-known/gpc.json`: `{"gpc": true, "lastUpdate": "YYYY-MM-DD"}` as
  `application/json`, cacheable, tagged with the settings. It returns 404
  when switched off.
- `/global-privacy-control/policy.json`: what `gpc.js` receives in
  `drupalSettings` (selected services, Consent Mode, account cookie name) plus
  the notice texts in the request's language, for decoupled and headless
  front ends. It is the same for every visitor and cacheable.
- `RequestSignalInterface` (`global_privacy_control.request_signal`): the
  server-side helper. Reading the signal through it adds the `gpc_signal`
  cache context (and `user` for the account record) to the cacheability you
  pass. The anonymous page cache ignores contexts, so the module keeps any
  response that carries the `gpc_signal` context out of it, and sends
  `Vary: Sec-GPC` for shared caches. That holds when the part that read the
  signal comes from the render cache, too. The account record has a cache
  tag per account, so cached output follows the record.

## API

### JavaScript

`Drupal.globalPrivacyControl` is available on every page once the module is
enabled:

- `signal`: `true` when the browser sends GPC.
- `accountOptOut`: `true` when the signed-in account has an opt-out record.
- `optedOut`: either of those.
- `blocked(adapter)`: the IDs an adapter keeps off for an opted-out visitor.
- `isBlocked(adapter, id)`: whether one service or category must stay off.
- `allowsExplicitOptIn(adapter)`: whether the site allows per-service opt-in.
- `isAllowed(adapter, id)`, `allow(adapter, id)`, `revoke(adapter, id)`:
  explicit per-service opt-ins, stored in the visitor's `localStorage` under
  a key per site base path. Where the browser supports
  `navigator.userActivation`, `allow()` refuses a call made without a recent
  click or key press. Any script running on the page could load a tracker
  itself, so this guards against mistakes rather than hostile scripts.
- `applied(adapter, blockedIds)`: adapters call this after they enforce. It
  repeats the Consent Mode denial and fires the event below.
- `reportError(adapter, code)`: adapters call this when their library no
  longer offers what they rely on. The status notice is then withheld on
  that page.
- `registerPreferences(adapter, open)`: lets the notice's button open the
  consent dialog.
- `denyConsentMode()`: repeats the Consent Mode denial.

The `globalPrivacyControl:applied` event fires on `document`, with
`detail.adapter` and `detail.blocked`, each time an adapter enforces;
`globalPrivacyControl:error` fires with `detail.adapter` and `detail.code`.
`<html data-gpc="opt-out">` is set when the visitor is opted out, and
`data-gpc-adapter-error` lists the errors reported on the page. A page
restored from the back/forward cache reloads if the opt-out or the visitor's
opt-ins changed since it was first shown.

A theme may override `global-privacy-control-notice.html.twig`. The script
looks for the `data-gpc-notice`, `data-gpc-notice-honored`,
`data-gpc-notice-partial`, `data-gpc-notice-manage` and
`data-gpc-notice-live` attributes; a template without some of them loses
only that part of the notice, never the enforcement.

### HTTP

`GET /global-privacy-control/policy.json` returns the policy for front ends
that do not use Drupal's JavaScript: `enabled`, `accountCookie`,
`consentMode`, `adapters` (each with `blocked` and `allowExplicitOptIn`) and
`notice` (`enabled`, `honoredText`, `partialText`, `manageText`). A decoupled
front end applies it with `navigator.globalPrivacyControl` in the same way
`gpc.js` does. The notice texts are plain text, as an administrator typed
them: escape them before putting them into HTML. The policy is the same for
every page, so it cannot say where a consent manager is switched off; a
decoupled front end that shows the notice must leave it out on those pages
itself.

### PHP

- `\Drupal\global_privacy_control\RequestSignalInterface`, the server-side
  helper:

  ```php
  $cacheability = CacheableMetadata::createFromRenderArray($build);
  if ($this->requestSignal->isOptedOut($cacheability)) {
    // Do not send this visitor's data to the ad platform.
  }
  $cacheability->applyTo($build);
  ```

- `\Drupal\global_privacy_control\AccountOptOutInterface`: read or change a
  user's opt-out record.
- Adapter plugins: implement
  `\Drupal\global_privacy_control\GpcAdapterInterface` (or extend
  `GpcAdapterBase`) with the `#[GpcAdapter]` attribute in
  `src/Plugin/GpcAdapter`, give the adapter its own `<module>.settings` config
  typed `global_privacy_control.adapter_settings`, and attach one script. See
  the three shipped adapters. An adapter whose consent manager can be
  switched off on some pages also implements
  `\Drupal\global_privacy_control\PageEnforcementInterface`, so the notice is
  left out there.
- `hook_global_privacy_control_adapter_info_alter()`: see
  `global_privacy_control.api.php`.

## Troubleshooting

- **A selected tracker still runs.** Check the status report first. The
  usual causes:
  - The consent manager does not block the tracker at all (for example, a
    script it does not know about).
  - The Klaro service is both "required" and "opt-out" (Klaro never blocks
    those).
  - Klaro is not active for the visitor. Klaro blocks scripts only for roles
    with its "use klaro" permission, which it grants to no role when it is
    installed; only while at least one enabled Klaro service is not
    "required"; and never on the pages its "disable" URL patterns match.
  - COOKiES' "COOKiES UI" block is not shown on the page, or not to the
    visitor's role. COOKiES holds services back only where its block is
    shown, so the status report warns when the block has visibility
    conditions. COOKiES looks only at the first COOKiES UI block of the
    theme, even a disabled one, so a disabled block there switches COOKiES
    off everywhere; the status report names it.
  - The page matches one of EU Cookie Compliance's "Exclude paths". There it
    holds back no script for anyone. Its default list covers only back-office
    paths such as `/admin/*` and `/node/*/*`; the status report names any
    path a site adds.
  - Klaro's "Automatic attribution" processors "Process js_alter" or
    "Process page_attachments" are off. Klaro then holds back only the
    scripts the site marks for it by hand.
  - The EU Cookie Compliance consent method has no categories while only
    categories are selected.
- **The site is installed in a subdirectory (for example `/web/`), and the
  status report says EU Cookie Compliance's scripts load anyway or are never
  loaded.** EU Cookie Compliance 1.29 puts the base path in front of what it
  reads from "Disabled JavaScripts". On such a site:
  - a local script attached by a library (most are) is not held back. It
    loads for every visitor before consent, so this module cannot keep it
    off for visitors who send the signal either;
  - a category gains the path (`web/marketing`), so its scripts are never
    loaded, even after consent;
  - only full URLs without a category work as configured.

  This module does not remove those scripts itself: on such a site they
  would then never load for anyone, which the site did not ask for. It
  reports the problem instead, as an error when a script you selected still
  loads. The fix belongs in EU Cookie Compliance; until it is fixed, run the
  site at the web root or use another consent manager. The check reads EU
  Cookie Compliance's own parser, so the warning goes away when it is fixed.
  Sites at the web root are not affected.
- **Nothing happens in Chrome.** Chrome has no built-in GPC setting. Use an
  extension that sets it, or Firefox, Brave or DuckDuckGo.
- **`/.well-known/gpc.json` returns 404.** It is switched off in the
  settings, or the web server answers `/.well-known/` itself. Drupal's
  `.htaccess` and the common nginx recipes pass it to Drupal.
- **The site is in a subdirectory and the status report says the
  well-known resource is "Served in a subdirectory".** The GPC specification
  places the resource at `/.well-known/gpc.json` at the root of the domain,
  and Drupal in `/web/` serves it at `/web/.well-known/gpc.json`, where user
  agents do not look. The specification allows a redirect, so have the web
  server at the root redirect `/.well-known/gpc.json` to the site's copy.
- **The notice does not appear.** It is off until you switch it on, and
  then appears only to opted-out visitors whose browser runs JavaScript.
  With "block" placement, the block must be placed in the active theme. It
  is also left out on purpose where honoring is weaker: on Klaro's "disable"
  URLs, on EU Cookie Compliance's "Exclude paths" (Recent log messages name
  the route and reason), and after an adapter error.
- **`data-gpc-adapter-error` is set on `<html>`.** An adapter found its
  consent library changed, and is keeping the selected services off by a
  cruder route. The status notice is withheld on that page. The browser
  console names what is missing. Check for an update of this module, or
  report it with the library's version.

## What this module does not cover

- **Tags inside Tag Manager that are not Google's.** Consent Mode reaches
  only Google's own tags. A Tag Manager container that is not itself a
  blocked consent service still fires Meta, TikTok, LinkedIn and other tags
  for GPC visitors unless you tell it not to. Either give each such tag
  *Advanced settings » Consent settings » Require additional consent* for
  `ad_storage`, which the module keeps denied, or create a Data Layer
  Variable for `gpc_opt_out` and add `gpc_opt_out does not equal true` to
  each tag's firing triggers. An exception trigger on the `gpc_opt_out`
  event does not stop an "All Pages" tag: exception triggers only match the
  same event.
- **A Google tag that runs before the module's early script.** One pasted
  into the theme's `html.html.twig` above `{{ page.head }}`, or attached as
  `html_head` at a weight below -1000, reads the data layer first. Put it
  after `{{ page.head }}`, or attach it as a library.
- **Site scripts that ask EU Cookie Compliance only whether the visitor
  agreed.** `Drupal.eu_cookie_compliance.hasAgreed('marketing')` answers
  false for a selected category, but `hasAgreed()` without a category only
  says the visitor answered the banner. A script that loads a tracker on that
  alone must also check `Drupal.globalPrivacyControl.isBlocked()`.
- **Sale or sharing outside the browser.** Server-side tagging, data sent
  from your own systems and offline sale or sharing are yours to stop. The
  server-side helper and the account record help, but nothing does it for
  you. A business that sells or shares personal information offline cannot
  rely on the frictionless exception (11 CCR § 7025(g)(3)).
- **Privacy policy statements.** The frictionless exception also requires
  statements in your privacy policy (§ 7025(g)(2)).
- **Visitors without JavaScript.** Their browsers still send `Sec-GPC`, but
  the notice is revealed by the script, so they do not see it. Showing it
  without JavaScript would mean varying every page on the header. Their
  account record is still made, and the trackers that consent managers block
  stay blocked without JavaScript anyway.
- **Records of requests.** California asks businesses to keep records of
  consumer requests for 24 months (§ 7101). The account record keeps the
  last opt-out and the last withdrawal, and the log records each change made
  on the form, but a business's records are its own to keep.
- **Timing elsewhere.** An opt-out recorded on one device reaches the
  person's other signed-in sessions within a minute; a page already open
  there keeps what it started until it is reloaded or restored from the
  back/forward cache.

## FAQ

**Does this replace a cookie banner?** No. It adds GPC to the consent manager
you have. For a US site that wants trackers on unless a visitor opts out, use
Klaro with its services in "opt-out" mode. GPC then switches the selected
ones off.

**Why not read the `Sec-GPC` header on the server?** Cached pages would
either fragment by header or show one visitor's choice to another. The
browser property carries the same signal, and reading it costs nothing on the
server.

**Is this legal advice?** No. Which services count as sale or sharing, and
which states apply to you, are decisions for you and your counsel. The module
makes those decisions effective.

**Does it store personal data?** Only the account opt-out record and the last
withdrawal (timestamps, how each was made, and the administrator's user ID
when one made it) in `user.data`, which is removed with the account or the
module. Explicit per-service opt-ins stay in the visitor's own browser.
Uninstalling leaves the session key and the session cookie the module set
until the session ends or the browser closes; nothing reads them then.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
