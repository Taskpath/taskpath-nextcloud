# Probe: signing in to Taskpath through Nextcloud (design 0083, step 1)

Date: 2026-12-23. Local only: throwaway Nextcloud containers, a stand-in for Taskpath, and
headless browsers on one machine. Nothing here talked to a real Taskpath instance.

## Short answers

| # | Question | Answer (Nextcloud 33.0.9 and 35.0.2; Chromium 161, Firefox 162, WebKit 27.2) |
|---|----------|------------------------------------------------------------------------------|
| 1 | Does a form POST into a new tab from a Nextcloud page work? | **Yes, in all three browsers on both versions**, once the app allows Taskpath's origin in `form-action`. Nextcloud's default CSP is `form-action 'self'`, which blocks the submit in every browser. The robust shape is a real `<form method="post" target="_blank">` that the click submits to the app (variant A below); minting with `fetch` first and opening the tab afterwards is blocked by Chrome's and Firefox's popup blockers when the mint is slow. |
| 2 | Is the session cookie kept on the 303 after a cross-site top-level POST? | **Yes for `SameSite=Lax`** (and `None`): set on the 303 response to the cross-site POST, sent on the redirected GET, in all three browsers on both versions. **`SameSite=Strict` is stored but not sent on that GET**, only from the next request on. No same-site intermediate page is needed for Lax. |
| 3 | What `Origin` arrives on that POST? | **`Origin: null` by default**, in all three browsers, because Nextcloud sends `Referrer-Policy: no-referrer` on every response and an app can't override that header on Apache. With `<meta name="referrer" content="strict-origin">` (or `origin`) in the form page, `Origin` is the instance origin (`https://nc35.test`) in all three browsers. |
| 4 | Can the app read `instanceid`, admin, and app-enabled for the session user? | **Yes, through public API**: `IConfig::getSystemValueString('instanceid')`, `IGroupManager::isAdmin($uid)`, `IAppManager::isEnabledForUser('taskpath', $user)`. Nextcloud itself already refuses the app's routes to users outside the app's groups (412 "App is not enabled") and to disabled users (401). |
| 5 | Which user events fire for disable, delete and group removal? | Disable/enable: `UserChangedEvent` (`feature` = `enabled`, `value`/`oldValue` booleans). Delete: `BeforeUserDeletedEvent` then `UserDeletedEvent`. Group removal, including from `admin`: `BeforeUserRemovedEvent` then `UserRemovedEvent` (group, user). Same on 33 and 35, from `occ` and from the admin API. **Deleting a group, or changing the app's group restriction, fires no per-user events.** The app sees its own `AppDisableEvent`. |

## What this changes in 0083

1. **The form page must not use `no-referrer`.** §5 says the app's form page sends
   `Referrer-Policy: no-referrer`; together with §1's `Origin` check that refuses every
   sign-in, because browsers then send `Origin: null` (Fetch spec, confirmed in all three).
   Nextcloud already sends `no-referrer` on every response, so even without the design's
   header the default is `null`. The app's form page needs
   `<meta name="referrer" content="strict-origin">`; a response header doesn't work, because
   Nextcloud's `.htaccess` unsets the app's `Referrer-Policy` and sets its own. With the meta
   tag, `Referer` is the bare origin (`https://instance/`), never a path, and the ticket is in
   the body anyway. Taskpath's redeem response can keep `no-referrer`. Redeem should refuse
   `Origin: null` (`identity.refused`, wrong origin).
2. **The app's form page needs a CSP allowance**:
   `ContentSecurityPolicy::addAllowedFormActionDomain(<Taskpath origin>)` on that response,
   and the auto-submit script needs the template nonce (`$_['cspNonce']`). Without the
   allowance Chrome, Firefox and WebKit all block the submit (console evidence below).
3. **Step 1 of the flow should be a form submission, not a `fetch`.** "Open in Taskpath" is a
   `<form method="post" action="/apps/taskpath/open" target="_blank">` carrying the
   `requesttoken`; the new tab receives the auto-submitting page. It opens in every browser
   however long the mint takes, and a mint error lands in that tab. Minting with `fetch` and
   then submitting into `_blank` works only while the click's user activation lasts: with a
   6-second mint, Chrome and Firefox blocked the tab (Safari is known to be stricter than
   Playwright's WebKit here).
4. **Keep the session cookie `SameSite=Lax`; don't move it to `Strict`.** The design's
   assumption holds (no intermediate page). `Strict` would drop the session on the 303.
5. **Redeem can't see or end an existing Taskpath session.** The existing `Lax` session
   cookie is not sent on the cross-site POST (only `None` and attribute-less cookies are), so
   §3's "a ticket for another person ends the old session" can only replace the cookie: the old
   `sessions` row is orphaned in that browser, not ended, and lives until it expires. Either
   accept that (it is unreachable from that browser) or don't audit it as "ended".
6. **Events: two gaps and one gift.**
   - Deleting a group fires only `BeforeGroupDeletedEvent`/`GroupDeletedEvent`, no
     `UserRemovedEvent` per member. If the app's allowed group is deleted, the app must list
     the members on `BeforeGroupDeletedEvent` (they are still there) or tell Taskpath to end
     all of the endpoint's sessions.
   - Restricting the app to groups (or changing them) fires `AppEnableEvent` with the new
     `groupIds` (twice), nothing per user. Simplest: report "app access changed" and let
     Taskpath end every session of that endpoint; people sign in again with one click.
   - The app receives its own `AppDisableEvent`, so disabling the app can end every session
     straight away, not only through the 8-hour limit.
   - Use `UserRemovedEvent`, not `BeforeUserRemovedEvent`: the "before" event also fired
     through the admin API for a user who wasn't in the group.
   - Events fire in whichever process made the change (`occ` on the CLI, the admin page or
     API in the web server), synchronously. A report to Taskpath that fails there is lost;
     queue it (a background job with retry) rather than call Taskpath inline.
7. **Logged-out start works as §1 "Starting from Taskpath" says:** a logged-out
   `GET /apps/taskpath/open?return_to=/jobs/12` answers 303 to
   `/login?redirect_url=/apps/taskpath/open?return_to%3D/jobs/12`, so the person lands back
   on the button after signing in. A POST without `requesttoken` answers 412.

Nothing found argues against the ticket design itself.

## Setup

- **Nextcloud:** `nextcloud:33.0.9-apache` and `nextcloud:35-apache` (35.0.2), SQLite, this
  branch's app mounted read-only. `setup.sh` starts them as `tp-probe-nc33` (`127.0.0.1:18433`)
  and `tp-probe-nc35` (`127.0.0.1:18435`), sets `overwriteprotocol=https` and
  `overwritehost=ncNN.test`, points the app's `url` at `https://taskpath.test` and
  `server_url` at the receiver, and creates `alice` and `bob` (group `staff`) and `carol`
  (group `admin`).
- **Three sites over HTTPS on one machine** (`receiver.mjs`): browsers use a local CONNECT
  proxy (`:18480`) that sends `nc33.test`, `nc35.test` and `taskpath.test` to a TLS front
  (`:18443`, self-signed certificate for the three names, HTTP/2 with HTTP/1.1 fallback). The
  front forwards `ncNN.test` to the container and answers `taskpath.test` itself. `.test`
  names are separate registrable domains, so Nextcloud and "Taskpath" are cross-site, as in
  production.
- **The stand-in for Taskpath** (`receiver.mjs`):
  - `POST /api/v1/sign_in_tickets` (plain HTTP on `:18490`, reached from the container as
    `host.docker.internal`): stores the claims, answers a 32-byte base64url ticket.
  - `POST /nextcloud/sign_in`: records `Origin`, `Referer`, `Sec-Fetch-*` and the cookies the
    browser sent, sets four cookies in one 303 (`s_lax`, `s_strict`, `s_none`: all `Secure;
    HttpOnly` with that `SameSite`; `s_unset` without the attribute), redirects to `/landing`.
  - `GET /landing` and `GET /again`: record which cookies arrived.
  - `POST /api/v1/probe/events`: records what the app's event listener reports.
- **The probe in the app** (not product code; files marked PROBE):
  - `lib/Controller/ProbeController.php`, routes in `appinfo/routes.php`:
    - `GET /apps/taskpath/open`: a Nextcloud page (normal layout and CSP) with the buttons.
    - `POST /apps/taskpath/open` (`#[NoAdminRequired]`, CSRF required): reads the claims
      for the session user, mints at the receiver server to server, answers
      `templates/probe-form.php` (auto-submit with the CSP nonce, `form-action` allowance) or
      JSON for variants B and C.
    - `GET /apps/taskpath/probe/whoami`: what the app can read about the session user.
  - `lib/Probe/UserEventsListener.php`, registered in `Application::register` for user,
    group and app events; logs each event's getters to the receiver and the Nextcloud log.
  - `js/probe-open.js`, `templates/probe-page.php`.
- **Browsers:** Playwright 1.66.1's own Chromium 161 (`channel: 'chromium'`, new headless),
  Firefox 162 and WebKit 27.2, headless, `ignoreHTTPSErrors`. Popup blocking switched back
  on (Playwright turns it off): Chromium without `--disable-popup-blocking`, Firefox with
  `dom.disable_open_during_load = true`. **Safari itself was not available; WebKit stands in
  for it.** Playwright's WebKit is not Safari: its popup policy and tracking prevention
  differ, so its popup results say little about Safari, while its cookie, CSP and `Origin`
  behaviour follow WebKit's engine.

### The ways of opening the tab

- **A:** the click submits `<form method="post" target="_blank">` to `POST /open`
  (`requesttoken` in the body); the new tab gets the auto-submit page, which posts the
  ticket to `https://taskpath.test/nextcloud/sign_in`. Run with six referrer/CSP variants:
  `default` (whatever Nextcloud sends), `meta-origin`, `meta-strict-origin`,
  `meta-no-referrer` (a `<meta name="referrer">` in the form page),
  `header-strict-origin-when-cross-origin` (a `Referrer-Policy` header from the controller),
  `no-form-action` (no CSP allowance).
- **B:** the click `fetch`es `POST /open` for JSON, then submits a form into `_blank`.
  Also run with the mint delayed 6 seconds at the receiver, in a fresh browser.
- **C:** the click opens a named blank window first, then `fetch`es, then submits into it.

## Results

Every cell below is the same on Nextcloud 33 and 35. Full per-run data:
`0083-sign-in/evidence/results-{chromium,firefox,webkit}-33-35.json`; one line per attempt in
`0083-sign-in/evidence/summary.txt`.

### 1. A form POST into a new tab

| Variant | Chromium | Firefox | WebKit |
|---------|----------|---------|--------|
| A, with `form-action` allowance | lands | lands | lands |
| A, without it (`no-form-action`) | blocked by CSP | blocked by CSP | blocked by CSP |
| B, fast mint | lands | lands | lands |
| B, 6 s mint | **no tab** (popup blocked) | **no tab** (popup blocked) | lands (see Safari caveat) |
| C | lands | lands | lands |

The CSP messages (quotes normalised):

- Chromium: `Sending form data to 'https://taskpath.test/nextcloud/sign_in' violates the following Content Security Policy directive: "form-action 'self'". The request has been blocked.`
- Firefox: `Content-Security-Policy: The page's settings blocked the loading of a resource (form-action) at https://taskpath.test/nextcloud/sign_in because it violates the following directive: "form-action 'self'"`
- WebKit: `Refused to load https://taskpath.test/nextcloud/sign_in because it does not appear in the form-action directive of the Content Security Policy.`

The form page's CSP with the allowance (Nextcloud 35):
`... script-src 'nonce-…';script-src-elem 'strict-dynamic' 'nonce-…'; ... form-action 'self' https://taskpath.test`.
In the B-with-6-s runs the page logged `mint 200` and `B-slow submitted` in all three browsers;
only WebKit opened the tab.

### 2. Cookies on the 303

Cookies set on the 303 that answers the cross-site POST, and what the browser sent after:

| Cookie | On the redirected GET (`/landing`) | On the next same-site request (`/again`) | On a later cross-site POST to redeem |
|--------|-----------|-----------|-----------|
| `SameSite=Lax` | sent (all three) | sent | **not sent** |
| `SameSite=Strict` | **not sent** (all three) | sent | not sent |
| `SameSite=None; Secure` | sent | sent | sent |
| no `SameSite` | sent | sent | sent (Firefox, WebKit; Chromium too, within its two-minute Lax-allowing-unsafe window) |

Every redeem saw `Sec-Fetch-Site: cross-site`, `Sec-Fetch-Mode: navigate`.

### 3. `Origin` on the POST

| Form page referrer policy | Chromium | Firefox | WebKit |
|---------------------------|----------|---------|--------|
| Nextcloud default (`no-referrer` header) | `null` | `null` | `null` |
| `Referrer-Policy` header set by the app | `null` (header replaced by `.htaccess`) | `null` | `null` |
| `<meta name="referrer" content="no-referrer">` | `null` | `null` | `null` |
| `<meta name="referrer" content="origin">` | `https://nc35.test` | same | same |
| `<meta name="referrer" content="strict-origin">` | `https://nc35.test` | same | same |

(`https://nc33.test` on 33.) With the meta tag, `Referer` was `https://ncNN.test/`; without
it, no `Referer`. Nextcloud's `.htaccess` (both versions):

```
Header onsuccess unset Referrer-Policy
Header always set Referrer-Policy "no-referrer"
```

(`same-origin` on `/login` only.) Not tested: nginx in front of Nextcloud; its documented
config adds the header with `add_header ... always`, which can leave two headers; the meta tag
works either way.

### 4. What the app can read

`GET /apps/taskpath/probe/whoami` as `alice` and as `carol`:

```
{"instance_id":"ocdzkh18bcna","user":{"id":"alice","name":"alice probe","email":null,"enabled":true,"admin":false,"app_enabled_for_user":true,"groups":["staff"]},"app_enabled_groups":"yes","version":"35.0.2.2"}
{"instance_id":"ocr0e6e27xf3","user":{"id":"carol","name":"carol probe","email":null,"enabled":true,"admin":true,"app_enabled_for_user":true,"groups":["admin"]},"app_enabled_groups":"yes","version":"33.0.9.1"}
```

With `occ app:enable taskpath -g staff`: `alice` 200 (`app_enabled_groups` `["staff"]`),
`carol` (admin, not in `staff`) **412 `{"message":"App is not enabled"}`** from Nextcloud before
the controller runs. A disabled user: **401 `{"message":"Account disabled"}`**. So
`isEnabledForUser` is a second check; Nextcloud's middleware is the first. Once on 35 the
first request right after the `occ` change still saw the old value; a repeat test returned
412 from the first request.

The claims arrived at the mint as sent, for example
`{"id":"alice","name":"alice probe","email":null,"enabled":true,"admin":false,...}`: email is
`null` for users without one.

### 5. User events

Triggered with `occ` and with the admin provisioning API (`/ocs/v2.php/cloud/users/...` as
`admin`). Full log: `0083-sign-in/evidence/events-nc{33,35}.log` (identical apart from
timestamps).

| Change | Events, in order | Payload |
|--------|------------------|---------|
| `user:disable bob` / API disable | `UserChangedEvent` | `getUser` (bob, `enabled` false), `getFeature` `enabled`, `getValue` false, `getOldValue` true |
| `user:enable bob` / API enable | `UserChangedEvent` | `getFeature` `enabled`, `getValue` true, `getOldValue` false |
| `user:delete dave` / API delete | `BeforeUserDeletedEvent`, `UserDeletedEvent` | `getUser`; `UserDeletedEvent` also `getUid` |
| `group:removeuser staff bob` / API | `BeforeUserRemovedEvent`, `UserRemovedEvent` | `getGroup` (`staff`), `getUser` |
| removed from `admin` | `BeforeUserRemovedEvent`, `UserRemovedEvent` | `getGroup` (`admin`), `getUser` |
| API removal of a user not in the group | `BeforeUserRemovedEvent` only | |
| `group:adduser` | `UserAddedEvent` | `getGroup`, `getUser` |
| `group:delete temp` (with bob in it) | `BeforeGroupDeletedEvent`, `GroupDeletedEvent` | `getGroup` only; **no per-member event** |
| `app:enable taskpath -g staff` | `AppEnableEvent` ×2 | `getAppId`, `getGroupIds` `["staff"]` |
| `app:enable taskpath` (all users) | `AppEnableEvent` ×2 | `getGroupIds` `[]` |
| `app:disable taskpath` | `AppDisableEvent` | `getAppId` `taskpath` (seen by the app's own listener) |

Each event carried `sapi`: `cli` for `occ`, `apache2handler` for the API. Not tested: users
from LDAP or `user_oidc` (a user disabled at the directory produces no Nextcloud event until a
sync notices), subadmin changes.

## Rerunning it

```
cd dev/probes/0083-sign-in
npm install && npx playwright install chromium firefox webkit
./setup.sh                                  # starts and configures tp-probe-nc33 / tp-probe-nc35
node receiver.mjs &                         # proxy :18480, TLS front :18443, receiver :18490
node run.mjs chromium,firefox,webkit 33,35  # writes out/results-*.json
python3 summarize.py out/results-*.json
docker rm -f tp-probe-nc33 tp-probe-nc35 && docker volume rm tp-probe-nc33-data tp-probe-nc35-data
```

Harness notes: in headless Chromium, a blocked popup once left the browser unable to load
pages, so `run.mjs` starts a fresh browser for the slow-mint attempt and for each version;
and the receiver ignores connections that browsers drop mid-request. Neither affects the
answers above.
