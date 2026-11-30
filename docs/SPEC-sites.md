# SPEC — NetBox Sites Report (`/nb/reports/sites.php`)

Status: v1 — critic-cleared. Retroactive spec of the code as it exists. Documented from static reading only; no lab or host names, no runtime probing.
Audience: maintainers of wanportal-addon-nb and future spec readers. This spec authorizes NO code changes; it describes current behavior, including its warts.

## Scope

In scope: the single PHP page `app/reports/sites.php` in the wanportal-addon-nb sidecar — its inputs, outputs, data normalization, error and empty behavior, and how the shared chrome renders it.

Out of scope:
- Writes. The page performs ZERO write operations. Its only outbound HTTP call is a read of `/api/dcim/sites/` (`app/reports/sites.php:196-197`). No POST/PUT/PATCH/DELETE exists anywhere in the file.
- `nat.php` and `zones.php` (covered by the same README but different pages).
- NetBox itself, the NetBox UI, and the sidecar config generation (`/var/www/localhost/htdocs/nb/config.php`) — the page only consumes what that file defines (`app/reports/sites.php:22-25`).

## Where it lives

- `app/reports/sites.php`, served under `/nb/reports/sites.php` (path per `app/src/chrome.php:7,30,171`).
- Reached from the shared topnav under the key `sites` → label "Sites" (`app/src/chrome.php:171`); the page activates that nav item by calling `nb_chrome_topnav('sites')` (`app/reports/sites.php:279`).

## Authentication

The page calls NO authentication function. Grep for `authenticate`/`session`/`auth` in `app/reports/sites.php` returns zero matches. There is no login check, no session start, no role gate anywhere in the file. The page is therefore UNAUTHENTICATED HTML: anyone who can reach /nb/reports/sites.php gets the table.

The NetBox token the page uses is resolved in this order (`app/reports/sites.php:27-33`):
1. `NETBOX_TOKEN` (and `NETBOX_URL`) as PHP constants, if already defined when the page runs — i.e. by the sidecar config file `/var/www/localhost/htdocs/nb/config.php`, which is `require_once`d when readable (`app/reports/sites.php:22-25`).
2. Else the environment variables `NETBOX_TOKEN` / `NETBOX_URL` via `getenv()` (`app/reports/sites.php:29,32`).

If either is empty, the page renders a standalone 500 error page (HTTP 500, `app/reports/sites.php:41-42,87-98`) instead of the table: "NETBOX_TOKEN is not configured…" / "NETBOX_URL is not configured…". Note the error page itself exposes no token value. The token itself is only ever used in the `Authorization: Token <token>` header of the read request (`app/reports/sites.php:117-118`); it is not echoed into the HTML.

## Required inputs

Query parameters — only these two are read in the code:
- `?embed` (presence only, any value): suppresses the topnav for iframe embedding. `isset($_GET['embed'])` at `app/reports/sites.php:230` → `nb_chrome_topnav()` skipped (line 279); the chrome's own embed check also suppresses it (`app/src/chrome.php:163-166`).
- `?format=json`: page returns JSON instead of HTML (`app/reports/sites.php:212-220`). No other parameter is referenced; there is no filter parameter (no `site`, `status`, or similar) despite the NetBox query string inside the code being hard-`status=active` (`app/reports/sites.php:196`).

Token/URL: as per Authentication above.

## Outputs

HTML mode (default):
- Rendered through the shared chrome: `nb_chrome_head()` (`app/reports/sites.php:229,232-278`), optional topnav (line 279), `nb_chrome_foot()` (line 470).
- Title: `<UPPERCASED FIRST DNS LABEL OF SERVER_NAME> :: Network Sites`, defaulting to "NETPING :: Network Sites" when SERVER_NAME is absent (`app/reports/sites.php:233`) — that default string is in the code as written; it is documented here verbatim, not as a host claim.
- Header bar: "sites" h1, a Back button rendered only when `$_SERVER['HTTP_REFERER']` is set (lines 289-293), a Home button permanently hidden via `class="btn d-none"` (lines 294-296), and a "NetBox" button linking to `rtrim(NETBOX_URL,'/') . '/dcim/sites/'` (lines 222-223, 297-300).
- Table columns (thead, lines 319-323): `ID`, `Site`, `Description`, `Physical Address`, `Shipping Address`.
  - `ID` is the custom field `custom_fields.site_id` when non-empty, else the site `name`, else `slug` (lines 169-172).
  - `Site` cell also carries an info icon (`bi-info-circle`, lines 332-334) with the full normalized row JSON in `data-site-info` (HTML-escaped with ENT_QUOTES, line 333).
  - Physical/Shipping cells run through `nl2br(htmlspecialchars(...))` (lines 337-338).
- Modal (lines 348-361, populated by JS): Site ID, BGP AS (ASN), Facility, Time Zone, Contact, Physical and Shipping Address (lines 397-416), plus a Leaflet map (zoom 13, OSM tiles, marker) when LATITUDE/LONGITUDE parse as floats that are non-zero (lines 426-452); otherwise a "No location data available for this site." warning (lines 448-452).
- Table is a DataTable: pageLength 25, sorted by column 0 ascending (lines 376-380). Meta refresh of 300 s (lines 238).
- JS dependencies loaded from public CDNs: jQuery 3.6.0, Bootstrap 5.3.0, DataTables 1.11.5, Leaflet 1.7.1 (lines 239-242, 366-370).

JSON mode (`?format=json`):
- `Content-Type: application/json`, then `json_encode` (pretty-printed) of either `{'error': <message>}` on fetch failure or the full normalized `$sites` array (lines 212-220). Note: HTTP status is 200 even in the error case; the error is only signaled via the JSON body. Exits without chrome output.
- JSON rows use the same normalized keys as the modal data: `ID, SITE, DESCRIPTION, CONTACT, ASN, FACILITY, LATITUDE, LONGITUDE, PHYSICAL, SHIPPING, TZ` (lines 174-186). These keys are not the netbox raw field names (e.g. `asns` is flattened to `ASN`).

## Data fetch and normalization

- Single endpoint: `rtrim(NETBOX_URL,'/') . '/api/dcim/sites/?limit=500&status=active'` (`app/reports/sites.php:196`). Read-only GET, `Authorization: Token <NETBOX_TOKEN>` header, 30 s cURL timeout, SSL peer/host verification DISABLED (`CURLOPT_SSL_VERIFYPEER/HOST = false`, lines 123-124).
- Pagination followed via NetBox `next` links until exhaustion (`app/reports/sites.php:112,144,146-149`); non-200 responses, cURL errors, or JSON decode failures each throw and surface as an error (lines 132-142, 135-137).
- Normalization (`normaliseSite`, lines 154-187): ASN string is built from `site.asns[].asn` joined with ", " (lines 163-165); `ID` from `custom_fields.site_id` falling back to `name` then `slug` (lines 169-172); every other field uses `?? ''` defaults.
- ALL active sites are included — no site_id allowlist — per the code comment and the absence of any filter (lines 199-202), then sorted by `ID` with `strnatcasecmp` (line 205).

## Filters, empty and error behavior

- Filtering: none client-side or user-facing; the only filter is the hardcoded `status=active` on the API call (line 196). No query-param filter exists — do not add one to docs.
- Empty result (`$sites` empty, no error): renders `<p class="text-muted">No sites found.</p>` (lines 343-345).
- Fetch error (cURL/HTTP/JSON/parse): in HTML mode renders a Bootstrap danger alert "Error fetching data from NetBox: <escaped message>" (lines 305-311); in JSON mode the `{'error': ...}` body (lines 214-215). Missing config renders the standalone 500 error page instead (lines 87-98).
- PHP errors are `error_reporting(E_ALL)` but `display_errors` off (lines 15-16).

## Security-relevant notes (documentation only)

- No authentication on the page (see Authentication). The NetBox read token itself never appears in output, but the endpoint is effectively a token-backed proxy for any visitor.
- TLS verification to NetBox is disabled (lines 123-124).
- The Back button uses `$_SERVER['HTTP_REFERER']` only as an `href` after `htmlspecialchars` (lines 289-293) — scheme-relative values could make it a javascript-adjacent vector; recorded as an open item, not a change authorization.

## Agreement / disagreement with reports/README.md

Agrees (README.md `app/reports/README.md`):
- "lists every active NetBox site as a searchable table: ID, site name, description and the physical and shipping addresses" (README lines 3-5) — matches thead lines 319-323.
- Modal with ASN, facility, contact, time zone and a Leaflet map when coordinates exist (README lines 5-7) — matches lines 397-416, 426-452.
- Read-only; only fetches `/api/dcim/sites/` (README lines 9-11) — matches line 196.
- Config from sidecar config.php else NETBOX_URL/NETBOX_TOKEN env vars; tokenless renders an error (README lines 13-15) — matches lines 22-33, 87-92.
- `?format=json` returns site rows; NetBox button jumps to the NetBox UI site list (README lines 17-19) — matches lines 212-220, 222-223.

Disagreements / nuances:
- README says the query option is `?embed=1` (README line 17). The code tests presence, not value: `isset($_GET['embed'])` (sites.php:230) and the chrome's embed check (chrome.php:163-166). Any value, including `?embed=0`, disables the topnav. README's `=1` is conventional, not semantically required.
- The sites.php header comment (lines 3-12) is accurate but says config.php "defines NETBOX_URL / VAULT_PASS" (line 21); the page itself uses only NETBOX_URL/NETBOX_TOKEN — VAULT_PASS is irrelevant here.
- README (line 7) says "refreshes itself every five minutes" — matches the 300 s meta refresh (line 238), but note that only applies to HTML mode; the document doesn't mention the JSON mode has no refresh (trivially true).

## Open items

- Confirm which value of `?embed` the SPA uses and whether README should be tightened to presence-only semantics (no code change implied).
- The disabled TLS verification and unauthenticated page are existing behavior requiring a security decision, out of this spec's remit.
- `escHtml` in the JS escapes JSON-derived rows client-side (lines 459-467); the modal title set at line 422 (`$('#siteModalLabel').text(...)`) uses jQuery `.text()`, which is safe — no open issue, noted for completeness.
- HTTP status 200 with `{"error": ...}` in JSON mode may mislead JSON consumers; behavior documented as-is.

This spec describes only; it authorizes no code changes.

## Framing

These three report URLs omit `X-Frame-Options` so another internal origin can iframe them. `Content-Security-Policy: frame-ancestors *` is set on that response only. Certmgr and the VIP builder still send `X-Frame-Options: SAMEORIGIN`.

