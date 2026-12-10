# SPEC — VIP Builder (NetBox ipam.Service listener model)

Live path: `app/vip.php` (page), `app/api/vip.php` (API), `app/vip-openapi.yaml`.
The retired limit/F5-profile backend is in `docs/archive/vip-builder-limit/`
and is not loaded by anything.

## 1. Model

One **`ipam.Service` per listener**.

| service field | value |
|---|---|
| `parent_object_type` | `ipam.fhrpgroup` |
| `parent_object_id` | the FHRP group id chosen in the Load balancer control |
| `port_mappings` | the **listener** only, e.g. `["tcp/443"]` |
| `ipaddresses` | the VIP IP address (one) |
| `name` | `<vip dns name or address>_<listener port>_vs` |

Custom fields on `ipam.service` (exact names; no others are written):

| custom field | type | values |
|---|---|---|
| `vip_pool_members` | multiobject `ipam.ipaddress` | pool member ids |
| `vip_listener_protocol` | select | `http` \| `https` \| `tcp` |
| `vip_target_protocol` | select | `http` \| `https` \| `tcp` |
| `vip_node_port` | integer | may differ from the listener port |
| `vip_health` | select | `tcp` \| `http` \| `https` |
| `vip_persistence` | select | `cookie` \| `source-ip` \| `none` |
| `vip_lb_method` | select | `round-robin` \| `least-connections` |
| `vip_server_ssl` | object `netbox_dns.record` | **listener** certificate CN |

Rules:

- `vip_health` is derived, never asked: target `https` → `https`, `http` →
  `http`, `tcp` → `tcp`.
- `vip_server_ssl` is the listener's certificate record (client SSL). It is
  required when the listener protocol is `https` and defaults to the
  netbox-dns record of the VIP DNS name. There is no backend certificate and
  no client-ssl boolean.
- Target `https` means the nodes speak TLS (F5 server SSL); listener `https`
  means client SSL.
- Persistence shows the three choices, default `source-ip`; LB method defaults
  `round-robin`.

## 2. Companion tcp/80 redirect

A `tcp/443` listener also owns one companion redirect service on the same VIP
address:

- name `<base>_80_httpsRedirect_vs`
- `port_mappings: ["tcp/80"]`
- empty `vip_pool_members`, `vip_persistence: none`, no node port, no health,
  no certificate, `vip_listener_protocol: http`

Exactly one per VIP address: if a tcp/80 redirect already exists on that
address it is reused, never duplicated. The page does not show the redirect
as an editable listener.

## 3. IP address

The VIP address must already exist. It is used as the service's `ipaddresses`
entry, and the writer makes it match the model:

- role `vip` (set when unset; a different role is rejected);
- `assigned_object_type: ipam.fhrpgroup`, `assigned_object_id` = the group
  (set when unassigned; assigned to another object is rejected).

Nothing creates or deletes IP addresses. Delete removes services only; node
and VIP IP addresses stay.

## 4. API

`app/api/vip.php`, dispatched on method + `?action=`. Auth is the caller's
NetBox token as Bearer; every NetBox call reuses it.

GET:

| action | params | 200 body |
|---|---|---|
| `fhrp-groups` | — | `{"groups":[{id,name,protocol}]}` (NetBox `GET /api/ipam/fhrp-groups/`) |
| `dns` | `fqdn` | `{fqdn,dns_id,name,type,value,address}` |
| `address` | `address` | `{address,id,role,status,assigned_object_type,assigned_object_id,group}`; when the address is one IP per FHRP group: `{address,copies:[{group_id,group_name,ip_id,dns_name,address,listeners,redirects}]}` (HTTP 200) |
| `list` | optional `fhrp_group` | `{services:[{id,name,port,port_mappings,listener_protocol,target_protocol,node_port,health,persistence,lb_method,server_ssl,members,addresses,redirect}]}` |
| `load` | `fhrp_group`,`name` | `{fhrp_group,name,listeners:[...],redirects:[ids]}` |

POST (body `{"vip":{...}}`; a bare object is tolerated):

```json
{"vip":{
  "fhrp_group": 1,
  "dns_name": "app.example.com",
  "address": "192.0.2.10",
  "listeners": [{
    "service_id": 164,
    "port": 443,
    "listener_protocol": "https",
    "target_protocol": "http",
    "node_port": 8080,
    "persistence": "source-ip",
    "lb_method": "round-robin",
    "server_ssl": 214,
    "members": [{"address": "192.0.2.20"}]
  }]
}}
```

- `validate` writes nothing and returns the payload it would POST.
- `save` creates (POST) or updates (PATCH, when `service_id` is present) the
  listener services and ensures the tcp/80 companion.
- `delete` takes `{"service_id":n}` (that listener plus its companion
  redirect) or `{"fhrp_group":n,"dns_name":"..."}` (every listener for that
  name plus redirects).

Status codes: 400 validation/missing parameter, 401 token, 404 not found,
405 wrong method, 409 ambiguous lookup **or duplicate listener name**, 500
NetBox transport/write failure.

### One address on several load balancers

`action=address&address=<ip>` with no `fhrp_group` returns 409 only when the
matches are not one assigned load-balancer IP per group (for example one
assigned and one unassigned). When every match is an IP assigned to a distinct
FHRP group, it returns 200 with `copies`, one entry per group, each scoped to
that group's IP object and to services whose parent is that group and whose
`ipaddresses` contain that IP id. The page draws one head line per copy from
the first copy's listener tree; a later copy with different listener or node
ports adds `listeners differ`. Selecting a load balancer still scopes the
lookup to that group and returns the single-address body.

### Duplicate names

NetBox does **not** enforce a unique `(parent, name)`; a duplicate POST answers
201. The writer therefore looks up the group's services first and refuses a
new listener whose name already exists (409) before any POST. A listener the
operator loaded carries `service_id` and is PATCHed instead.

## 5. Page bindings

Layout is unchanged. Field changes only where the contract changed:

| control | id | submits |
|---|---|---|
| NetBox API token | `netbox-token` | Bearer only, client-side localStorage |
| VIP DNS name (was "SSL Common Name") | `fqdn` | `dns_name`; supplies `server_ssl` |
| VIP address | `vip-address` | `address` |
| Load balancer (was "Limit") | `fhrp-group` | `fhrp_group` (id); options from `action=fhrp-groups` |
| listener port | `.l-port` | `port` |
| listener / target | `.l-lproto` / `.l-tproto` | `listener_protocol` / `target_protocol` |
| node port | `.l-node` | `node_port` |
| persistence | `.l-pers` | `persistence` |
| load balancing | `.l-lb` | `lb_method` |
| pool members | `.m-addr` | `members[].address` (no per-member port) |
| create payload | `stored-line` | the JSON preview / paste-in import |

`Load existing` needs the load balancer plus VIP DNS name; `Delete VIP` deletes
by name on the selected group; removing a loaded listener row asks and deletes
that service by id.

## 6. Out of scope

No hostname/limit list, no F5 profiles/monitors/irules, no `vip_build`, no
token storage server-side.
