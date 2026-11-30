# Cert builder (wanportal-addon-nb) — operator + API contract

STATUS: v3 — critic-cleared. Lives at `docs/SPEC-certbuilder.md`.
Documents observed behavior. Not an implement-from-scratch contract.

## 1. Status, audience, how to read

- Status: retroactive contract of certmgr as it exists. Nothing here is a
  proposal.
- Audience: (a) the operator driving the console at `/nb/`, (b) the API
  caller scripting against `/nb/api/*`.
- How to read: every behavioral claim below cites `path:line` relative to
  the app root (`app/`). **Code wins over README.** Where wording describes
  README language that the code contradicts, the disagreement is numbered in
  §10. Claims marked *unresolved* could not be confirmed by reading the code
  and must not be treated as fact.
- All example hostnames use `app.example.com`.

## 2. Problem and scope

certmgr manages SSL certificates end to end — build a key+CSR, show the
stored material, import a CA-signed cert, mint a self-signed test cert.
**NetBox DNS-record custom fields are the only persistent store**
(README:44-49; `src/ansible/build.yml:165-167`, `src/ansible/import.yml:131-134`).
Transient disk writes exist where newline preservation requires them: the
import wrapper writes the certificate PEM to a temp file
(`mktemp`, chmod 600; `src/ansible/import_ssl_cert.sh:23-26`) and unlinks it
via an EXIT trap (`import_ssl_cert.sh:26`). The vault password is never
written to that file. No other build/show/selfsign artifact is persisted
to disk. All crypto is delegated to Ansible wrappers that PHP shells out
to per request (`src/utils.php:90-141`).

**Out of scope:** the VIP builder (`/vip-*` routes, `vip-openapi.yaml`),
certificate installation on devices, and creation of custom-field
definitions in NetBox (the fields must already exist; certmgr only writes
values).

## 3. Roles

Convened: Architect, Engineer, Designer, Researcher, Security — each
contributed a findings pass; all claims below were spot-checked against the
code before inclusion. Critic: v1 blocked; corrections incorporated in v2. Critic round 2 (v3):
citation line numbers corrected against the addon and two completeness gaps
closed (import text/plain body; 500 script-not-found on all four endpoints).
Skipped: **Data** (covered by the
same reads), **Operations** (no deploy in scope).

## 4. Decisions, not reopened

1. **Code wins over README.** Where README and code disagree, the SPEC
   records the code.
2. **`owner_group` is not a NetBox field.** It reaches NetBox only as the
   CSR subject OU (`src/ansible/build.yml:206`). The `ssl_owner` write is
   commented out at `src/ansible/build.yml:164` and `:184`; an API caller
   cannot persist owner_group.
3. **`/api/show` returns decrypted key material by design**, gated only by
   the caller's NetBox token (`src/ansible/show_ssl_cert.sh:25,44-51`).
4. **The console page is unauthenticated.** Router does no auth
   (`index.php:23-26,56-104`); the page is a client for the API and the
   token lives in the browser's localStorage (`frontend.php:419-431`).
5. **API requires Bearer = caller NetBox token**, validated live per
   request (`src/auth.php:23-42`; probe in `src/netbox/helpers.php:25-28`).
6. **TLS verification is off and is stated here, not fixed**: PHP curl
   `CURLOPT_SSL_VERIFYPEER => false`, `VERIFYHOST => 0`
   (`src/netbox/client.php:44-45`) and `validate_certs: false` in the
   playbooks (`src/ansible/build.yml:70,141,168,188`).

## 5. Assumptions

- NetBox hosts the netbox-dns plugin; zones and records endpoints exist.
- The four `src/ansible/*.sh` wrappers are deployed mode 755 — a non-755
  wrapper turns every cert op into HTTP 500 (`src/utils.php:97-99`).
- `config.php` mirrors `config.php.example` (`app/config.php.example`);
  `SCRIPT_TIMEOUT = 300` (`config.php.example:50`) is defined but **never
  used** in `src/utils.php` — there is no server-side timeout kill.
- The `?fqdn=` record filter used by the playbooks
  (`build.yml:21,65`) is a netbox-dns plugin feature relied on by the code;
  whether NetBox supports it is a product fact that is *unresolved* in this
  review (the PHP helpers never use it — they filter by `name` + `zone_id`,
  `helpers.php:90`).
- The self-sign 365-day lifetime is believed to live in `selfsign.yml`; the
  lifetime itself is *unresolved* (selfsign.yml only partially read).

## 6. Where it lives

Run under the wanportal web root at the `/nb/` path prefix (via
`.htaccess` rewrites to the router). There is no literal `cert.php` / `nb.php`
file — routes map to `api/*.php` handlers:

| Route (under `/nb/`) | Handler | Auth | Behavior |
|---|---|---|---|
| `/` | `frontend.php` | none | unauthenticated console page |
| `POST /api/build` | `api/build.php` | Bearer | key + CSR, NetBox write |
| `POST /api/show` | `api/show.php` | Bearer | decrypt + return stored material |
| `POST /api/import` | `api/import.php` | Bearer | store CA-signed cert |
| `POST /api/selfsign` | `api/selfsign.php` | Bearer | ephemeral self-signed cert |
| `/swagger`,`/openapi.yaml` | static | none | API docs (`index.php:79-87`) |
| `/vip-*` | static | none | out of scope here |
| anything else | — | none | 404 `{"error": "Not found"}` (`index.php:99-103`) |

OPTIONS is answered 200 before routing, unauthenticated (`index.php:50-53`).
`authenticate()` runs inside each API endpoint, not in the router
(`build.php:31`, `show.php:27`, `import.php:30`, `selfsign.php:30`).

## 7. Required inputs, outputs, jobs and traps

### 7.1 API matrix (all endpoints POST, JSON body, Bearer header)

**POST /api/build** (`api/build.php:39-80`)
- Required: `common_name` (lowercased+trimmed, :39); `owner_group` (:40).
- Optional: `reference_number` (empty → null, :65) — becomes the **CSR
  common name instead of the FQDN** (`build_ssl_cert.sh:21,26` →
  `build.yml:200`); `subject_alt_names` (array, default `[]`, :66, always
  present in the wrapper payload — see selfsign below for the absent-SAN
  behavior; it is the same here).
- Success 200: raw wrapper output. JSON Accept → wrapper JSON
  `{action:"build", common_name, csr, success}` (`build_ssl_cert.sh:47-56`);
  text/plain → playbook banner + raw output. The CSR is scraped from
  playbook stdout (`build_ssl_cert.sh:45`) — stdout noise between the
  PEM markers corrupts the CSR.
- Side effects: playbook reuses the existing vaulted `ssl_privkey` when
  present (`build.yml:79-110`), otherwise generates a new key and writes
  `ssl_privkey` (vaulted, vault id from `SSL_VAULT_ID`) to the record
  (`build.yml:165-167,185-187`); the playbook itself creates the DNS A
  record in a zone picked by its own algorithm — zones whose name is a
  substring of `common_name`, sorted by zone name, last wins
  (`build.yml:144-146`, record creation `build.yml:123-171`,
  loopback fallback `build.yml:123-130` — dig lookup defaults to
  `127.0.0.1`, explicit fallback when the answer is `NXDOMAIN`/empty/none).
  **The PHP longest-suffix
  helper `netbox_match_zone` (`helpers.php:56-69`) is NOT used by build:**
  `api/build.php` loads only config/auth/utils (build.php:25-27) and never
  `helpers.php`. The helper exists and is called only where `helpers.php`
  is loaded — show (`show.php:25`) and import (`import.php:26`).
- **Lock: yes.** Per-FQDN. Errors (quoted):
  405 `{"error":"Method not allowed"}` (build.php:34);
  400 `{"error":"common_name is required"}` (:45);
  400 `{"error":"owner_group is required"}` (:49);
  409 `{"error":"A build is already in progress for: <cn>"}` (:58); 401;
  500 `{"error":"Script not found or not executable: <path>"}` when the
  wrapper is missing/non-executable (`utils.php:97-99`). This 500 applies
  to all four endpoints — build, show, import, selfsign — since each calls
  `run_script`, which performs the same existence + executability check
  (`utils.php:97-99`) before any playbook runs.

**POST /api/show** (`show.php:33-68`)
- Required: `common_name` only (:34).
- Success 200: **certificate, decrypted private key, and passphrase.** PHP
  looks up the record (`:41`), passes `ssl_certificate` + `ssl_privkey` to
  the wrapper (:55-61); wrapper decrypts with `ansible-vault` and prints
  JSON `{action:"show", common_name, certificate, privkey, passphrase}`
  (`show_ssl_cert.sh:39-51`) or a plain-text banner (:52-73).
- **Vault id mismatch trap:** the show wrapper hardcodes
  `--vault-id netops` (`show_ssl_cert.sh:25,32`); writes take `SSL_VAULT_ID`
  from the environment (`utils.php:113`, default `netops`). A record written
  with a non-`netops` vault id is not a separate success path — it is the
  decrypt-failure path: 200 with `ERROR: Failed to decrypt private key` /
  `... passphrase` in the body.
- No NetBox writes. Errors (quoted): 405 `{"error":"Method not allowed"}`
  (show.php:30); 400 `{"error":"common_name is required"}` (:37);
  404 `{"error":"No DNS record found for: <cn>"}` (:48) or the lookup
  error string from the zone/record fetch (`:44`, e.g. `"No matching zone
  found for: <cn>"` / `"Failed to fetch DNS record"`); 401; 500
  `{"error":"Script not found or not executable: <path>"}` — show calls
  `run_script` (`show.php:61`, `utils.php:90-99`).
- Lock: none. **Note:** the PHP `$is_json` test lacks the `*/*` case
  (`show.php:64`) — `Accept: */*` yields text/plain here but JSON on the
  other three endpoints.

**POST /api/import** (`import.php:36-69`)
- Required: `common_name` (:37); `certificate` (PEM, :38).
- Success: **always HTTP 200** regardless of exit code. JSON Accept →
  compact summary `{action:"import", common_name, exit_code, success}`
  (:58-64). The playbook validates CN + public key against the stored key
  (`import.yml:94-110`) and PATCHes `ssl_certificate`, `ssl_expiry`,
  `ssl_sans`, `ssl_issuer` (`import.yml:120-137`). The CN assert is at
  `import.yml:94-98` (name :94, `that:` :96, fail_msg :97); the
  public-key assert follows at `:106-110`.
- **Key mismatch / validation failure path:** the playbook aborts at the
  CN and public-key asserts (`import.yml:94-98,106-110`) *before* any
  PATCH, so
  the stored certificate is unchanged; the caller still gets HTTP 200 with
  `exit_code != 0` and `success:false` (`import.php:58-64`), and the page
  badge still shows Success (HTTP 200 alone).
- **text/plain success body** (`import.php:67-68`): raw wrapper output —
  the endpoint echoes `implode("\n", $result['output'])` verbatim, no
  JSON summary. The wrapper in text/plain mode prints an ASCII banner
  (`import_ssl_cert.sh:44-49`) followed by the unfiltered ansible-playbook
  stdout (`import_ssl_cert.sh:51-60`, lines whitespace-stripped via
  `sed`), i.e. it **is raw script output**; exit code is not surfaced
  inside the body in this mode.
- Lock: none. Errors (quoted): 405 `{"error":"Method not allowed"}`
  (import.php:33); 400 `{"error":"common_name is required"}` (:41);
  400 `{"error":"certificate is required"}` (:45); 401; 500
  `{"error":"Script not found or not executable: <path>"}` — import calls
  `run_script` like the other three endpoints (`utils.php:90-99`).
  Script failure is
  *not* an HTTP error — read `success`/`exit_code` out of the body.

**POST /api/selfsign** (`selfsign.php:36-63`)
- Required: `common_name` (:38); `owner_group` (:39 — used as CSR OU only).
- Optional: `subject_alt_names` (:40).
- Success 200: JSON Accept → wrapper JSON
  `{action:"selfsign", common_name, certificate, success}`
  (`selfsign_ssl_cert.sh:43-52`); text/plain is the banner plus the raw
  playbook output, not that JSON. The console page sends `Accept:
  text/plain` (`frontend.php:522`), so operators see the raw output.
- **subject_alt_names omission:** a caller that omits the field still gets
  it in the payload as `[]` (`selfsign.php:50-54`, default at :40); the
  wrapper passes it through verbatim (`alt_names = .subject_alt_names //
  [] | @json`, `selfsign_ssl_cert.sh:21`) and the playbook emits an empty
  SAN list (`selfsign.yml:99`, `alt_names | default([])`). So an omitted
  SAN list means the field is `[...]`-empty upstream and the issued
  self-signed cert carries **no SANs beyond the subject CN**. No default
  SAN list is invented by any layer. (The build path behaves identically:
  `build_ssl_cert.sh:22`, `build.yml:207`.)
- **Never stored in NetBox** (`selfsign.php:7-9`); copy it from the
  response or lose it.
- Lock: none. Errors (quoted): 405 `{"error":"Method not allowed"}`
  (selfsign.php:33); 400 `{"error":"common_name is required"}` (:43);
  400 `{"error":"owner_group is required"}` (:47); 401; 500
  `{"error":"Script not found or not executable: <path>"}` — selfsign
  calls `run_script` (`selfsign.php:56`, `utils.php:90-99`).

**Auth failure bodies** (`src/auth.php:27-39`): missing/malformed header →
401 `{"error": "Missing or invalid Authorization header"}`; valid-shaped
header but NetBox rejects → 401 `{"error": "Invalid or expired NetBox token"}`.

### 7.2 Page jobs (unauthenticated console, `frontend.php`)

Jobs: Build a CSR (→ CA → Import), Show stored material, Import signed PEM,
Self-Sign a test cert. UI always sends `Accept: text/plain`
(`frontend.php:522`), so the console shows raw playbook output, never a JSON
summary; the badge shows `Success` on HTTP **200 alone**
(`frontend.php:535-538`) — failing builds/selfsigns/import-success cannot be
distinguished by badge.

### 7.3 Traps (worst first)

1. Re-running Build after issuance silently re-issues a CSR, not the stored
   cert.
2. Token is silently persisted in `localStorage['wanportal-nb-token']`
   (`frontend.php:419-431`); a stale/revoked token stays armed invisibly.
3. Import accepts any non-empty text; only the playbook's key match guards
   a wrong paste — including pasting a self-signed cert.
4. Self-Sign output is ephemeral; switching tab clears the console
   (`frontend.php:450`).
5. Build on an unseen FQDN silently creates a DNS A record, possibly with a
   loopback IP (README:53-55, `build.yml:123-130`; the PHP
   `resolve_hostname` helper at `utils.php:57-66` is never called on this
   path).
6. The 5-minute client timeout flips the badge but does **not** abort the
   fetch and does not kill the playbook; the NetBox write may still land
   after "Timeout" is shown (`frontend.php:511-515`; no
   `SCRIPT_TIMEOUT` kill server-side).

## 8. What is stored on the DNS record

Written by the playbooks to netbox-dns record `custom_fields` (field names
confirmed from playbook code):

| Field | Written by | Contents |
|---|---|---|
| `ssl_certificate` | import (`import.yml:131`) | PEM text of the certificate |
| `ssl_privkey` | build (`build.yml:165-167,185-187`) | JSON object `{privkey, passphrase}`, each a separate `$ANSIBLE_VAULT;netops` block (vault id from `SSL_VAULT_ID`) |
| `ssl_expiry` | import (`import.yml:132`) | cert not-after date, `YYYY-MM-DD` |
| `ssl_sans` | import (`import.yml:133`) | SAN list, comma-joined |
| `ssl_issuer` | import (`import.yml:134`) | issuer common name or empty string |

Build additionally creates the record itself (A record, `status: active`)
when absent. **Not stored:** `owner_group` (CSR OU only,
`build.yml:206`; `ssl_owner` write commented out at `build.yml:164,184`),
`reference_number`, subject-alt-names of the CSR request, anything from
selfsign (`selfsign.php:7-9`).

## 9. Failure modes

1. **200 with `success:false` is the normal failure shape.** No endpoint
   maps a non-zero playbook exit to an HTTP error; build/show/selfsign echo
   the raw output with 200 and `success` lives only in the wrapper JSON
   (`build.php:69-80`, `show.php:61-68`, `selfsign.php:56-63` — no
   `http_response_code` on script failure). Import returns 200 with
   `{..., exit_code, success}` (`import.php:58-64`). The page
   badge reads only the HTTP code, so failures present as success
   (`frontend.php:535-538`).
2. **Decrypt-error string on show.** Failed vault decryption is replaced
   with `ERROR: Failed to decrypt private key` (or `... passphrase`) and the
   script still exits 0 → HTTP 200 (`show_ssl_cert.sh:26-35,75`). A caller
   can read a "successful" 200 whose body is error text.
3. **Lock 409 on build only.** `flock` on
   `sys_get_temp_dir()/certmgr_<md5(common_name)>.lock`; concurrent build →
   409 `{"error": "A build is already in progress for: <cn>"}` (`build.php:52-59`).
   `common_name` is lowercased before hashing (:39), so case variants
   contend. The lockfile itself is never unlinked — the advisory lock is
   released at `build.php:72-73`. show/import/selfsign have no lock;
   import-vs-build races on the same record are last-write-wins.
4. **Zone mismatch between PHP helper and build playbook (confirmed).**
   The build playbook places the record with its own algorithm —
   `selectattr('name', 'in', common_name)` (substring containment over zone
   names) sorted by zone `name`, last wins (`build.yml:144-146`). The PHP
   helper `netbox_match_zone` uses longest zone-name suffix
   (`helpers.php:56-69`); record lookup filters by record name + zone_id
   and takes `results[0]` (`helpers.php:90-99`). The helper exists and is
   real, but build does not call it: `api/build.php` loads only
   config/auth/utils, never `helpers.php`. The helper is on the show and
   import paths (`show.php:25`, `import.php:26`), which use it for record
   lookup. With overlapping zone names a record written by build can land
   in a zone the show/import lookup will not find.
5. **CSR extraction is by grep**, not by playbook result
   (`build_ssl_cert.sh:45`); playbook stdout noise can corrupt the CSR while
   `exit_code` stays 0.
6. **No timeout anywhere.** `SCRIPT_TIMEOUT` is defined and unused
   (`config.php.example:50`; `utils.php:119-141` popen to completion).
7. **Token is a valid-token-only check.** Any NetBox token — even read-only
   — passes `authenticate()` for all four endpoints; mutating endpoints do
   not pre-check write permission; failure surfaces late, from the playbook.
8. **`owner_group`/`reference_number` reach ansible extra-vars as raw
   `k=v` text** (`build_ssl_cert.sh:25-26`) with no FQDN-style assert
   (unlike `common_name`, which is asserted `community.general.fqdn_valid`
   at `build.yml:55-58`) — a verified injection surface, treated as a
   hardening gap here, not fixed in this SPEC.

## 10. Disagreements with app/README.md

1. **api/build.php:16 and api/selfsign.php:17 docstrings** say owner_group
  is "stored with the cert metadata in NetBox" — false. `ssl_owner` write
  is commented out (`build.yml:164,184`); it only sets the CSR OU
  (`build.yml:206`). (README:16-17 does not make this claim — that passage
  describes Show.)
2. **README:46-49** lists only `ssl_certificate`/`ssl_privkey` as cert
   custom fields — incomplete: import also writes `ssl_expiry`, `ssl_sans`,
   `ssl_issuer` (`import.yml:131-134`).
3. **README:53** "most specific matching zone" (longest suffix) matches the
   PHP helper used by show/import (`helpers.php:56-69`) but not the build
   playbook's own zone match (`build.yml:146`) — and build is the path that
   places the record, so the README wording does not describe the write
   path at all.
4. **README:177-178** implies build failures are error responses; in code a
   failing build is HTTP 200 with `success:false` in the body (and the
   409/400/404 claims do hold for their specific cases).
5. **README:180-183** says JSON is "the default" via Accept negotiation; not
   stated is that `Accept: */*` is JSON on build/import/selfsign but
   **text/plain on show** (`show.php:64`).
6. **README:180-183** omits that import's JSON is a compact summary, not
   raw output (`import.php:58-64`).
7. **README** never mentions: disabled TLS verification
   (`client.php:44-45`; `build.yml:70,141`), the unused
   `SCRIPT_TIMEOUT`, the plaintext key exposure via `Accept: */*` on show,
   or the lack of locks on show/import/selfsign.

## 11. Open items

- NetBox product fact: does netbox-dns support `records/?fqdn=<name>.`?
  (`build.yml:65` relies on it; PHP never uses it.) *Unresolved.*
- Self-sign 365-day lifetime: lives in `selfsign.yml`; not fully read here.
  *Unresolved.*
- `openapi.yaml` vs actual wrapper shapes: response-shape drift is likely
  (contract is the wrapper JSON keys of §7.1). *Unverified.*
- The PHP client `src/netbox/client.php` — TLS verify flags confirmed
  (`client.php:44-45`); full retry/error behavior not reviewed here.
- Import temp-PEM handling is now verified: `mktemp`, chmod 600, and
  unlink on EXIT (`import_ssl_cert.sh:23-26`).
- Critic review of this SPEC.

## 12. Authorization

This file authorizes **no code changes**. It is a contract record of
current behavior, written to inform operators and API consumers only.
