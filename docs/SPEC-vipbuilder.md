# VIP builder (wanportal-addon-nb) — operator + API contract

STATUS: v4 — critic-cleared. Supersedes the 2026-09-24 text. That text is git history of this file, not a second copy. Documents observed behavior. Not an implement-from-scratch contract for a new service.

## 1. Status, audience, and how to read this file

This document is a retroactive contract of the VIP Builder as it exists in
this repository. It is written for two audiences: operators
who drive the page at `/nb/vip.php`, and API callers (page, automation,
playbook) who hit `/nb/api/vip.php`. It does not redesign anything and does
not list wants.

How to read it:

- Sentences under **Observed** describe behavior as it is in the code, with
  `path:line` citations. Paths are relative to `app/` inside the addon
  (`app/api/vip.php`, `app/vip.php`, `app/src/vip_profiles.php`,
  `app/src/auth.php`, `app/src/netbox/client.php`, `app/index.php`,
  `app/.htaccess`). Citation lines were spot-checked against the code.
- Where this file and the 2026-09-24 contract disagree, the code wins; the
  disagreement is named inline and collected in section 12.
- Where the code is silent on a question, this file says so (section 13);
  it does not guess.
- Validation is the authoritative part. When the page and the API check the
  same thing, the API result is what governs; the page's duplicate check
  exists and is documented (section 7A) but the API decides.

## 2. Problem and scope

The VIP Builder is a certmgr-style page where an operator describes an F5 VIP
against objects that already exist in NetBox and netbox-dns: one IP address
(`ipam.ip-address`, role VIP, status Active), optionally one DNS record for
the SSL Common Name. Submit stores the build as the `vip_build` JSON custom
field on the IP, links the record with `vip_ssl`, and links back with
`vip_address` on the DNS record. A playbook outside this addon later consumes
the stored document via `GET action=build`.

The addon is a form + storage contract. It creates nothing in NetBox.

Out of scope, explicitly (none of these happen anywhere in the VIP code
path; it never POSTs, PUTs, or DELETEs, and never calls `/api/extras/`):

- No IP create or reserve. The VIP address and every member address must
  already exist in IPAM.
- No DNS create. The FQDN must already exist in netbox-dns.
- No iRule authoring. The only accepted `irules` value is the configured
  port-80 redirect iRule (builtin `/Common/_sys_https_redirect`).
- No monitor/profile create. The only references allowed are `vip_profiles.php`
  names (section 10).
- No Tower / ansible / webhooks. There is no `run_script` on the VIP path.
- No cert or key upload. Certificates stay on the certmgr page (`api/build.php`
  is a separate certmgr feature that shares only auth).
- No custom-field definition create, retype, or list. The three `vip_*` custom
  fields are created by the operator in NetBox, not by the addon.
- No SPA menu work. The `#/addons/vips` menu entry lives in the SPA shell,
  outside this addon.

## 3. Roles convened and skipped

Convened for this retrospective: Executive (scope and sequencing),
Architect (system boundary, seams, invariants), Engineer (full action matrix,
check order, emitted-document shape), Designer (page controls, operator
failure surfaces), Researcher (claim verification, endpoint inventory),
Security (auth, trust boundary, write/overwrite semantics). Critic pending.

Skipped: Data (the only data concern — how custom fields are read and
written — is covered by Architect/Engineer and verified by Researcher in
section 4 and 9); Testability (the pending Critic scores observability and
testability as its role); Operations (no deploy or change is part of this
job — this file authorizes nothing, section 14).

## 4. Decisions (recorded, not reopened)

These five decisions resolve every disagreement surfaced in the round-1
review. They are observed behavior; where an older artifact says otherwise,
the older artifact loses.

1. **By-name custom fields.** The memory note "custom fields are numeric ids
   21/22/23, write as ids" is wrong for this deployment and is superseded.
   The code reads and writes all three custom fields by name:
   `vip_build_stored()` reads `$custom_fields['vip_build']`
   (`app/api/vip.php:301`), the save PATCH sends `'vip_build'`, `'vip_ssl'`,
   `'vip_address'` as keys (`app/api/vip.php:1252-1262, 1283-1292`). The two
   link fields are written as the linked object's integer id: `vip_ssl` ←
   `(int)$dns['id']` (`app/api/vip.php:1259`), `vip_address` ←
   `(int)$ip['id']` (`app/api/vip.php:1289`). `vip_build` is written as a
   JSON object value `{"build":...}`, not a link and not a string
   (`app/api/vip.php:1258`). No numeric CF id appears anywhere in the addon;
   numeric ids are unresolved and must not be stated as facts (section 13).
2. **Resolution paths differ between `load` and `build`.** `action=load`
   resolves the IP via the record's `vip_address` link when set, loads that
   IPAM object by id, and does not fall back to the A/AAAA value if that link
   load fails (`app/api/vip.php:1055-1108`). The A/AAAA value is the fallback
   only when the link is unset or unusable (`app/api/vip.php:1095-1106`).
   `action=build` resolves the IP from the DNS record A/AAAA value, not from
   `vip_address` (`app/api/vip.php:1214`).
3. **Save is two PATCHes, not one transaction.** PATCH 1 writes `vip_build`
   and `vip_ssl` on the IP (`app/api/vip.php:1252-1262`); PATCH 2 writes
   `vip_address` on the DNS record (`app/api/vip.php:1283-1292`). A
   `failed: "dns_record"` 500 means PATCH 1 already committed and there is no
   rollback (`app/api/vip.php:1294-1303`; no revert code exists). Re-run
   save to finish the reverse link. A build with no SSL Common Name stores
   `vip_ssl` null (clearing a previous link) and skips the DNS PATCH
   entirely (`app/api/vip.php:1249-1251, 1280-1282`), so a prior
   `vip_address` back-link on the record stays and dangles. The old SPEC's
   "one action" framing (`SPEC:127`) is true only at request level.
4. **Overwrite semantics.** API save overwrites with no ETag, no If-Match, no
   version check; last writer wins and nothing compares the old link to the
   new one (`app/api/vip.php:1252-1292`; no conflict detection exists).
   The overwrite-confirm dialog exists only on the page, and only when a
   Load/Import produced an unparseable stored string (`app/vip.php:1472-1477,
   1523-1527`). `POST action=save` alone overwrites a previous build
   silently.
5. **Validation is a deny-list, not an allow-list.** `vip_check_build()`
   (`app/api/vip.php:601-948`) rejects exactly, with no pool-name uniqueness
   check and nothing else:

   - any `irule` key; `irules` other than exactly `[<configured
     https_redirect>]` on a listener whose port is numeric 80
     (`app/api/vip.php:621-625, 653-664`);
   - that redirect listener missing the http profile **as a string equal to
     the map value** (`in_array` strict, `app/api/vip.php:693-696`), or
     carrying any `*_clientssl` profile;
   - cookie persistence without the http profile string;
   - the substring `analytics` in **string** profiles only
     (`app/api/vip.php:720-726` — an analytics profile emitted as
     `{"name":...}` passes); persistence values other than the two
     configured (`app/api/vip.php:731-738`);
   - a pool **object** whose `monitors` key is missing, not a one-element
     array, or not exactly the configured `tcp` or `ping` monitor
     (`app/api/vip.php:753-762`) — a string pool skips that check, and a
     pool object with no monitors does **not** pass;
   - node ports that are not numeric when `nodes` is non-empty; mixed
     member ports on one listener — a hard reject, not a configured bound
     (`app/api/vip.php:765-797`);
   - more than one listener name or VIP address (`app/api/vip.php:801-809`);
     `limit` that is not a non-empty array of non-empty strings; `virtual`
     that is not a non-empty list; a listener that is not an object with
     non-empty `name` and `address`;
   - a listener name that is an IP and is not the VIP address; and when any
     `*_clientssl` profile exists, the SSL Common Name must be a unique
     netbox-dns name, not an IP;
   - the VIP IP missing, ambiguous, or not role value `vip` and status
     value `active` (`app/api/vip.php:874-907`). There is no separate
     check for multiple role or status values;
   - member non-existence (`app/api/vip.php:909-931`).

   Stated once, here: **port 80 with `irules` set and the HTTP profile
   absent is 400, not accepted** — the code requires the http profile, a
   string equal to the map value, on the redirect listener.

   Everything not listed passes and is accepted and stored verbatim:
   `ip_protocol`, `snat`, `source`, `lb_method`, extra non-analytics string
   profiles, analytics-as-object, unknown top-level or pool keys. Two
   listeners may share a pool name with different member ports: the API has
   no pool-name uniqueness check and stores the body (the page may warn;
   the API does not reject). A direct `POST action=validate` with
   `ip_protocol: udp` or extra profile objects is accepted and stored
   verbatim.
6. **Page duplicates the checks in JS.** The old SPEC line "It does not
   duplicate those checks in JavaScript except to disable the button"
   (`SPEC:267-269`) is false. The page re-implements most checks
   (`app/vip.php:960-1097`): member existence, port range, mixed ports,
   missing name/address, empty limit, absent SSL Common Name with
   clientssl, address validity. The API remains authoritative; the page's
   copy exists so the button state and error bullets reflect reality before
   the round trip.
7. **TLS peer verification to NetBox is off** (`app/src/netbox/client.php:
   44-45`, `CURLOPT_SSL_VERIFYPEER => false`, `CURLOPT_SSL_VERIFYHOST => 0`,
   self-flagged at `client.php:16-18`). The caller's Bearer token and the
   server env cross that link unauthenticated. **State it; do not propose a
   fix here** — the in-file comment already names the remedy, and changing
   it is out of scope for this document.

## 5. Assumptions

- **Assumption:** TLS transport between this addon and NetBox terminates on
  trusted infrastructure even though its certificate chain is not verified
  (from `app/src/netbox/client.php:44-45`; the mitigation posture is
  deployment-dependent, not code-verifiable).
- **Assumption:** the playbook that reads `action=build` parses the returned
  document as JSON and tolerates either the `{"build":...}` wrapper or a
  bare build object. Neither the addon nor the old SPEC constrains the
  playbook's parser; nothing in the addon knows whether a playbook
  byte-compares (section 13).
- **Assumption:** the three `vip_*` custom fields exist on their object
  types with matching types in NetBox. If a field is missing, the failure
  surfaces at save as a NetBox PATCH error inside the 500 `failed` response
  — the addon does not pre-validate field existence, and it never creates
  or retypes fields.
- **Assumption:** only one playbook / one operator writes a given VIP at a
  time; the addon's last-writer-wins save does not detect races.

## 6. Where it lives and how it is mounted

- **Page:** `app/vip.php`, mounted at `/nb/vip.php`. A literal file, not
  router-dispatched. `app/index.php` routes `/`, `/api/build`, `/api/show`,
  `/api/import`, `/api/selfsign`, `/swagger`, `/openapi.yaml`,
  `/vip-swagger`, and `/vip-openapi.yaml` (`app/index.php:79-87`; the
  `/swagger` and `/openapi.yaml` cases are certmgr's). It does not route
  `/vip` or `/api/vip`. Both VIP files reach the browser because
  `app/.htaccess:11-13` rewrites only non-file/non-dir URIs, so Apache
  serves `vip.php` and `api/vip.php` directly.
- **Page is unauthenticated HTML.** `app/vip.php` never calls
  `authenticate()`; it includes chrome, config, and profiles only
  (`app/vip.php:53-61`). Anonymous visitors get the full form UI. The page
  holds no data — the token is typed in the browser — but any spec reading
  `/nb/vip.php` as a gated route is wrong.
- **API:** `app/api/vip.php`, mounted at `/nb/api/vip.php`. Requires
  `Authorization: Bearer <token>`; the token is the caller's NetBox token,
  validated live by GET `/api/` against NetBox (`app/src/auth.php:23-42`,
  `app/src/netbox/helpers.php:25-28`, `app/src/netbox/client.php:31-38`;
  the request's header shape is checked in `auth.php:27-31`). NetBox
  object-level permissions are the only authorization — token validation
  proves validity, not `ipam` write permission. The addon adds none.
- **CORS / preflight:** `OPTIONS` answers 204 with CORS headers before auth
  (`app/api/vip.php:953-960`, shown). Responses carry
  `Access-Control-Allow-Origin: *` (`app/api/vip.php:954`, and
  `app/.htaccess:6-9`). So any origin can call the API; the token in the
  header is still required.
- **Token storage:** browser `localStorage` key `wanportal-nb-token`
  (`app/vip.php:559, 706-710`; same key as certmgr at
  `app/frontend.php:419`). Never stored server-side (`auth.php:5-11`).
- **Headers:** `app/.htaccess` sets `nosniff`, XSS-protection, frame-options
  and the CORS block. **No CSP header is set** in either file.
- Page never talks to NetBox directly; every lookup is a fetch to
  `/nb/api/vip.php` (`app/vip.php:681-698`). No session cookie, no GUI-only
  path — the page uses only `fqdn`, `address`, `load`, `validate`, `save`
  (`fetch sites: app/vip.php:749, 826, 885, 1449, 1529, 1536`); `list` and
  `build` exist for automation/playbooks.

Swagger UI at `/nb/vip-swagger`, spec at `/nb/vip-openapi.yaml`; the Try-it-out
server is `/nb` so requests stay on this origin.

## 7A. Required inputs and outputs — Operator on the page

All controls on `/nb/vip.php`, top to bottom. Cited lines are `app/vip.php`
unless marked otherwise.

### Controls

| Control | id | Required? | What it does on success | What the operator sees on failure |
|---|---|---|---|---|
| NetBox token | `netbox-token` | required for any action | Restored from localStorage; keystrokes re-verify pending lookups and member checks (`721-725`, `898-908`) | Empty token: address lookup state turns `error` with "NetBox token required" (`818-821`); Save disabled |
| SSL Common Name | `fqdn` | optional (required when any non-80 listener has Client SSL checked) | Debounced 450 ms `action=fqdn`; unique 200 → green check + "found". If the record's `vip_address` link carries an IP and the address field is empty or already equal, the address is backfilled and the address chain runs — which may auto-load a stored build (`751-770`) | 404 "not found"; 409 "ambiguous (N records)"; network/5xx "lookup failed" (`913-917`). Stale responses discarded silently (`750`) |
| VIP address | `vip-address` | required | Debounced 450 ms `action=address`; qualifies only when `role.value == "vip"` and `status.value == "active"` case-insensitively (`834-837`). A qualifying 200 also auto-fills empty SSL Common Name from `vip_fqdn`, auto-loads any stored build ("Loaded `<fqdn\|ip>`", `838-851`), and shows "found · stored build present — Load restores it" (`928`) | 404 "not found"; 409 "ambiguous"; 500 "lookup failed" + message. Wrong role/status is state `mismatch`, warn color: "found, role <X>, status <Y>" (`852-860`, `930-936`) — no form fill. A non-IP string stays idle, blank line (`813-817`) |
| Limit | `limit` | required | Free-text textarea (one hostname per line) when `VIP_LIMIT_HOSTS` is unset; otherwise multi-select of configured choices whose selected hosts form the union (`502-514`, `633-648`) | Empty → error bullet "limit needs at least one hostname" (`1017-1018`) |
| Listener rows | `listener-add`, `.l-del` | ≥1 | Per row: port (1-65535), monitor tcp/ping, persistence none/cookie/source, HTTP + SSL checkboxes | "listener N: port must be an integer 1-65535" (`985`). Non-80 SSL checked with empty name → "SSL Common Name is required" (`1010-1013`) |
| HTTP checkbox | `.l-http` | optional | Adds the http profile; enables the cookie persistence option (options rebuilt on change, `1322-1336`) | Unchecking HTTP silently drops a selected `cookie` persistence to `none` (`vip.php:1332`) — no message |
| SSL checkbox | `.l-ssl` | optional | Port 80 → emits the `irules` redirect list (label flips to "SSL Redirect", `568-572, 1344-1346`); other ports → emits the `/Common/<base>_clientssl` profile (`1056-1062`) and adds an `ssl_key_cert` entry (`1040-1042, 1094`) | Label switch: the same checkbox changes meaning as the port changes; typing 443 into a row checked at 80 silently turns redirect→clientssl (`1340-1346`) |
| Member rows | `.m-addr`, `.m-port`, `.m-del` | optional (empty members valid) | Existence-only `action=address` per filled address (debounced 400 ms, `874-894`, `1267-1274`); a 200 checks the row's disabled grey checkbox. No role/status gate for members | Anything other than 200 (incl. 409 ambiguous) leaves the checkbox unchecked; at form-check time: "member N address is not in NetBox" (`982`). Blank rows ignored; half-filled rows error (`973-983`) |
| Load existing | `load-btn` | needs FQDN typed | `GET action=load&fqdn=` (`1441-1487`); 200 with parseable build → fills listeners, limit, checkboxes, "loaded N listener(s)"; 200 with empty `vip_build` → clears rows/limit, muted message "no stored build on this IP — form is blank except SSL Common Name and address" (`1460-1466`) | **Load rejects an IP**: with an empty FQDN it answers "type the SSL Common Name to load, then press Load" (`1443-1446`). Non-200 → "load: HTTP nnn — \<error\>" (`1451-1453`). Unparseable stored string → raw value kept in the box, form blanked, and **Save requires a confirm dialog before overwriting** (`1472-1477`, `1523-1527`) |
| Import | `import-btn` | optional | Parses the stored-string box (accepts `{"build":...}` wrapper or bare build, `1376-1384`) and fills the form; FQDN field filled from the first virtual's name **only when it does not equal the address** (`1499-1506`) | Unparseable → text stays in the box, form unchanged, warn "stored string did not parse" (`1493-1496`) |
| Save VIP | `submit-btn` | required | **POST `action=validate` then POST `action=save`** (`1516-1554`). Validate 200 updates the box to the canonical compact line; save 200 → "saved — IP id N, DNS record id N" (`1544-1546`), then both identity lookups re-run | Validate non-200 → "validate rejected the build (nothing saved): \<error\>"; save non-200 after validate → "save failed (validate passed): \<error\>". A `failed: "dns_record"` 500 here **has already committed the IP-side write** (section 9) |
| Stored string box | `stored-line` | dual-purpose display + import | Live compact JSON of the build when valid and **not focused**; focus is never clobbered (`1137-1143`) | — |
| Clear | `clear-btn` | — | Resets inputs, states, rows, box, badge (`1566-1580`) | — |
| Status badge | `status-badge` | — | Idle / Loading / Saving (`1559-1564`); never shows Error or Done | — |

Save button enable-condition (client-side only; the API re-enforces at save):
address state `found` + limit non-empty + token set + (FQDN empty or state
`found`) + zero form errors (`1124-1150`).

Page validation errors render as a bullet list, first 6 shown (`1124-1135`).
The diagram (right pane) redraws on every valid edit; with no valid shape it
shows the placeholder "fill the form — the diagram draws here"
(`1156-1170`).

### The five traps

1. **Green-green DNS/IP mismatch rebinds on save.** A record whose
   `vip_address` points elsewhere backfills the address field only when the
   field is empty or already equal; a field holding a different IP is never
   clobbered, and the FQDN line still reads green "found" (`756-771`). Both
   lookups green, records unrelated → the next Save links them together,
   silently rebinding whatever the record previously pointed at.
2. **Edit identity after Load: Common Name does not reload; the address
   field can.** After Load, both lookups re-run (`1480-1481`). Changing the
   SSL Common Name does not reload anything: the previous build's listeners
   and limit stay in the form and the next Save writes them under the
   changed name. Changing the VIP address field to a different qualifying
   IP **does** re-run the address lookup and can auto-load that IP's stored
   build, replacing the form contents (`app/vip.php:844-851`). A focused
   field is not clobbered by FQDN backfill (`756-771`), but a user edit of
   the address field is a new lookup. Both are true at once: no
   unsaved-changes guard, no re-confirmation.
3. **Load rejects an IP.** `load-btn` reads only the FQDN field
   (`1443-1446`). The IP-based restore exists but happens only by typing (or
   keeping) the IP in the address field, where a qualifying lookup
   auto-loads the stored build (`838-851`). The button label does not say so.
4. **Port-80 checkbox means redirect iRule, not clientssl.** The SSL
   checkbox on a port-80 row emits `irules: [<configured redirect>]`; the
   same checkbox on any other port emits a `_clientssl` profile and requires
   the SSL Common Name. The meaning changes silently with the port value
   (`1340-1346`).
5. **Cookie persistence silently becomes none.** The cookie option exists
   only while HTTP is checked; unchecking HTTP reverts a selected cookie to
   `none` with no message (`vip.php:1322-1334`, drop at `1332`).

## 7B. Required inputs and outputs — API caller

All requests: `Authorization: Bearer <NetBox token>` (except OPTIONS).
Dispatch runs after authentication (`app/api/vip.php:962`), so every
authenticated path below requires a valid token. Error bodies are
`{"error": "<message>", ...}`. Lookup transport failures are 500, never 404
(`app/api/vip.php:260-273`).

Action matrix (`/nb/api/vip.php`):

| action | method | query/body | 200 body | errors | side effects |
|---|---|---|---|---|---|
| `fqdn` | GET (else 405, `968-970`) | `?fqdn=<name>` (400 `{"error":"fqdn is required"}` if empty, `974-976`) | `{"fqdn","id","dns_id","name","zone","type","value","address","address_id"}` (`992-1002`); `id`≡`dns_id`; `address`/`address_id` from the record's `vip_address` link — `''`/null when unset or unresolvable, still 200 when the record exists with no link (`986-989`) | 404 `{"error":"FQDN not found: <fqdn>"}`; 409 `{"error":"FQDN is ambiguous: <fqdn>","count":N}`; 500 transport | none |
| `address` | GET | `?address=<ip>` (400 `{"error":"address is required"}`, `1010-1014`) | `{"address" (as stored, with mask),"id","vip_build" (compact line or ""),"vip_fqdn" ("" when unset/unresolvable),"role","status"}` — `role`/`status` are `{value,label}` or null (`1026-1033`). Existence alone answers 200 | 404 `{"error":"IP address not found: <addr>"}`; 409 `{"error":"IP address is ambiguous: <addr>","count":N}`; 500 transport | none |
| `load` | GET | `?fqdn=<name>` (400 `{"error":"fqdn is required"}` if empty, `1044`) | `{"fqdn","address","id","dns_id","vip_build"}` (`1114-1120`) | Link load fails → its own 404/500; link unset → A/AAAA fallback; empty A value → 404 `{"error":"DNS record has no value: <fqdn>"}` (`1095-1099`); fallback IP missing/ambiguous/transport → 404/409/500; DNS transport → 500 `{"error":"DNS record lookup failed (HTTP n)"}` (`191-196`) | none |
| `list` | GET | none | `{"vips":[{"id","address","fqdn","vip_build"}]}` sorted by address (`1158-1170`). Inclusion = non-empty `vip_build`. `fqdn` derived from `vip_ssl` **without per-row lookup** (`allow_lookup=false`, `1147-1161`): an id-only `vip_ssl` yields `fqdn: ""` | 500 `{"error":"IP address listing failed (HTTP n)"}` (`1130-1135`) | none |
| `build` | GET | `?fqdn=` XOR `?address=` — both → 400 `{"error":"Pass either fqdn or address, not both"}`, neither → 400 `{"error":"Pass fqdn or address"}` (`1178-1187`) | The raw stored document itself `{"build":…}`, Content-Type `application/json`, no wrapper (`498-519, 1173-1221`); legacy string storage echoes as-is | 404 `{"error":"IP address exists but vip_build is empty: <addr>"}` (`503`); 500 `{"error":"IP address exists but vip_build is not encodable JSON: <label>"}` (`509-513`); 404 `{"error":"DNS record has no value: <fqdn>"}` (fqdn path); 404/409/500 from lookups | none |
| `validate` | POST | body `{"build":{…}}`; a bare build object is tolerated (`606-611`) | `{"ok":true,"vip_build":"<compact line that would be stored>"}` (`1234`) | 400 `{"error":"<check message>"}` for every check failure (`1230-1232`); 400 `{"error":"Request body must be a JSON object"}` for non-JSON/non-object (`602-604`) | none — writes nothing |
| `save` | POST | same body, same checks (`1238-1246`) | `{"ok":true,"id":<ip id>,"dns_id":<dns id\|null>,"vip_build":"<stored compact line>"}` (`1308-1313`); `dns_id` null when the build has no SSL Common Name | 400 from checks; 500 `{"error":"Failed to update IP address <id> (HTTP n): <body>","failed":"ip_address"}` (`1264-1273`); 500 `{"...","failed":"dns_record"}` (`1294-1303`) | two PATCHes (section 9) |
| (missing/unknown) | any | — | — | 400 `{"error":"Missing action"}` / `{"error":"Unknown action: <x>"}` (`1316-1321`) | none |
| wrong method on known action | any | — | — | 405 `{"error":"Action <name> expects GET"}` or `{"error":"Action <name> expects POST"}` (`api/vip.php:969,1007,1038,1125,1175,1225,1239`) | none |
| OPTIONS | OPTIONS | — | 204 with CORS headers, before auth (`953-960`) | — | none |

Auth error JSON, two distinct messages (`app/src/auth.php:27-39`):
- Missing or malformed header → `401 {"error":"Missing or invalid Authorization header"}`.
- NetBox rejects the token live → `401 {"error":"Invalid or expired NetBox token"}`.

FQDN normalization: trim, lowercase, strip every trailing dot (`rtrim`, `app/api/vip.php:130`)
(`app/api/vip.php:129-131`); the query tries `fqdn=<name>.` then bare with
`limit=0` (`app/api/vip.php:183-215`). Address normalization: trim, strip the
mask at `/` (`app/api/vip.php:137-145`); query
`ipam/ip-addresses/?address=<bare>&limit=0` matches the host part
(`app/api/vip.php:87-90, 219-227`). `limit=0` is what makes the
unique/ambiguous (0/1, >1) decision sound.

## 8. Stored document shape (what the PAGE emits)

`vip_build` is a JSON object custom field holding `{"build":{...}}`. Reads
also accept a bare build object and legacy single-string storage
(`app/api/vip.php:300-333`; page `parseStored` `app/vip.php:1376-1384`).
Empty is null, `''`, `{}`, or missing.

Key order the page emits, top level and listener level
(`app/vip.php:1043-1098`): **`limit`, `ssl_key_cert` (only when a non-80
listener has Client SSL), `virtual`.** Within a listener: `name`, `address`,
`port`, `ip_protocol`, `source`, `snat`, `profiles`, then optionally
`irules`, `default_persistence_profile`, `pool`, `nodes`.

Correct example, including `limit` (the old SPEC's canonical example omitted
it — section 12, item 1):

```json
{"build":{"limit":["app.example.com"],"ssl_key_cert":[{"name":"app.example.com"}],"virtual":[{"name":"app.example.com","address":"192.0.2.10","port":443,"ip_protocol":"tcp","source":"0.0.0.0/0","snat":"automap","profiles":["/Common/tcp","/Common/http",{"name":"/Common/app.example.com_clientssl","context":"client-side"}],"default_persistence_profile":"/Common/cookie","pool":{"name":"app.example.com_8080_pool","lb_method":"least-connections-node","monitors":["/Common/tcp"]},"nodes":[{"address":"192.0.2.20","port":8080}]}]}}
```

Emitter rules (page-only conventions; section 4, decision 5 for what the API
additionally rejects): `ip_protocol` `tcp`, `snat` `automap`, `source`
`0.0.0.0/0`, `lb_method` `least-connections-node`. Listener `name` is the
SSL Common Name when set, otherwise the VIP address. Pool owner naming
`<base>_<first-member-port>_pool`; siblings sharing the identical member
signature carry `pool:<name>` as a string and omit `nodes`; a listener with
no members emits `nodes: []` and no `pool`. `ssl_key_cert[0].name` is the
common name; the clientssl profile reference is `/Common/<name>_clientssl`
with context `client-side`.

What `validate` accepts that the page never emits: bare build object (no
wrapper), `ip_protocol`/`snat`/`source` values other than the emitter's,
arbitrary extra profiles (only string-profile analytics is
deny-list-checked), arbitrary extra and unknown keys at any level, and
absent `nodes`. A listener `pool` as a **string** name passes untouched;
only a pool **object** monitor list is checked — an object with no
`monitors` is rejected (section 4, decision 5). Two listeners sharing a
pool name with different member ports are stored verbatim: the API has no
pool-name uniqueness check (the page may warn). An IP-shaped listener name
that equals the VIP address (instead of a DNS name) and persistence
`source` without the http profile also pass. All of this passes and is
stored verbatim for the playbook.

## 9. Save write contract and partial-failure remediation

`POST action=save` performs, in order (`app/api/vip.php:1237-1314`):

1. All `vip_check_build()` checks — same as validate, with real NetBox
   lookups (DNS + IP + one IPAM GET per unique member address).
2. **PATCH 1** — `PATCH /api/ipam/ip-addresses/<id>/` with
   `custom_fields: {vip_build: <the {"build":…} object>, vip_ssl:
   <(int) dns id or null>}` (`app/api/vip.php:1252-1262`). Failure → 500
   `failed: "ip_address"`, save exits before touching DNS (clean state).
3. **PATCH 2** — only when the build names a DNS record:
   `PATCH /api/plugins/netbox-dns/records/<id>/` with
   `custom_fields: {vip_address: (int) ip id}` (`app/api/vip.php:1283-1292`).
   Failure → 500 `failed: "dns_record"`.

Partial-failure state and remediation:

- `failed: "dns_record"`: PATCH 1 **has already committed**. The IP carries
  the build and `vip_ssl` → record; the record's `vip_address` points
  elsewhere or unset. No rollback exists. **Remediation: re-run the same
  save** — it is idempotent for an identical body and will complete the
  reverse link. Do not assume a 500 means nothing happened.
- No SSL Common Name: `vip_ssl` is written null (clearing any previous
  link) and the DNS PATCH is skipped (`app/api/vip.php:1249-1251,
  1280-1282`) — the DNS record keeps a stale `vip_address` and the back-link
  dangles. Forward and back are not symmetrically cleared. Remediation for
  the dangling link: clear `vip_address` on the record in NetBox manually
  (the addon never touches it in this branch).
- Overwrite risk: save does not diff any old link against the new one;
  a second save with a different body silently replaces both custom fields
  on the IP and the record's `vip_address`.

## 10. Profile map keys and VIP_* env names

From `app/src/vip_profiles.php:13-21` — each key is a constant name, env
name, and builtin fallback (empty override falls through to the builtin,
`vip_profiles.php:24-43`):

| map key | constant / env | builtin default |
|---|---|---|
| `http` | `VIP_PROFILE_HTTP` | `/Common/http` |
| `tcp` | `VIP_PROFILE_TCP` | `/Common/tcp` |
| `monitor_tcp` | `VIP_MONITOR_TCP` | `/Common/tcp` |
| `monitor_ping` | `VIP_MONITOR_PING` | `/Common/gateway_icmp` |
| `persist_cookie` | `VIP_PERSIST_COOKIE` | `/Common/cookie` |
| `persist_source` | `VIP_PERSIST_SOURCE` | `/Common/source_addr` |
| `https_redirect` | `VIP_IRULE_HTTPS_REDIRECT` | `/Common/_sys_https_redirect` |

The same map is embedded into the page JS and used by the API checks; a
config override changes the emitted profile entries, pool `monitors`,
persistence values, `irules`, and their validation on both sides
(`app/vip.php:562-566`; `app/api/vip.php:661`).

`VIP_LIMIT_HOSTS` (`app/src/vip_profiles.php:55-87`): one option per line; a
line is one host or a comma-separated list; semicolons also separate lines.
Non-empty config switches the page's Limit field to a multi-select whose
selected options union into `build.limit`.

## 11. Failure modes table

| Failure | What the caller sees | Source |
|---|---|---|
| Bad / non-JSON body on validate/save | 400 `{"error":"Request body must be a JSON object"}` (incl. depth overflow at PHP default 512, or non-object body) | `api/vip.php:602-604, 1228, 1242` |
| Missing token | 401 with `Missing or invalid Authorization header` | `auth.php:27-31` |
| Token valid but unauthorized on NetBox objects | 500 with `failed:` naming the first failed PATCH and the NetBox error body verbatim (not 403) | `api/vip.php:1264-1273, 1294-1303` |
| Ambiguous DNS record | 409 `FQDN is ambiguous: <fq>`, `count: N`; page line "ambiguous (N records)" | `api/vip.php:205-212`; `vip.php:915` |
| Ambiguous IP | 409; page marks the VIP field `ambiguous`; a member reported ambiguously shows only "address is not in NetBox" on the page while the API message names the count | `api/vip.php:244-253, 927-930`; `vip.php:982` |
| Wrong role/status on VIP IP | 400 "IP address ... role ... status ..." at validate/save; on the page, mismatch state with the actual labels shown | `api/vip.php:893-907`; `vip.php:852-860` |
| Empty limit | 400 "limit needs at least one hostname" (same bullet on page) | `api/vip.php:811-821`; `vip.php:1017-1018` |
| Mixed member ports | 400 at validate/save; page bullet | `api/vip.php:794-797`; `vip.php:981` |
| Legacy non-JSON `vip_build` | `action=build` echoes the string verbatim with `Content-Type: application/json` (malformed JSON to consumers); `load`/`address` re-emit it as-is; page keeps the raw string and requires confirm before overwrite | `api/vip.php:328-330, 498-519`; `vip.php:1472-1477` |
| `vip_build` present but not an object/array shape (junk) | Read as empty; `action=build` 404s even though garbage exists in NetBox | `api/vip.php:300-314` |
| `vip_build` not encodable (e.g. invalid UTF-8) | `action=build` 500 `vip_build is not encodable JSON: <label>`; `list` shows `vip_build: ''` for that row | `api/vip.php:509-513, 933-937, 1162` |
| `list` with `vip_ssl` a bare id (NetBox serialization) | Row's `fqdn` is `''` (no per-row record lookup in list) | `api/vip.php:1147-1161` |
| `action=build&fqdn=` where value is not the VIP (CNAME, or A pointing elsewhere) | 404 (`DNS record has no value` or IP-not-found), or a 200 for a *different* IP than `load` returns — resolution paths differ by design | `api/vip.php:1214, 1095-1106` |
| Load when `vip_address` points at a deleted IP | `action=load` 404/500 from the link load — never falls back to the A value | `api/vip.php:1055-1108` |
| NetBox transport failure on any lookup | 500 (never 404) | `api/vip.php:260-273` |
| Missing custom-field definitions in NetBox | Surfaces at save only, as NetBox's error inside the 500 `failed` body | `api/vip.php:1264-1273` |
| No body size limit in the addon | Apache defaults apply; a large body reaches `php://input` unchecked | `api/vip.php:1228, 1242` |

## 12. Disagreements with the 2026-09-24 contract

Numbered, old claim vs observed:

1. **SPEC:81 example build omits `limit`** while SPEC:87-89 makes it required
   and `api/vip.php:811-821` rejects its absence. The canonical example
   violates its own contract; see the corrected example (section 8).
2. **SPEC:127 "Submit writes in one action"** — observed: two non-transactional
   PATCHes; `failed: "dns_record"` leaves the IP-side write committed
   (`api/vip.php:1252-1306`). SPEC:129-131 names the failed object accurately
   but understates the committed half.
3. **SPEC:139-140 overwrite-confirm on unparseable stored string** — page-only
   behavior (`vip.php:1472-1477, 1523-1527`); the API has no confirmation;
   `POST action=save` overwrites outright.
4. **SPEC:267-269 "does not duplicate those checks in JavaScript"** — false;
   the page duplicates nearly the whole check set (`vip.php:960-1097`).
5. **SPEC:53 "API responses derive the hostname from the `vip_ssl` link"** —
   with a carve-out: `action=list` derives `fqdn` without per-row lookup
   (`api/vip.php:1147-1161`), so an id-only `vip_ssl` yields `""`.
6. **SPEC:75-76 "API responses carry it as one compact line"** — legacy
   string storage is echoed byte-for-byte (`api/vip.php:328-330, 498-519`);
   "always compact" is not true for legacy records.
7. **SPEC:84-125 reads as a build whitelist** — observed is a deny-list;
   unknown keys, extra profiles, and non-emitter values of `ip_protocol` /
   `snat` / `source` / `lb_method` pass validation and are stored verbatim.
8. **SPEC:88 "No default hosts in the page"** (true) omits the multi-select
   lossy mode: loaded limit hosts matching no configured option are queued
   as a warning and dropped from the set on the next rebuild, so an operator
   can save a reduced limit list with no invalid-input message
   (`vip.php:656-677, 1110-1118`).
9. **SPEC:114-118 cookie persistence rule** states the HTTP coupling the API
   enforces; the page's silent drop of a selected cookie to `none` when HTTP
   is unchecked (`vip.php:1332`) is an additional observable behavior SPEC
   never mentions.
10. **SPEC:264 missing `action` is 400** — code also 400s unknown actions
    with a distinct message (`api/vip.php:1316-1321`).
11. **SPEC:209-211 auth model** is accurate but omits CORS entirely: the API
    answers a wildcard preflight before auth and
    `Access-Control-Allow-Origin: *` on responses (`api/vip.php:953-960`;
    `.htaccess:6-9`).

## 13. Open items (unresolved; one line each, who would resolve)

- **Numeric CF ids 21/22/23** — no source in the addon; would be resolved by
  whoever audits the live NetBox instance's custom-field definitions.
- **netbox-dns trailing-dot `fqdn` field as a product fact** — only a code
  comment (`api/vip.php:83-90`); would be resolved by the netbox-dns
  maintainer against its published API docs.
- **NetBox `address=` host-part matching as a product fact** — only a code
  comment (`api/vip.php:87-90`); same resolution path (NetBox docs/release
  notes for the pinned NetBox version).
- **Whether a playbook byte-compares `action=build` output** — unresolved;
  would be resolved by the playbook owner; if they do, legacy-vs-fresh
  records differ (`api/vip.php:328-330, 498-519`).
- **No body size limit in the addon** — Apache defaults govern; would be
  resolved by whoever owns the addon's container/Dockerfile deciding a
  `LimitRequestBody`.

## 14. What this file does not authorize

This document authorizes no code changes, no PHP edits, and no redeploy. It records what is. It lives at docs/SPEC-vipbuilder.md. Any change to the
behavior described here is a separate, explicitly-scoped task that supersedes
this file.
