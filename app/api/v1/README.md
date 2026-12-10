# VIP resource API (`/nb/api/v1`)

Resource-oriented read/write over a NetBox VIP for automation
(`ansible.builtin.uri`, `curl`, Terraform `http` data sources).

The key is **`(FHRP group, address, listener port)`** — not the address alone
(object model: `SPEC-vip-model.md` DRAFT v9, D2d/D6). The same address text on
two FHRP groups is two VIPs; no request here touches the other group's rows.

- Front controller: `index.php` (this file's directory); Apache rewrites every
  non-file path under `/nb/api/v1/` to it (`.htaccess`).
- The old `/nb/api/vip.php?action=` handler is unchanged and independent.
- Contract: `openapi.yaml` in this directory.

## Routes

| Method | Path | Does |
|---|---|---|
| GET | `/nb/api/v1/vips?fhrp_group={name}` | Addresses on one FHRP group, with listener ports |
| GET | `/nb/api/v1/vips/{group}/{address}` | One VIP: `address`, `dns_name`, `fhrp_group`, `listeners`, `redirects` |
| PUT | `/nb/api/v1/vips/{group}/{address}` | Replace the listener set of that group **and** address |
| DELETE | `/nb/api/v1/vips/{group}/{address}/listeners/{port}` | Delete one listener |

`{address}` is a **bare IPv4** address. `192.0.2.10/32` in the path is
`400 bad_address` — one spelling of the key only.

`redirects` is a separate list, never merged into `listeners`: the companion
`tcp/80` redirect of a `tcp`/`https` listener on port 443 is server-managed,
never sent by the caller, and never counted as a listener.

## Auth

`Authorization: Bearer <NetBox token>` (scheme match is case-insensitive;
`HTTP_AUTHORIZATION` is also read). The value is relayed to NetBox as
`Authorization: Token <value>`.

- Missing header, `Token` scheme, or a token NetBox rejects → `401 token`.
- No environment fallback: this API does not read `NETBOX_TOKEN`. The container
  keeps that variable for the other endpoints; this file holds no credential.

## Lookup path (v9 D2a-1)

1. `GET /api/ipam/fhrp-groups/?name=<group>` — exactly one exact-name match.
2. `GET /api/ipam/ip-addresses/?address=<bare>&assigned_object_type=ipam.fhrpgroup&assigned_object_id=<gid>` — exactly one.
3. `GET /api/ipam/services/?ip_address_id=<id>` — then the server discards
   every service whose `parent_object_id` is not the group it resolved and
   whose `ipaddresses` does not hold that exact IP object.

The `fhrpgroup_id` service filter is **not trusted**: on this 4.7.5 instance such
a filter can be silently ignored and return the whole table instead of an error,
so a filter's `count` is never treated as proof of group scope. A bare address
is never passed to `ip_address=` (HTTP 400 there) and `ipaddresses` is never
used as a filter.

## Statuses and codes (closed set)

| HTTP | code | When |
|---|---|---|
| 400 | `bad_address` | Path address has a prefix or is not IPv4 |
| 400 | `bad_request` | Body is not a JSON object, `listeners` missing, body `fhrp_group` differs from the path, bad `dns_name`, ambiguous IP rows |
| 400 | `bad_listener` | Field outside its vocabulary; port/node_port outside 1–65535; `server_ssl` on a non-https listener; bad path port |
| 400 | `duplicate_port` | Two body listeners share a port, or a caller listener uses 80 while a 443 companion exists |
| 400 | `persistence_required` | `persistence` omitted (no server default) |
| 400 | `lb_method_required` | `lb_method` omitted (no server default) |
| 400 | `empty_pool` | `members` empty on a caller listener |
| 400 | `member_not_found` | A member address is not exactly one NetBox IP |
| 400 | `fhrp_group_required` | `fhrp_group` query parameter missing on the list route |
| 400 | `fhrp_group_not_found` | Group name resolves to zero or many groups |
| 400 | `dns_record_not_found` | An https listener's FQDN has no netbox-dns record |
| 401 | `token` | Header missing, not Bearer, or NetBox rejected the token |
| 404 | `address_not_found` | The bare address is not an IP on that group |
| 404 | `not_found` | No route matches the path |
| 405 | `method_not_allowed` | Method other than the ones the route takes |
| 409 | `redirect_protected` | Deleting the `tcp/80` companion while a 443 listener remains (nothing deleted) |
| 500 | `partial_write` | A write failed after an earlier one succeeded; `error.ports` lists the ports already written |
| 502 | `upstream_error` | NetBox unreachable or unreadable before any write |

Body: `{"error":{"code":"...","message":"..."}}`. No token, stack, file path or
NetBox URL is ever put in a message.

## PUT semantics

- Validation is complete before the first write: every listener's vocabulary,
  every member (a member IP that does not resolve is `400 member_not_found`
  with the request otherwise unwritten), and every https certificate.
- Listeners are adopted by `(group, address, port)`: a hit is patched in place,
  a miss is created, and a listener no longer listed is deleted (service rows
  only — no IP, DNS record or FHRP group is ever created or deleted).
- `persistence` and `lb_method` have **no defaults**: omitting either is 400.
- `members` are bare IPv4 addresses (ids are accepted on write and returned as
  addresses). A caller listener always needs a non-empty pool.
- An `https` listener resolves `vip_server_ssl` by FQDN — the supplied
  `server_ssl`, else the VIP `dns_name`. No record → `400 dns_record_not_found`,
  and no service is created.
- A `tcp` or `https` listener on port 443 gets exactly one `tcp/80` companion
  redirect (empty pool, persistence `none`). It is created and deleted by the
  server; the caller never sends it.
- `dns_name` in the body is optional and patched only when it differs, so a
  GET → PUT round trip writes nothing.
- The response is the stored state read back from NetBox (200), not an echo.

## DELETE semantics

- Port 443: deletes that listener **and** its `tcp/80` companion
  (`redirect_deleted: true`).
- Any other port: deletes only that service. The 443 companion is never touched.
- Deleting the `tcp/80` companion while a 443 `tcp`/`https` listener remains is
  `409 redirect_protected` and deletes nothing.
- Port absent: `200` with `deleted: false` (idempotent for Ansible).

## Examples

```sh
T="Authorization: Bearer $NB_TOKEN"
curl -sk -H "$T" 'https://netops.home.crc1.net/nb/api/v1/vips?fhrp_group=vipspec-osprey-tg1'
curl -sk -H "$T" 'https://netops.home.crc1.net/nb/api/v1/vips/ATL0-PRD/192.0.2.10'

curl -sk -X PUT -H "$T" -H 'Content-Type: application/json' \
  --data @vip.json \
  'https://netops.home.crc1.net/nb/api/v1/vips/ATL0-PRD/192.0.2.10'

curl -sk -X DELETE -H "$T" \
  'https://netops.home.crc1.net/nb/api/v1/vips/ATL0-PRD/192.0.2.10/listeners/8443'
```

`vip.json`:

```json
{
  "dns_name": "apps.example.com",
  "listeners": [
    {
      "port": 443,
      "listener_protocol": "https",
      "target_protocol": "http",
      "node_port": 8080,
      "members": ["10.20.0.11", "10.20.0.12"],
      "persistence": "source-ip",
      "lb_method": "round-robin",
      "health": "http",
      "server_ssl": "apps.example.com"
    }
  ]
}
```

## Not in scope

The API never creates or deletes the VIP IP, node IPs, DNS records or FHRP
groups, and it never writes the service name as a key. F5 profile names are
renderer output, not API data.
