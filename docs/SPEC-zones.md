# SPEC-zones — NetBox prefix zones report

STATUS: v1 — critic-cleared. Retroactive, written from code as it exists; no code changes made or authorized.
Target landing: docs/SPEC-zones.md
Audience: wanportal-addon-nb maintainers and anyone integrating with the Zones report's JSON feed.
Primary source of truth: `app/reports/zones.php` (570 lines). Supporting: `app/reports/README.md`, `app/src/chrome.php`. All citations are `path:line` relative to the repository root.

## 1. Status / audience

- The report is live and served at `/nb/reports/zones.php` (documented in the chrome header comment: `app/src/chrome.php:8`, menu map: `app/src/chrome.php:172`).
- This SPEC is retroactive documentation only. **No code changes are authorized by this document.** Do not edit `zones.php` based on anything here.

## 2. Scope (read-only)

- Read-only: the script only issues HTTP GET requests to NetBox and renders results. It writes nothing to NetBox, no database, no filesystem (`app/reports/zones.php:49-79, 226-297`).
- It logs failures server-side via `error_log` only (`app/reports/zones.php:288`); `display_errors` is off and error reporting is E_ALL (`app/reports/zones.php:26-27`).

## 3. URL

- `https://<host>/nb/reports/zones.php` — topnav link href `/nb/reports/zones.php` (`app/src/chrome.php:172`, `app/src/chrome.php:30`).
- HTML page is the default rendering (`app/reports/zones.php:299-392`).
- `?embed=1` drops the topnav (`app/reports/zones.php:300, 360`). Note: chrome itself also supports an `X-Wanportal-Embed` header path for its own chrome, but the zones page's topnav gate is `isset($_GET['embed'])` only (`app/reports/zones.php:300`); the header behavior lives inside `nb_chrome_head`/`nb_chrome_foot` (`app/src/chrome.php:31`).

## 4. Query parameters the code actually reads

| Param | Where read | Effect |
|---|---|---|
| `format=json` | `app/reports/zones.php:226` | Switches to the JSON API branch (`Content-Type: application/json`, `:227`). Any other value is ignored → HTML page. |
| `all` (presence) | `app/reports/zones.php:239-240, 275-278` | With `format=json`: paginate through the entire NetBox result set (up to 40 page cycles, `:275`) and echo the rows as a **bare array**. `set_time_limit(60)` vs 40 (`:239`). |
| `offset` | `app/reports/zones.php:241, 282` | With `format=json` and no `all`: first NetBox page offset, clamped to `max(0, (int)...)`; echoed back in the response envelope. |
| `embed` | `app/reports/zones.php:300, 360` | Presence only; suppresses `nb_chrome_topnav` in HTML mode. Irrelevant in JSON mode (JSON exits before chrome loads, `:296`). |

There are **no filter, search, sort, or date parameters** on the server side. Mask-length range and status exclusion are hard-coded constants (`app/reports/zones.php:46-47`), not query parameters.

## 5. Hard-coded selection rules

- Mask length range: `21 ≤ mask_length ≤ 28` inclusive (`$zonesMaskLengthGte`/`$zonesMaskLengthLte`, `app/reports/zones.php:46-47`). Implemented as NetBox query args `mask_length__gte` / `mask_length__lte` because NetBox ignores `mask_length__lt`/`__gt` (`app/reports/zones.php:9-11, 44-45, 250`).
- Status exclusion: `status__n=container` (`app/reports/zones.php:250`).
- NetBox page size is fixed at `limit=50` (`app/reports/zones.php:242`); NetBox count is taken from `page['count']` falling back to result count (`:255`).
- All-mode pagination guard: at most 40 cycles (`$guard < 40`, `:275`) — silently truncates very large sets rather than erroring; `done` semantics still report the loop as complete since it never sets an error on guard exhaustion.
- Rows with an empty `prefix` field are silently dropped server-side (`app/reports/zones.php:209-212`).

## 6. Configuration / auth / token

- NetBox config is loaded from `/var/www/localhost/htdocs/nb/config.php` when readable, i.e. `require_once` of the sidecar's config (`app/reports/zones.php:29-32`).
- Fallbacks: `NETBOX_URL` and `NETBOX_TOKEN` PHP constants, else environment variables of the same names (`app/reports/zones.php:34-39`).
- Auth header sent to NetBox: `Authorization: Token <NETBOX_TOKEN>` (scheme assembled as `'Tok' . 'en'` to avoid literal scanning, `:50, 60`) with `Accept: application/json` (`:61`).
- TLS verification is deliberately disabled: `CURLOPT_SSL_VERIFYPEER => false`, `CURLOPT_SSL_VERIFYHOST => false` (`:57-58`).
- Timeouts: connect 10 s, total 30 s per NetBox call (`:55-56, 252`).
- There is **no end-user authentication or CSRF** on this endpoint; any client that can reach `/nb/reports/zones.php` triggers NetBox reads under the server's token. `?format=json&all=1` is linked as "Raw Data" from the page UI (`:369-371`), `target="_blank" rel="noopener"`.
- Missing config in JSON mode: if `NETBOX_TOKEN` or `NETBOX_URL` is empty, a JSON error envelope is returned (see §8, `:228-236`). In HTML mode a missing-config fetch error surfaces later through the fetch loop as the warning path (`:531-536`).

## 7. NetBox endpoints

- `GET {NETBOX_URL}/api/ipam/prefixes/?mask_length__gte=21&mask_length__lte=28&status__n=container&limit=50&offset={offset}` (`app/reports/zones.php:250`). This is the **only** NetBox endpoint used.
- Response handling: HTTP 200 required; non-2xx → `RuntimeException('NetBox returned HTTP <code>...')` (`:71-73`); curl failure → `Could not reach <endpoint> (...)` (`:68-70`); non-JSON body → error (`:74-77`).
- Fields consumed from each prefix record: `prefix` (`:209`), `scope.name` / `scope.display` (`:85`), `tags[].name`, `tags[].color` (`:90-98, 104-116`), `role.name` / `role.display` (`:136`), `vlan.name` (`:146`), `status.value`, `status.label` (`:170, 181`), `custom_fields.environment` (`:221`), `custom_fields.firewall_zone` (`:222`), `display_url` (paged JSON only, `:265`).

## 8. JSON shape (`?format=json`)

### 8a. Paged envelope (no `all`)

```json
{
  "rows":    [ <row>, ... ],
  "offset":  0,
  "next":    50,
  "count":   142,
  "done":    false
}
```
(`app/reports/zones.php:280-286`, `JSON_UNESCAPED_SLASHES`.)

Each **row** object (`zones_row`, `:208-224`, plus paged-only extras `:264-268`):

| Field | Source | Notes |
|---|---|---|
| `scope` | `scope.name ?? scope.display`, trimmed; if scope empty and tags non-empty, tags only; joined with `", "` (":121-129, 215") | Comma-joined text form of the Scope cell. |
| `tags` | `tags[].name` joined with `", "` (`:88-100`) | Duplicate of the tag part of `scope`. |
| `cidr` | `prefix.prefix` (`:209, 217`) | Rows without it are dropped (`:209-212`). |
| `role` | `role.name ?? role.display`, else `vlan.name` (`:218, 132-147`) | Empty string when both are absent. |
| `status` | `status.label ?? status.value` (`:219, 166-171`) | |
| `status_color` | map from `status.value`: container→gray, active→blue, reserved→cyan, deprecated→red; else `''` (`:177-189`) | |
| `environment` | `custom_fields.environment` mapped: prod→Production, dev→Development, test→Test (UAT); anything else → `''` (`:195-206, 221`) | Not case-insensitive beyond simple lower/trim (`:199`). |
| `zone` | `custom_fields.firewall_zone`: text before first `-`, uppercased, non-A–Z stripped (`GREEN-dmz` → `GREEN`) (`:153-164, 222`) | Empty string if not scalar/empty. |
| `link` | `prefix.display_url` (paged mode only, `:265`) | |
| `scope_name` | same as scope name alone (paged mode only, `:266`) | |
| `tag_pills` | array of `{name, color}` per tag; `color` lowercased hex stripped of `#`, kept only if 3 or 6 hex digits, else `''` (paged mode only, `:102-119, 267`) | |

- `next` = `offset + count(results)` (`:271`); `done` = `next >= count || results empty` (`:272`).
- On any Throwable: envelope `{ "error": <message>, "rows": [], "done": true, "count": 0 }` with HTTP 200 (`:287-295`); message is also `error_log`'d (`:288`).

### 8b. Raw array (`?format=json&all=1`)

- A bare JSON **array** of the same row objects **without** `link`, `scope_name`, or `tag_pills` (`app/reports/zones.php:276-279, 264-268`). This is what the "Raw Data" button fetches (`:369`).
- Missing-config case is still the envelope `{"error": ..., "rows": [], "done": true, "count": 0}` (`:228-236`) — note: an `all=1` request with no config returns the error **envelope**, not a bare array, so consumers must distinguish.

## 9. HTML rendering

- Chrome: `nb_chrome_head('Zones', ...)` / `nb_chrome_topnav('zones')` / `nb_chrome_foot` (`app/reports/zones.php:302-359, 360, 570`). Page title "Zones" (`:303, 365`).
- Data source: the client `fetch`es the page's own paged JSON starting at offset 0 and follows `data.next` until `done` (`:526-567`).
- Columns (header `<th>` order, `:380-387`):
  1. **Scope** — scope name as a `badge scope-pill` chicklet, then each tag as its own chicklet in the tag's NetBox color (`#hex` background, luminance-based text color); uncolored tags get `bg-secondary`; empty cell → em dash (`:442-451, 429-441`).
  2. **CIDR** — the prefix string; linked with `class="cidr-link"` to `row.link` (`display_url`) in a new tab when a link exists, plain text otherwise (`:484-497`).
  3. **Role** — plain text, em dash when empty (`:408-410, 546`).
  4. **Status** (`th class="text-center"`) — centered chicklet: gray/blue/cyan/red classes (`bg-nb-gray`, `bg-nb-blue`, `bg-nb-cyan`, `bg-nb-red`) matching NetBox GUI colors, other labels `bg-secondary`, empty → dash (`:452-463, 499-507`, colors defined `:350-353`).
  5. **Environment** — plain text, em dash when empty (`:408-410, 548`).
  6. **Zone** (`th class="text-center"`) — centered chicklet colored by color word: GREEN→`bg-success`, YELLOW→`bg-warning text-dark`, ORANGE→`#fd7e14` custom, RED→`bg-danger`, BLACK→black custom; unknown → `bg-secondary`; nonempty but unmapped → the raw word text; empty → dash (`:400-407, 464-469, 509-517`, orange/black styles `:341-349`).
- Empty table language is `'Querying NetBox…'` until an error arrives, when it becomes `'No data available in table'` (`:518, 534`). So a **successful but empty data set is not visibly distinguished from the loading state**.
- Data table: DataTables 1.11.5 + Bootstrap 5.3, pageLength 25, default sort column 0 ascending ("Scope", `:471-473, 394-397`). Sort/search are client-side DataTables behaviors over loaded rows only; there is no server-side sort parameter.
- Status line (`#zoneStatus`): "Querying NetBox for prefixes…" → "Loading prefixes N of M…" → "Loaded <rows>" or "Stopped" (`:368, 553-564`).
- Loading failure (fetch/network): warning + "Stopped" (`:562-565`).

## 10. Errors, warnings, empty states

- NetBox unreachable / HTTP error / bad JSON server-side: caught in the JSON branch; the paged JSON returns the error envelope; the browser shows the message in the `#zoneWarn` alert (`alert alert-warning`, `:375, 522-525, 531-536`). The HTML page itself still renders; it does **not** die (`:22-23`).
- `done` never true / infinite loop: bounded by the 40-cycle guard server-side (`:275`); client stops when `done` (`:555-558`).
- No config: JSON-mode error envelope `NETBOX_URL or NETBOX_TOKEN is not set on this sidecar.` (`:230`).

## 11. README disagreements / gaps

Source: `app/reports/README.md` (zones portion: lines 24–36; the file title is still "reports: NetBox sites table", `README.md:1` — the zones text has no heading of its own).

1. README documents the mask range, container exclusion, CIDR link, Scope/tag chicklets, columns, and status colors, and all of that matches the code (`README.md:24-36` vs `zones.php:46-47, 250, 218, 195-206, 153-164`).
2. README omissions: it does not document `?format=json`, `?all`, `?offset`, the JSON envelope shapes, the 40-cycle guard, the fixed `limit=50`, the token/TLS/auth behavior, or the Raw Data button. `?format=json` for sites is mentioned at `README.md:17-18` only.
3. Potential reader trap, not a code bug: README says "the raw JSON dump does not include the link" (`README.md:28-29`). This is true only of the `all=1` bare array (`zones.php:264-268`); the **paged** `?format=json` response *does* include `link` (`:265`). The spec above makes the per-mode distinction explicit.
4. README: "an em dash when both are empty" for Role (`README.md:31-32`) — consistent with the JS `cell()` dash (`zones.php:408-410, 546`).
5. README: "Without a token the page renders an error instead of the table" (`README.md:15`) is written for sites.php; for zones the actual behavior in JSON mode is the error envelope and in HTML mode the warning alert — not a page-level error replacing the table (see §10).

## 12. Open items

- Confirm whether the client-side sort default (Scope asc) matches the intended UX; it is a DataTables client default, not server-backed (`zones.php:473`).
- The 40-cycle guard silently truncates result sets larger than ~2000 matching prefixes; there is no flag in the response indicating truncation (`:275`) — a candidate future fix, not authorized here.
- Empty-but-successful datasets are indistinguishable from the loading state in the table body language (`:518, 534`).
- `X-Wanportal-Embed` header mode exists in chrome (`chrome.php:31`) but the zones topnav gate is only `?embed` (`zones.php:300`) — behavior under the header embed path is defined by chrome internals, unverified here.
- README has no heading/docs structure for zones beyond its appended paragraph (`README.md:1, 24-36`).

## 13. Change policy

This SPEC describes behavior as found on disk on 2026-11-30. **No code changes are authorized by this document.** Any change to filters, JSON shape, or endpoint behavior requires updating `app/reports/README.md:24-36`, this SPEC, and the chrome comments (`chrome.php:8, 30, 172`) together.

## Framing

These three report URLs omit `X-Frame-Options` so another internal origin can iframe them. `Content-Security-Policy: frame-ancestors *` is set on that response only. Certmgr and the VIP builder still send `X-Frame-Options: SAMEORIGIN`.

