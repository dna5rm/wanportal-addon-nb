# SPEC: Public IPs page (`/nb/reports/nat.php`)

**Status:** v2 — round-1 defects closed against nat.php. Retroactive spec, written from the code. Implementation file: `reports/nat.php` (`app/reports/nat.php`). Operator-facing name: **Public IPs**.
**Target:** `docs/SPEC-public-ips.md`.
**Audience:** anyone changing, reviewing, or documenting the Public IPs report; the addon must not be edited to alter behavior described here without updating this spec.

## Scope
The single page `/nb/reports/nat.php` and its JSON data URL. Covers what the page lists (NetBox IP addresses with the `nat` custom field), the table columns, the JSON contract, empty/error behavior, NetBox endpoints touched, and auth. Does not cover other reports (`sites.php`, `zones.php`) beyond where the README describes them together.

## URL
- Page: `/nb/reports/nat.php` — menu registration `app/src/chrome.php:173` (`'nat' => ['/nb/reports/nat.php', 'Public IPs']`); also declared in `app/src/chrome.php:9`.
- Self-reported in chrome doc comment: `app/src/chrome.php:9`.
- Raw-data link on the page points to `/nb/reports/nat.php?format=json&all=1` (`app/reports/nat.php:595`).

## Query parameters the code reads
- `format=json` — switches from HTML to the JSON data endpoint (block starts `app/reports/nat.php:457`; guard `$_GET['format'] === 'json'`). Any other value, or absent → HTML page.
- `all` — presence alone (any value) makes the JSON fetch follow every page server-side and emit a bare JSON array (`app/reports/nat.php:470-471`, `515-518`); loop capped at 40 pages (`:515`). `all=1` is the form the page's Raw Data button uses.
- `offset` — JSON paging start (default 0, negative clamped to 0) (`app/reports/nat.php:472`, echoed back `:522`; used again by the browser loop `:707, :732`). When `all` is present, offset is forced to 0 and any caller-supplied `offset` is ignored (`:472` — `$offset = $wantAll ? 0 : max(0, …)`).
- `embed` — HTML only: presence drops the topnav (`app/reports/nat.php:540, :586`).
- Nothing else is read; there is no search/filter parameter.

## Row criteria (what an address must satisfy to appear)
1. NetBox ipam.ip-address with `custom_fields.nat` passing `nat_is_set()` — true only for boolean `true`, integer `1`, or the string `"true"` case-insensitively (`app/reports/nat.php:43-48`, applied at `:488`). Missing, boolean `false`, `0`, `"false"`, and `"yes"` are all excluded.
2. The API filter `cf_nat=true` is only a hint (unknown filters are ignored by NetBox); every row is re-checked against `nat_is_set` client-side (`app/reports/nat.php:14-15`, enforced at `:488`).
3. `ip['address']` must be non-empty and have a non-empty host part before the first `/` (`app/reports/nat.php:491-495`) — otherwise the row is skipped.
4. Tags are carried through but not required.
5. A missing parent prefix does NOT exclude a row (there is no parent-prefix lookup on the live path — `nat_network_cidr` just returns the CIDR string, or `''` for input without a slash; see CIDR column below). Pagination not finishing (`done=false`) just means the browser keeps fetching; `done` is `true` when `$next >= $count` or the page results array is empty (`$next = $offset + count($results); $done = $next >= $count || $results === [];` `app/reports/nat.php:511-512`).

## Columns (HTML table, DataTables)
Header order `app/reports/nat.php:607-611`; rendering `:626-655`, `:718-724`:
- **Address** — host portion of `ip.address`; bold link to `row.link` (`display_url`) when present (`:630-643`, class `addr-link`, target=_blank). Sorts/searches as the plain address. Em dash when missing.
- **Tags** — rendered as pills (chicklets) in NetBox tag color with luminance-chosen text color (`tagPill` `:683-695`, `textOn` `:670-682`); scope-pill slot exists in the renderer (`pillRow` `:696-705`) but this page passes no scope, so scope never renders. Em dash when no tags.
- **CIDR** — network of the address field computed server-side (`nat_network_cidr` `:418-421+`): IPv4/IPv6 masked network + prefix length; unparseable input falls back to the raw address. If the address has no slash, `nat_network_cidr` returns `''` (`:418-421`) and the HTML renders that empty string as an em dash. There is no parent-prefix lookup on the live path producing this column.
- **Hostname** — `dns_name`, plain text (`:502`, `:723`).
- **Description** — `description`, plain text (`:503`, `:724`).
- This page does NOT show Scope/site, Status, Role, Zone — those belong to zones.php. There is no parent-prefix lookup on this page: `nat_scope_label`/`nat_lookup_parents`/`nat_bucket`/`nat_parent_prefix` exist in the file (`:106-181, :183-199, :350-412`) but the JSON/HTML paths never call them.

## JSON shape
Two dialects:

**Normal paging (no `all`):** one object per request (`app/reports/nat.php:520-526`):
```json
{"rows":[row…], "offset":<int echo of request offset>, "next":<int next offset>, "count":<NetBox total>, "done":<bool>}
```
Each `row`: `address` (host only), `raw` (original `ip.address`), `cidr` (network/prefix string), `tags` — `nat_scope_cell('', $tags)` (`:501`): the U+2014 em dash when the tags list is empty (`nat_scope_cell` returns em dash for empty parts `:209-211`), otherwise the comma-joined tag names (`:212`); `hostname`, `description`, plus `link` (NetBox `display_url`) and `tag_pills` (`[{name,color}]`, no `#`, 3/6-hex-validated else `""`) only when `!wantAll` (`:505-508`).
- On config missing: `{"error":"NETBOX_URL or NETBOX_TOKEN is not set on this sidecar.","rows":[],"done":true,"count":0}` (`:459-467`).
- On NetBox failure: `{"error":"<message>","rows":[],"done":true,"count":0}` (`:527-535`); also `error_log`ed (`:528`).

**With `all`:** bare array of row objects without `link`/`tag_pills` (`:505-508`, `:516-518`).

Content-Type is `application/json` (`:458`).

## Empty / error behavior
- HTML: table body starts empty with `emptyTable: 'Querying NetBox…'` (`:654`); status line `natStatus` reads "Querying NetBox for NAT addresses…" server-side text (`:594`).
- JSON error → the page shows it in the `#natWarn` alert, sets status "Stopped", switches empty table text to "No data available in table" (`:711-717`); network/parse failure of the fetch → generic warning "The report stopped loading. Refresh to continue." and "Stopped" (`:737-740`).
- Success: browser refetches `?format=json&offset=<next>` until `done`, status shows "Loading addresses N of M…" then "Loaded <table row count>" (`:706-744`, recursion at `:732`).
- Unreachable NetBox does not die() — empty table + warning (header comment `:16-17`).
- PHP errors are suppressed from output (`error_reporting(E_ALL)`, `display_errors 0` `:23-24`).

## NetBox endpoints
Read only (GET), base from config:
- `GET {NETBOX_URL}/api/ipam/ip-addresses/?cf_nat=true&limit=50&offset={offset}` — `app/reports/nat.php:480-484`. Page size fixed at 50 (`:473`). Uses NetBox's count/done semantics; no paginated follow in the server loop unless `all` is set (same endpoint re-requested with growing offset, max 40 iterations).
- Only these endpoints are hit by active code paths. The unused helpers reference `/api/ipam/prefixes/?contains=…&limit=20` (`:354`) — not called on this page.

## Writes
None. Pure read/report.

## Token / auth
- Config: `require` of `/var/www/localhost/htdocs/nb/config.php` if readable (`:26-29`); falls back to `NETBOX_URL` / `NETBOX_TOKEN` env vars (`:31-36`). Missing either → immediate JSON error for `format=json` requests (`:459-467`); for the HTML page PHP proceeds (chrome/head still renders) — note the page itself has no auth gate of its own.
- Requests use `Authorization: Token <token>` (scheme assembled as `'Tok' . 'en'`, `:61, :79, :267, :277, :305, :356`) and `Accept: application/json`.
- TLS verification is disabled for all NetBox calls — `CURLOPT_SSL_VERIFYPEER`/`VERIFYHOST` both false (`:76-77, :274-275, :315-316, :366-367`); header comment justifies with private CA (`:75`).
- No user session/auth on the page beyond the addon chrome (`nb_chrome_head`, `nb_chrome_topnav` `:539, :586`).

## README disagreements
README `app/reports/README.md:21-22`:
- README (line 22) says the raw dump (the `all=1` output) "does not include the link" — matches code (`:505-508`), but the README does not mention `tag_pills` also being omitted there; both extras are dropped together, not just the link.
- README (line 22) says "Tags (each tag as a chicklet)" — true of HTML, but the JSON `tags` field is `nat_scope_cell('', $tags)` (`:501`): the em dash when empty, else a comma-joined string; only `tag_pills` is the structured form. Also the README omits that the HTML renderer has an (unfed, on this page) scope pill slot (`:696-705`).
- README title/header says "reports: NetBox sites table" (line 1) though it also describes nat.php and zones.php — stale heading, not a behavior disagreement.
Otherwise README matches the implementation.

## Open items
1. Why do `nat_scope_label` / `nat_lookup_parents` / `nat_bucket` / `nat_parent_prefix` / `nat_fetch_all` / `nat_fetch_parallel` exist in nat.php (`:106-181, :183-199, :58-103, :301-342, :350-412`)? The spec describes them as dead code on this page; confirm whether zones.php or another consumer imports them, or whether they should be removed from this file (not done in this task — no code changes).
2. `tags` in the row JSON is `nat_scope_cell('', $tags)` (`:501`) — em dash when empty, else comma-joined — while the table uses `tag_pills`: is the string form (including the em dash placeholder in raw dumps) intentional for raw-dump consumers, or should it become an array in a v2?
3. The `all` loop guard is 40 pages × 50 rows = 2000 rows silently truncated for larger datasets (`:515`) — document or raise.
4. `CURLOPT_SSL_VERIFYPEER=false` (`:76-77` etc.) is called out in the comment as needed for private CA but is a real security tradeoff worth a documented decision.
5. The "Scope" column header never applies on this page; the renderer (`pillRow` scope param) is shared with zones.php — worth noting in any cross-page refactor.
6. README heading (line 1) should be broadened beyond "sites table" to cover nat.php and zones.php.
7. No spec yet for how `display_url` behaves if NetBox ever omits it (current code treats empty as no-link, plain text) — behavior is defined but worth a UI decision.

## No code changes
This spec authorizes no code changes.

## Framing

These three report URLs omit `X-Frame-Options` so another internal origin can iframe them. `Content-Security-Policy: frame-ancestors *` is set on that response only. Certmgr and the VIP builder still send `X-Frame-Options: SAMEORIGIN`.

