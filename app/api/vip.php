<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/utils.php';
require_once __DIR__ . '/../src/netbox/helpers.php';

define('VIP_PARENT_TYPE', 'ipam.fhrpgroup');
define('VIP_PROTOCOLS', ['http', 'https', 'tcp']);
define('VIP_PERSISTENCE', ['cookie', 'source-ip', 'none']);
define('VIP_LB_METHODS', ['round-robin', 'least-connections']);
define('VIP_REDIRECT_PORT', 80);
define('VIP_TLS_PORT', 443);
define('VIP_SERVICE_NAME_MAX', 100);

function vip_normalize_fqdn($raw) {
    return rtrim(strtolower(trim((string)$raw)), '.');
}

function vip_normalize_address($raw) {
    $address = trim((string)$raw);

    return $address === '' ? '' : explode('/', $address)[0];
}

// Only a bare address or the same address with /32 is accepted.
function vip_address_prefix_error($raw) {
    $address = trim((string)$raw);

    if (preg_match('#^[^/]+/(\d{1,3})$#', $address, $m) && $m[1] !== '32') {
        return 'VIP address prefix must be /32 or omitted, got /' . $m[1];
    }

    return null;
}

function vip_role_status($raw) {
    if (!is_array($raw)) {
        return null;
    }

    $value = $raw['value'] ?? null;

    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    $label = $raw['label'] ?? null;

    return [
        'value' => trim($value),
        'label' => (is_string($label) && trim($label) !== '') ? trim($label) : trim($value),
    ];
}

// Custom fields arrive either bare or as {value,label} / nested objects.
function vip_cf_scalar($raw) {
    if (is_array($raw)) {
        $raw = $raw['value'] ?? null;
    }

    if ($raw === null) {
        return null;
    }

    $value = trim((string)$raw);

    return $value === '' ? null : $value;
}

function vip_cf_id($raw) {
    if (is_array($raw)) {
        $raw = $raw['id'] ?? null;
    }

    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return null;
    }

    return (int)$raw;
}

function vip_cf_id_list($raw) {
    if (!is_array($raw)) {
        return [];
    }

    $ids = [];
    foreach ($raw as $item) {
        $id = vip_cf_id($item);
        if ($id !== null) {
            $ids[] = $id;
        }
    }

    return $ids;
}

function vip_get_all($endpoint, $token) {
    $results = [];
    $next = $endpoint;
    $pages = 0;

    while ($next !== null) {
        $response = netbox_request('GET', $next, $token);

        if ($response['http_code'] !== 200) {
            return [
                'state' => 'error',
                'error' => 'NetBox query failed (HTTP ' . $response['http_code'] . '): ' . $next,
                'results' => [],
            ];
        }

        $data = $response['data'];
        $rows = is_array($data) && isset($data['results']) && is_array($data['results'])
            ? $data['results']
            : (is_array($data) ? $data : []);

        foreach ($rows as $row) {
            $results[] = $row;
        }

        $next_url = is_array($data) ? ($data['next'] ?? null) : null;
        $next = null;

        if (is_string($next_url) && $next_url !== '') {
            $path = parse_url($next_url, PHP_URL_PATH);
            $query = parse_url($next_url, PHP_URL_QUERY);
            $next = $path . ($query ? ('?' . $query) : '');
        }

        if (++$pages > 100) {
            return ['state' => 'error', 'error' => 'Pagination did not terminate: ' . $endpoint, 'results' => []];
        }
    }

    return ['state' => 'ok', 'results' => $results, 'error' => null];
}

// netbox-dns indexes fqdn with a trailing root dot; the bare spelling is a
// fallback for plugin versions that do not.
function vip_dns_lookup($fqdn, $token) {
    foreach ([$fqdn . '.', $fqdn] as $candidate) {
        $response = netbox_request(
            'GET',
            '/api/plugins/netbox-dns/records/?fqdn=' . urlencode($candidate) . '&limit=0',
            $token
        );

        if ($response['http_code'] !== 200) {
            return [
                'state'   => 'error',
                'error'   => 'DNS record lookup failed (HTTP ' . $response['http_code'] . ')',
                'records' => [],
                'count'   => 0,
            ];
        }

        $results = $response['data']['results'] ?? [];
        if (!is_array($results)) {
            $results = [];
        }

        if (count($results) > 0) {
            return [
                'state'   => count($results) > 1 ? 'ambiguous' : 'ok',
                'records' => $results,
                'count'   => count($results),
                'error'   => null,
            ];
        }
    }

    return ['state' => 'missing', 'records' => [], 'count' => 0, 'error' => null];
}

// NetBox matches ?address= on the host part, so a bare address hits the
// stored address-with-mask too. A selected load balancer narrows the match to
// the IP object assigned to that group (or, for a not-yet-assigned VIP, a
// single unassigned IP object); another group's IP for the same text is never
// a candidate. With no group the old ambiguity rule still applies.
function vip_ip_lookup($address, $token, $fhrp_id = null) {
    $response = netbox_request(
        'GET',
        '/api/ipam/ip-addresses/?address=' . urlencode($address) . '&limit=0',
        $token
    );

    if ($response['http_code'] !== 200) {
        return [
            'state'   => 'error',
            'error'   => 'IP address lookup failed (HTTP ' . $response['http_code'] . ')',
            'records' => [],
            'count'   => 0,
        ];
    }

    $results = $response['data']['results'] ?? [];
    if (!is_array($results)) {
        $results = [];
    }

    if ($fhrp_id !== null && (int)$fhrp_id > 0) {
        $scoped = [];
        $unassigned = [];

        foreach ($results as $row) {
            $assigned_type = $row['assigned_object_type'] ?? null;
            $assigned_id = isset($row['assigned_object_id']) ? (int)$row['assigned_object_id'] : null;

            if ($assigned_type === VIP_PARENT_TYPE) {
                if ($assigned_id === (int)$fhrp_id) {
                    $scoped[] = $row;
                }
            } elseif ($assigned_type === null || $assigned_type === '') {
                $unassigned[] = $row;
            }
        }

        $results = $scoped !== [] ? $scoped : $unassigned;
    }

    if (count($results) === 0) {
        return ['state' => 'missing', 'records' => [], 'count' => 0, 'error' => null];
    }

    return [
        'state'   => count($results) > 1 ? 'ambiguous' : 'ok',
        'records' => $results,
        'count'   => count($results),
        'error'   => null,
    ];
}

// A VIP address can exist as one IP object per load balancer, all assigned to
// different FHRP groups. That is not an ambiguity the operator should settle
// before seeing the diagram: build one copy per group, scoped to that group's
// IP object and to the services whose parent is that same group and whose
// ipaddresses contain the IP id. Returns null when the matches are not one
// assigned load-balancer IP per group.
function vip_ip_copies($records, $address, $services, $token) {
    $copies = [];
    $seen = [];

    foreach ($records as $ip) {
        $type = $ip['assigned_object_type'] ?? null;
        $group_id = isset($ip['assigned_object_id']) ? (int)$ip['assigned_object_id'] : 0;

        // A non-FHRP object for the same address (unassigned, interface or
        // device) is not a VIP candidate: skip it instead of failing.
        if ($type !== VIP_PARENT_TYPE || $group_id <= 0) {
            continue;
        }

        // Two IP objects on the same FHRP group is a real ambiguity.
        if (isset($seen[$group_id])) {
            return null;
        }

        $ip_id = (int)($ip['id'] ?? 0);
        $group = vip_group_get($group_id, $token);
        $group_name = $group['state'] === 'ok' ? (string)($group['group']['name'] ?? '') : '';

        if ($group_name === '') {
            $assigned = $ip['assigned_object'] ?? null;

            if (is_array($assigned)) {
                $group_name = (string)($assigned['name'] ?? $assigned['display'] ?? '');
            }
        }

        $listeners = [];
        $redirects = [];

        foreach ($services as $service) {
            $parent_type = $service['parent_object_type'] ?? null;
            $parent_id = isset($service['parent_object_id']) ? (int)$service['parent_object_id'] : 0;

            if ($parent_type !== VIP_PARENT_TYPE || $parent_id !== $group_id) {
                continue;
            }

            if (!vip_service_binds_ip($service, $ip_id, $address, true)) {
                continue;
            }

            $row = vip_listener_row($service);

            if ($row['redirect']) {
                $redirects[] = $row['service_id'];
                continue;
            }

            $listeners[] = $row;
        }

        usort($listeners, function ($a, $b) { return ($a['port'] ?? 0) <=> ($b['port'] ?? 0); });

        $seen[$group_id] = true;
        $copies[] = [
            'group_id'   => $group_id,
            'group_name' => $group_name,
            'ip_id'      => $ip_id,
            'dns_name'   => (string)($ip['dns_name'] ?? ''),
            'address'    => (string)($ip['address'] ?? $address),
            'listeners'  => $listeners,
            'redirects'  => $redirects,
        ];
    }

    return count($copies) > 1 ? $copies : null;
}

function vip_lookup_fail($lookup, $label, $value) {
    if ($lookup['state'] === 'error') {
        json_response(['error' => $lookup['error']], 500);
    }

    if ($lookup['state'] === 'missing') {
        json_response(['error' => $label . ' not found: ' . $value], 404);
    }

    json_response(
        ['error' => $label . ' is ambiguous: ' . $value, 'count' => $lookup['count']],
        409
    );
}

function vip_group_row($group) {
    // protocol arrives as {value,label} from NetBox; prefer the label with a
    // value fallback in case an older API returns the bare scalar.
    $protocol = $group['protocol'] ?? '';

    if (is_array($protocol)) {
        $label = $protocol['label'] ?? null;
        $protocol = (is_string($label) && trim($label) !== '')
            ? trim($label)
            : trim((string)($protocol['value'] ?? ''));
    } else {
        $protocol = trim((string)$protocol);
    }

    return [
        'id'       => isset($group['id']) ? (int)$group['id'] : null,
        'name'     => isset($group['name']) ? (string)$group['name'] : '',
        'protocol' => $protocol,
    ];
}

function vip_group_get($id, $token) {
    $response = netbox_request('GET', '/api/ipam/fhrp-groups/' . (int)$id . '/', $token);

    if ($response['http_code'] === 404) {
        return ['state' => 'missing', 'group' => null, 'error' => null];
    }

    if ($response['http_code'] !== 200 || !is_array($response['data'])) {
        return [
            'state' => 'error',
            'group' => null,
            'error' => 'FHRP group lookup failed (HTTP ' . $response['http_code'] . ')',
        ];
    }

    return ['state' => 'ok', 'group' => $response['data'], 'error' => null];
}

// A listener service binds to the IP object itself or to the same address
// text; the service name is never part of the match. With a load balancer
// selected the binding is the IP object id only, so the identical address on
// another group's IP object cannot leak in.
function vip_service_binds_ip($service, $ip_id, $address, $by_id_only = false) {
    foreach (($service['ipaddresses'] ?? []) as $ip) {
        $addr = '';

        if (is_array($ip)) {
            if ((int)($ip['id'] ?? 0) === $ip_id) {
                return true;
            }
            if ($by_id_only) {
                continue;
            }
            $addr = (string)($ip['address'] ?? '');
        } else {
            if ($by_id_only) {
                continue;
            }
            $addr = (string)$ip;
        }

        if ($addr !== '' && vip_normalize_address($addr) === $address) {
            return true;
        }
    }

    return false;
}

function vip_services_for_group($fhrp_id, $token) {
    $lookup = vip_get_all(
        '/api/ipam/services/?parent_object_type=' . VIP_PARENT_TYPE
            . '&parent_object_id=' . (int)$fhrp_id . '&limit=100',
        $token
    );

    if ($lookup['state'] !== 'ok') {
        return ['state' => 'error', 'services' => [], 'error' => $lookup['error']];
    }

    return ['state' => 'ok', 'services' => $lookup['results'], 'error' => null];
}

function vip_service_port($service) {
    $mappings = $service['port_mappings'] ?? [];

    if (is_array($mappings)) {
        foreach ($mappings as $mapping) {
            if (!is_string($mapping)) {
                continue;
            }
            $parts = explode('/', $mapping);
            if (count($parts) === 2 && preg_match('/^\d+$/', $parts[1])) {
                return (int)$parts[1];
            }
        }
    }

    $ports = $service['ports'] ?? [];
    if (is_array($ports) && isset($ports[0]) && is_numeric($ports[0])) {
        return (int)$ports[0];
    }

    return null;
}

// The tcp/80 companion is not a listener the operator edits: it is derived
// from a tcp/443 listener, so it never shows up as an editable row.
function vip_listener_row($service) {
    $fields = is_array($service['custom_fields'] ?? null) ? $service['custom_fields'] : [];
    $port = vip_service_port($service);
    $listener_protocol = vip_cf_scalar($fields['vip_listener_protocol'] ?? null);
    $node_port = $fields['vip_node_port'] ?? null;
    $node_port = ($node_port === null || $node_port === '') ? null : (int)$node_port;

    $members = [];
    $member_addresses = [];
    $raw_members = $fields['vip_pool_members'] ?? [];

    if (is_array($raw_members)) {
        foreach ($raw_members as $raw) {
            $id = vip_cf_id($raw);
            if ($id === null) {
                continue;
            }
            $address = is_array($raw) ? (string)($raw['address'] ?? '') : '';
            $address = vip_normalize_address($address);
            $members[] = ['id' => $id, 'address' => $address];
            if ($address !== '') {
                $member_addresses[] = $address;
            }
        }
    }

    $ssl = null;
    $ssl_id = vip_cf_id($fields['vip_server_ssl'] ?? null);
    if ($ssl_id !== null) {
        $raw = $fields['vip_server_ssl'];
        $ssl = [
            'id'   => $ssl_id,
            'fqdn' => is_array($raw) ? (string)($raw['fqdn'] ?? '') : '',
        ];
    }

    $addresses = [];
    foreach (($service['ipaddresses'] ?? []) as $ip) {
        if (is_array($ip) && isset($ip['address'])) {
            $addresses[] = (string)$ip['address'];
        }
    }

    return [
        'service_id'        => isset($service['id']) ? (int)$service['id'] : null,
        'name'              => isset($service['name']) ? (string)$service['name'] : '',
        'port'              => $port,
        'port_mappings'     => is_array($service['port_mappings'] ?? null) ? $service['port_mappings'] : [],
        'listener_protocol' => $listener_protocol,
        'target_protocol'   => vip_cf_scalar($fields['vip_target_protocol'] ?? null),
        'node_port'         => $node_port,
        'health'            => vip_cf_scalar($fields['vip_health'] ?? null),
        'persistence'       => vip_cf_scalar($fields['vip_persistence'] ?? null),
        'lb_method'         => vip_cf_scalar($fields['vip_lb_method'] ?? null),
        'server_ssl'        => $ssl,
        'members'           => $members,
        'member_addresses'  => $member_addresses,
        'addresses'         => $addresses,
        'redirect'          => ($port === VIP_REDIRECT_PORT && $listener_protocol === 'http' && count($members) === 0),
    ];
}

function vip_request_body() {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw, true);

    if (!is_array($decoded) || $decoded === []) {
        json_response(['error' => 'Request body must be a JSON object'], 400);
    }

    if (isset($decoded['vip']) && is_array($decoded['vip'])) {
        return $decoded['vip'];
    }

    return $decoded;
}

function vip_push_error(&$errs, $message, $status = 400) {
    $errs[] = ['error' => $message, 'status' => (int)$status];
}

function vip_member_resolve($member, $token) {
    $id = null;
    $address = null;

    if (is_array($member)) {
        $id = vip_cf_id($member['id'] ?? null);
        $address = isset($member['address']) ? trim((string)$member['address']) : null;
    } elseif (is_int($member) || (is_string($member) && preg_match('/^\d+$/', $member))) {
        $id = (int)$member;
    } elseif (is_string($member)) {
        $address = trim($member);
    }

    if ($id !== null) {
        $response = netbox_request('GET', '/api/ipam/ip-addresses/' . $id . '/', $token);
        if ($response['http_code'] !== 200 || !is_array($response['data'])) {
            return ['id' => null, 'address' => null, 'error' => 'pool member ' . $id . ' is not an IP address in NetBox'];
        }

        return [
            'id' => (int)$response['data']['id'],
            'address' => vip_normalize_address((string)($response['data']['address'] ?? '')),
            'error' => null,
        ];
    }

    if ($address === null || $address === '') {
        return ['id' => null, 'address' => null, 'error' => 'pool member needs an address'];
    }

    if (filter_var(vip_normalize_address($address), FILTER_VALIDATE_IP) === false) {
        return ['id' => null, 'address' => null, 'error' => 'pool member ' . $address . ' is not an IP address'];
    }

    $lookup = vip_ip_lookup(vip_normalize_address($address), $token);

    if ($lookup['state'] !== 'ok') {
        return [
            'id' => null,
            'address' => null,
            'error' => $lookup['state'] === 'missing'
                ? 'pool member ' . $address . ' is not an IP address in NetBox'
                : 'pool member lookup failed for ' . $address,
        ];
    }

    $ip = $lookup['records'][0];

    return [
        'id' => (int)$ip['id'],
        'address' => vip_normalize_address((string)($ip['address'] ?? '')),
        'error' => null,
    ];
}

// Validation and the write plan are one pass: validate must not write, and
// save must not re-derive anything the operator was not shown.
function vip_plan($body, $token) {
    $errs = [];

    $fhrp_id = isset($body['fhrp_group']) && is_numeric($body['fhrp_group']) ? (int)$body['fhrp_group'] : 0;

    if ($fhrp_id <= 0) {
        vip_push_error($errs, 'load balancer (FHRP group) is required');
        return ['errs' => $errs, 'plan' => null];
    }

    $group = vip_group_get($fhrp_id, $token);

    if ($group['state'] === 'error') {
        vip_push_error($errs, $group['error'], 500);
        return ['errs' => $errs, 'plan' => null];
    }

    if ($group['state'] === 'missing') {
        vip_push_error($errs, 'load balancer (FHRP group) not found: ' . $fhrp_id, 404);
        return ['errs' => $errs, 'plan' => null];
    }

    $dns_name = vip_normalize_fqdn($body['dns_name'] ?? '');

    if ($dns_name !== '' && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $dns_name)) {
        vip_push_error($errs, 'VIP DNS name is not a valid hostname: ' . $dns_name);
    }

    $dns_record_id = null;
    $dns_address = null;

    if ($dns_name !== '') {
        $dns = vip_dns_lookup($dns_name, $token);

        if ($dns['state'] === 'error') {
            vip_push_error($errs, $dns['error'], 500);
        } elseif ($dns['state'] === 'ambiguous') {
            vip_push_error($errs, 'VIP DNS name is ambiguous: ' . $dns_name, 409);
        } elseif ($dns['state'] === 'ok') {
            $record = $dns['records'][0];
            $dns_record_id = (int)($record['id'] ?? 0) ?: null;
            $dns_address = isset($record['value']) ? vip_normalize_address($record['value']) : null;
        }
    }

    $address_in = trim((string)($body['address'] ?? ''));
    $prefix_err = vip_address_prefix_error($address_in);
    $address_bare = vip_normalize_address($address_in);

    if ($prefix_err !== null) {
        vip_push_error($errs, $prefix_err);
    } elseif ($address_bare === '') {
        vip_push_error($errs, 'VIP address is required');
    } elseif (filter_var($address_bare, FILTER_VALIDATE_IP) === false) {
        vip_push_error($errs, 'VIP address must be an IP address');
    }

    $address = null;

    if ($address_bare !== '' && filter_var($address_bare, FILTER_VALIDATE_IP) !== false) {
        $ip = vip_ip_lookup($address_bare, $token, $fhrp_id);

        if ($ip['state'] === 'error') {
            vip_push_error($errs, $ip['error'], 500);
        } elseif ($ip['state'] === 'missing') {
            vip_push_error($errs, 'VIP address not found: ' . $address_bare, 404);
        } elseif ($ip['state'] === 'ambiguous') {
            vip_push_error($errs, 'VIP address is ambiguous: ' . $address_bare, 409);
        } else {
            $ip_row = $ip['records'][0];
            $role = vip_role_status($ip_row['role'] ?? null);
            $assigned_type = $ip_row['assigned_object_type'] ?? null;
            $assigned_id = isset($ip_row['assigned_object_id']) ? (int)$ip_row['assigned_object_id'] : null;

            if ($role !== null && strtolower($role['value']) !== 'vip') {
                vip_push_error(
                    $errs,
                    'VIP address ' . $address_bare . ' has role ' . $role['label'] . ', expected VIP'
                );
            }

            if ($assigned_type !== null && $assigned_type !== ''
                && !($assigned_type === VIP_PARENT_TYPE && $assigned_id === $fhrp_id)) {
                vip_push_error(
                    $errs,
                    'VIP address ' . $address_bare . ' is assigned to ' . $assigned_type . ' '
                        . ($assigned_id === null ? '?' : $assigned_id) . ', not to this load balancer'
                );
            }

            $address = [
                'id'               => (int)$ip_row['id'],
                'address'          => (string)($ip_row['address'] ?? $address_bare),
                'role_needs_set'   => ($role === null),
                'assign_needed'    => ($assigned_type === null || $assigned_type === ''),
            ];
        }
    }

    if ($fhrp_id > 0) {
        $services = vip_services_for_group($fhrp_id, $token);

        if ($services['state'] !== 'ok') {
            vip_push_error($errs, $services['error'], 500);
            return ['errs' => $errs, 'plan' => null];
        }
    } else {
        $services = ['state' => 'ok', 'services' => [], 'error' => null];
    }

    $existing = [];
    foreach ($services['services'] as $service) {
        $existing[(string)($service['name'] ?? '')] = $service;
    }

    $listeners_in = $body['listeners'] ?? null;

    if (!is_array($listeners_in) || $listeners_in === []) {
        vip_push_error($errs, 'at least one listener is required');
        return ['errs' => $errs, 'plan' => null];
    }

    $base = $dns_name !== '' ? $dns_name : $address_bare;

    if ($base === '') {
        return ['errs' => $errs, 'plan' => null];
    }

    $listeners = [];
    $seen_ports = [];
    $seen_names = [];

    foreach (array_values($listeners_in) as $index => $raw_listener) {
        $n = $index + 1;

        if (!is_array($raw_listener)) {
            vip_push_error($errs, 'listener ' . $n . ': not an object');
            continue;
        }

        $service_id = isset($raw_listener['service_id']) && is_numeric($raw_listener['service_id'])
            ? (int)$raw_listener['service_id']
            : null;

        $port = isset($raw_listener['port']) && is_numeric($raw_listener['port'])
            ? (int)$raw_listener['port']
            : 0;

        if ($port < 1 || $port > 65535) {
            vip_push_error($errs, 'listener ' . $n . ': port must be an integer 1-65535');
        } elseif (isset($seen_ports[$port])) {
            vip_push_error($errs, 'listener ' . $n . ': port ' . $port . ' is used twice');
        } else {
            $seen_ports[$port] = true;
        }

        $listener_protocol = vip_cf_scalar($raw_listener['listener_protocol'] ?? null);
        $target_protocol = vip_cf_scalar($raw_listener['target_protocol'] ?? null);

        if ($listener_protocol === null || !in_array($listener_protocol, VIP_PROTOCOLS, true)) {
            vip_push_error($errs, 'listener ' . $n . ': listener protocol must be http, https or tcp');
        }

        if ($target_protocol === null || !in_array($target_protocol, VIP_PROTOCOLS, true)) {
            vip_push_error($errs, 'listener ' . $n . ': target protocol must be http, https or tcp');
        }

        $node_port = null;
        if (isset($raw_listener['node_port']) && $raw_listener['node_port'] !== null && $raw_listener['node_port'] !== '') {
            if (!is_numeric($raw_listener['node_port'])) {
                vip_push_error($errs, 'listener ' . $n . ': node port must be an integer 1-65535');
            } else {
                $node_port = (int)$raw_listener['node_port'];
                if ($node_port < 1 || $node_port > 65535) {
                    vip_push_error($errs, 'listener ' . $n . ': node port must be an integer 1-65535');
                }
            }
        }

        $persistence = vip_cf_scalar($raw_listener['persistence'] ?? null);
        if ($persistence === null) {
            $persistence = 'source-ip';
        }
        if (!in_array($persistence, VIP_PERSISTENCE, true)) {
            vip_push_error($errs, 'listener ' . $n . ': persistence must be cookie, source-ip or none');
        }

        $lb_method = vip_cf_scalar($raw_listener['lb_method'] ?? null);
        if ($lb_method === null) {
            $lb_method = 'round-robin';
        }
        if (!in_array($lb_method, VIP_LB_METHODS, true)) {
            vip_push_error($errs, 'listener ' . $n . ': load-balancing method must be round-robin or least-connections');
        }

        $member_ids = [];
        $member_addresses = [];
        $members_in = $raw_listener['members'] ?? [];

        if (!is_array($members_in)) {
            vip_push_error($errs, 'listener ' . $n . ': members must be a list');
            $members_in = [];
        }

        foreach ($members_in as $member) {
            $resolved = vip_member_resolve($member, $token);

            if ($resolved['error'] !== null) {
                vip_push_error($errs, 'listener ' . $n . ': ' . $resolved['error']);
                continue;
            }

            $member_ids[] = $resolved['id'];
            $member_addresses[] = $resolved['address'];
        }

        if ($node_port === null && count($member_ids) > 0) {
            vip_push_error($errs, 'listener ' . $n . ': node port is required when the listener has pool members');
        }

        // vip_server_ssl is the listener certificate (client SSL), so it is
        // the VIP DNS record; the target side never carries a certificate.
        $server_ssl = null;

        if ($listener_protocol === 'https') {
            $posted = vip_cf_id($raw_listener['server_ssl'] ?? null);

            if ($posted !== null) {
                $record = netbox_request('GET', '/api/plugins/netbox-dns/records/' . $posted . '/', $token);
                if ($record['http_code'] !== 200) {
                    vip_push_error($errs, 'listener ' . $n . ': certificate record ' . $posted . ' is not a netbox-dns record');
                } else {
                    $server_ssl = $posted;
                }
            } elseif ($dns_record_id !== null) {
                $server_ssl = $dns_record_id;
            } else {
                vip_push_error(
                    $errs,
                    'listener ' . $n . ': listener certificate needs a netbox-dns record'
                        . ($dns_name === '' ? ' - set the VIP DNS name' : ' for ' . $dns_name)
                );
            }
        }

        $name = $base . '_' . $port . '_vs';

        if (strlen($name) > VIP_SERVICE_NAME_MAX) {
            vip_push_error($errs, 'listener ' . $n . ': service name is longer than ' . VIP_SERVICE_NAME_MAX . ' characters');
        }

        if (isset($seen_names[$name])) {
            vip_push_error($errs, 'listener ' . $n . ': service name ' . $name . ' is used twice', 409);
        }
        $seen_names[$name] = true;

        $exists = null;

        if ($service_id !== null) {
            foreach ($existing as $row) {
                if ((int)($row['id'] ?? 0) === $service_id) {
                    $exists = $row;
                    break;
                }
            }

            if ($exists === null) {
                vip_push_error($errs, 'listener ' . $n . ': service ' . $service_id . ' is not a listener on this load balancer');
            }
        } elseif (isset($existing[$name])) {
            vip_push_error(
                $errs,
                'listener ' . $n . ': service name ' . $name . ' already exists on this load balancer (service id '
                    . (int)($existing[$name]['id'] ?? 0) . ')',
                409
            );
        }

        $health = $target_protocol === 'https' ? 'https' : ($target_protocol === 'http' ? 'http' : 'tcp');

        $listeners[] = [
            'service_id'        => $service_id,
            'name'              => $name,
            'port'              => $port,
            'listener_protocol' => $listener_protocol,
            'target_protocol'   => $target_protocol,
            'node_port'         => $node_port,
            'health'            => $health,
            'persistence'       => $persistence,
            'lb_method'         => $lb_method,
            'server_ssl'        => $server_ssl,
            'member_ids'        => $member_ids,
            'member_addresses'  => $member_addresses,
        ];
    }

    // One redirect per VIP address: a tcp/80 listener that already exists on
    // the address is reused rather than duplicated.
    $redirect = null;

    foreach ($listeners as $listener) {
        if ($listener['port'] !== VIP_TLS_PORT) {
            continue;
        }

        $redirect_name = $base . '_' . VIP_REDIRECT_PORT . '_httpsRedirect_vs';
        $redirect_id = null;

        if (isset($existing[$redirect_name])) {
            $redirect_id = (int)($existing[$redirect_name]['id'] ?? 0) ?: null;
        } elseif ($address !== null) {
            foreach ($existing as $candidate) {
                if (vip_service_port($candidate) !== VIP_REDIRECT_PORT) {
                    continue;
                }

                $candidate_row = vip_listener_row($candidate);

                if (!$candidate_row['redirect']) {
                    continue;
                }

                $candidate_addresses = array_map('vip_normalize_address', $candidate_row['addresses']);

                if (in_array(vip_normalize_address($address['address']), $candidate_addresses, true)) {
                    $redirect_id = $candidate_row['service_id'];
                    break;
                }
            }
        }

        $redirect = [
            'name'       => $redirect_name,
            'service_id' => $redirect_id,
            'port'       => VIP_REDIRECT_PORT,
            'needed'     => true,
        ];
        break;
    }

    return [
        'errs' => $errs,
        'plan' => [
            'group'       => vip_group_row($group['group']),
            'base'        => $base,
            'dns_name'    => $dns_name,
            'dns_record'  => $dns_record_id,
            'dns_address' => $dns_address,
            'address'     => $address,
            'listeners'   => $listeners,
            'redirect'    => $redirect,
        ],
    ];
}

function vip_service_payload($plan, $listener) {
    return [
        'name'               => $listener['name'],
        'parent_object_type' => VIP_PARENT_TYPE,
        'parent_object_id'   => (int)$plan['group']['id'],
        'port_mappings'      => ['tcp/' . (int)$listener['port']],
        'ipaddresses'        => [(int)$plan['address']['id']],
        'custom_fields'      => [
            'vip_pool_members'      => array_values($listener['member_ids']),
            'vip_listener_protocol' => $listener['listener_protocol'],
            'vip_target_protocol'   => $listener['target_protocol'],
            'vip_node_port'         => $listener['node_port'],
            'vip_health'            => $listener['health'],
            'vip_persistence'       => $listener['persistence'],
            'vip_lb_method'         => $listener['lb_method'],
            'vip_server_ssl'        => $listener['server_ssl'],
        ],
    ];
}

function vip_redirect_payload($plan) {
    return [
        'name'               => $plan['redirect']['name'],
        'parent_object_type' => VIP_PARENT_TYPE,
        'parent_object_id'   => (int)$plan['group']['id'],
        'port_mappings'      => ['tcp/' . VIP_REDIRECT_PORT],
        'ipaddresses'        => [(int)$plan['address']['id']],
        'custom_fields'      => [
            'vip_pool_members'      => [],
            'vip_listener_protocol' => 'http',
            'vip_target_protocol'   => null,
            'vip_node_port'         => null,
            'vip_health'            => null,
            'vip_persistence'       => 'none',
            'vip_server_ssl'        => null,
        ],
    ];
}

function vip_fail($errs) {
    $first = $errs[0];
    $payload = ['error' => $first['error']];

    if (count($errs) > 1) {
        $payload['errors'] = array_map(function ($e) { return $e['error']; }, $errs);
    }

    json_response($payload, (int)$first['status']);
}

function vip_action() {
    return isset($_GET['action']) ? trim((string)$_GET['action']) : '';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'GET' && $method !== 'POST') {
    json_response(['error' => 'Method not allowed: ' . $method], 405);
}

if (!defined('NETBOX_TOKEN')) {
    define('NETBOX_TOKEN', getenv('NETBOX_TOKEN') ?: '');
}

require_once __DIR__ . '/../src/auth.php';

$headers = getallheaders();
$auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';

if (preg_match('/^Bearer\s+(.+)$/i', $auth, $bearer_match)) {
    $token = trim($bearer_match[1]);

    if (!netbox_validate_token($token)) {
        json_response(['error' => 'Invalid or expired NetBox token'], 401);
    }
} else {
    $token = trim((string)NETBOX_TOKEN);

    if ($token === '') {
        json_response(['error' => 'Missing or invalid Authorization header'], 401);
    }
}

$action = vip_action();

if ($method === 'GET') {
    switch ($action) {
        case 'fhrp-groups':
            $lookup = vip_get_all('/api/ipam/fhrp-groups/?limit=100', $token);

            if ($lookup['state'] !== 'ok') {
                json_response(['error' => $lookup['error']], 500);
            }

            $groups = [];
            foreach ($lookup['results'] as $group) {
                $groups[] = vip_group_row($group);
            }

            usort($groups, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });

            json_response(['groups' => $groups]);
            break;

        case 'dns':
            $fqdn = vip_normalize_fqdn($_GET['fqdn'] ?? ($_GET['name'] ?? ''));

            if ($fqdn === '') {
                json_response(['error' => 'fqdn is required'], 400);
            }

            $lookup = vip_dns_lookup($fqdn, $token);

            if ($lookup['state'] !== 'ok') {
                vip_lookup_fail($lookup, 'DNS record', $fqdn);
            }

            $record = $lookup['records'][0];

            json_response([
                'fqdn'    => $fqdn,
                'dns_id'  => (int)($record['id'] ?? 0) ?: null,
                'name'    => (string)($record['name'] ?? ''),
                'type'    => is_array($record['type'] ?? null) ? (string)($record['type']['value'] ?? '') : (string)($record['type'] ?? ''),
                'value'   => (string)($record['value'] ?? ''),
                'address' => vip_normalize_address($record['value'] ?? ''),
            ]);
            break;

        case 'address':
            $address = vip_normalize_address($_GET['address'] ?? '');
            $prefix_err = vip_address_prefix_error($_GET['address'] ?? '');
            $fhrp_id = isset($_GET['fhrp_group']) && is_numeric($_GET['fhrp_group'])
                ? (int)$_GET['fhrp_group']
                : 0;

            if ($prefix_err !== null) {
                json_response(['error' => $prefix_err], 400);
            }

            if ($address === '') {
                json_response(['error' => 'address is required'], 400);
            }

            $lookup = vip_ip_lookup($address, $token, $fhrp_id > 0 ? $fhrp_id : null);

            if ($lookup['state'] === 'error' || $lookup['state'] === 'missing') {
                vip_lookup_fail($lookup, 'IP address', $address);
            }

            $services = vip_get_all('/api/ipam/services/?limit=0', $token);

            // The same address on several load balancers is drawn, not
            // rejected: one copy per FHRP group. A second, non-FHRP object
            // (unassigned, interface or device) for the address is ignored
            // whenever an FHRP assignment exists; only several FHRP-IP
            // matches on the same group remain a 409 ambiguity.
            if ($lookup['state'] === 'ambiguous' && $fhrp_id <= 0) {
                $fhrp_rows = [];

                foreach ($lookup['records'] as $row) {
                    $row_type = $row['assigned_object_type'] ?? null;
                    $row_id = isset($row['assigned_object_id']) ? (int)$row['assigned_object_id'] : 0;

                    if ($row_type === VIP_PARENT_TYPE && $row_id > 0) {
                        $fhrp_rows[] = $row;
                    }
                }

                if (count($fhrp_rows) === 1) {
                    $lookup = [
                        'state'   => 'ok',
                        'records' => $fhrp_rows,
                        'count'   => 1,
                        'error'   => null,
                    ];
                } elseif (count($fhrp_rows) > 1) {
                    if ($services['state'] !== 'ok') {
                        json_response(['error' => $services['error']], 500);
                    }

                    $copies = vip_ip_copies($fhrp_rows, $address, $services['results'], $token);

                    if ($copies !== null) {
                        json_response([
                            'address' => $address,
                            'copies'  => $copies,
                        ]);
                    }
                }
            }

            if ($lookup['state'] !== 'ok') {
                vip_lookup_fail($lookup, 'IP address', $address);
            }

            $ip = $lookup['records'][0];
            $group_row = null;

            if (($ip['assigned_object_type'] ?? null) === VIP_PARENT_TYPE && isset($ip['assigned_object_id'])) {
                $assigned = $ip['assigned_object'] ?? null;
                $group_row = is_array($assigned)
                    ? vip_group_row($assigned)
                    : ['id' => (int)$ip['assigned_object_id'], 'name' => '', 'protocol' => ''];
            }

            // The listeners live on this IP, whatever its service names say:
            // the DNS name prefix is a load-time convention, not the binding.
            $listeners = [];
            $redirects = [];
            $listeners_error = null;

            if ($services['state'] === 'ok') {
                $ip_id = (int)$ip['id'];
                $scope_group = $fhrp_id > 0 ? $fhrp_id : null;

                foreach ($services['results'] as $service) {
                    // The service-side fhrpgroup_id filter is ignored on this
                    // NetBox, so scope by the service parent here.
                    if ($scope_group !== null) {
                        $parent_type = $service['parent_object_type'] ?? null;
                        $parent_id = isset($service['parent_object_id']) ? (int)$service['parent_object_id'] : null;

                        if ($parent_type !== VIP_PARENT_TYPE || $parent_id !== $scope_group) {
                            continue;
                        }
                    }

                    if (!vip_service_binds_ip($service, $ip_id, $address, $scope_group !== null)) {
                        continue;
                    }

                    $row = vip_listener_row($service);

                    if ($row['redirect']) {
                        $redirects[] = $row['service_id'];
                        continue;
                    }

                    $listeners[] = $row;
                }

                usort($listeners, function ($a, $b) { return ($a['port'] ?? 0) <=> ($b['port'] ?? 0); });
            } else {
                $listeners_error = $services['error'];
            }

            json_response([
                'address'              => (string)($ip['address'] ?? $address),
                'id'                   => (int)$ip['id'],
                'dns_name'             => (string)($ip['dns_name'] ?? ''),
                'role'                 => vip_role_status($ip['role'] ?? null),
                'status'               => vip_role_status($ip['status'] ?? null),
                'assigned_object_type' => $ip['assigned_object_type'] ?? null,
                'assigned_object_id'   => isset($ip['assigned_object_id']) ? (int)$ip['assigned_object_id'] : null,
                'group'                => $group_row,
                'listeners'            => $listeners,
                'redirects'            => $redirects,
                'listeners_error'      => $listeners_error,
            ]);
            break;

        case 'list':
            $fhrp_id = isset($_GET['fhrp_group']) && is_numeric($_GET['fhrp_group']) ? (int)$_GET['fhrp_group'] : 0;

            if ($fhrp_id > 0) {
                $services = vip_services_for_group($fhrp_id, $token);
            } else {
                $all = vip_get_all(
                    '/api/ipam/services/?parent_object_type=' . VIP_PARENT_TYPE . '&limit=100',
                    $token
                );
                $services = $all['state'] === 'ok'
                    ? ['state' => 'ok', 'services' => $all['results'], 'error' => null]
                    : ['state' => 'error', 'services' => [], 'error' => $all['error']];
            }

            if ($services['state'] !== 'ok') {
                json_response(['error' => $services['error']], 500);
            }

            $rows = [];
            foreach ($services['services'] as $service) {
                $row = vip_listener_row($service);
                $rows[] = [
                    'id'                => $row['service_id'],
                    'name'              => $row['name'],
                    'port'              => $row['port'],
                    'port_mappings'     => $row['port_mappings'],
                    'listener_protocol' => $row['listener_protocol'],
                    'target_protocol'   => $row['target_protocol'],
                    'node_port'         => $row['node_port'],
                    'health'            => $row['health'],
                    'persistence'       => $row['persistence'],
                    'lb_method'         => $row['lb_method'],
                    'server_ssl'        => $row['server_ssl'],
                    'members'           => $row['members'],
                    'addresses'         => $row['addresses'],
                    'redirect'          => $row['redirect'],
                ];
            }

            usort($rows, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });

            json_response(['services' => $rows]);
            break;

        case 'load':
            $fhrp_id = isset($_GET['fhrp_group']) && is_numeric($_GET['fhrp_group']) ? (int)$_GET['fhrp_group'] : 0;
            $name = vip_normalize_fqdn($_GET['name'] ?? ($_GET['fqdn'] ?? ''));

            if ($fhrp_id <= 0) {
                json_response(['error' => 'fhrp_group is required'], 400);
            }

            if ($name === '') {
                json_response(['error' => 'name is required'], 400);
            }

            $group = vip_group_get($fhrp_id, $token);

            if ($group['state'] !== 'ok') {
                vip_lookup_fail(
                    [
                        'state' => $group['state'] === 'missing' ? 'missing' : 'error',
                        'error' => $group['error'],
                        'count' => 0,
                    ],
                    'load balancer (FHRP group)',
                    (string)$fhrp_id
                );
            }

            $services = vip_services_for_group($fhrp_id, $token);

            if ($services['state'] !== 'ok') {
                json_response(['error' => $services['error']], 500);
            }

            $listeners = [];
            $redirects = [];
            $prefix = $name . '_';

            foreach ($services['services'] as $service) {
                $service_name = (string)($service['name'] ?? '');

                if (strpos($service_name, $prefix) !== 0) {
                    continue;
                }

                $row = vip_listener_row($service);

                if ($row['redirect']) {
                    $redirects[] = $row['service_id'];
                    continue;
                }

                $listeners[] = $row;
            }

            usort($listeners, function ($a, $b) { return ($a['port'] ?? 0) <=> ($b['port'] ?? 0); });

            json_response([
                'fhrp_group' => vip_group_row($group['group']),
                'name'       => $name,
                'listeners'  => $listeners,
                'redirects'  => $redirects,
            ]);
            break;

        default:
            json_response(['error' => $action === '' ? 'Missing action' : 'Unknown action: ' . $action], 400);
    }

    exit;
}

switch ($action) {
    case 'validate':
        $checked = vip_plan(vip_request_body(), $token);

        if (count($checked['errs']) > 0) {
            vip_fail($checked['errs']);
        }

        $preview = [];
        foreach ($checked['plan']['listeners'] as $listener) {
            $preview[] = vip_service_payload($checked['plan'], $listener);
        }

        if ($checked['plan']['redirect'] !== null) {
            $preview[] = vip_redirect_payload($checked['plan']);
        }

        json_response([
            'ok'         => true,
            'fhrp_group' => $checked['plan']['group'],
            'address'    => $checked['plan']['address'],
            'listeners'  => $checked['plan']['listeners'],
            'redirect'   => $checked['plan']['redirect'],
            'payload'    => $preview,
        ]);
        break;

    case 'save':
        $checked = vip_plan(vip_request_body(), $token);

        if (count($checked['errs']) > 0) {
            vip_fail($checked['errs']);
        }

        $plan = $checked['plan'];

        // The address must be role vip on this group; the IP itself is never
        // created or deleted here.
        $address_fix = ($plan['address']['role_needs_set'] ? ['role' => 'vip'] : [])
            + ($plan['address']['assign_needed']
                ? ['assigned_object_type' => VIP_PARENT_TYPE, 'assigned_object_id' => (int)$plan['group']['id']]
                : []);

        if ($address_fix !== []) {
            $response = netbox_request(
                'PATCH',
                '/api/ipam/ip-addresses/' . (int)$plan['address']['id'] . '/',
                $token,
                $address_fix
            );

            if ($response['http_code'] !== 200) {
                json_response([
                    'error'  => 'Failed to set role/assignment on VIP address ' . $plan['address']['id']
                        . ' (HTTP ' . $response['http_code'] . ')',
                    'failed' => 'ip_address',
                ], 500);
            }
        }

        $created = [];
        $updated = [];
        $listener_rows = [];

        foreach ($plan['listeners'] as $listener) {
            $payload = vip_service_payload($plan, $listener);

            if ($listener['service_id'] !== null) {
                unset($payload['parent_object_type'], $payload['parent_object_id']);
                $response = netbox_request(
                    'PATCH',
                    '/api/ipam/services/' . (int)$listener['service_id'] . '/',
                    $token,
                    $payload
                );

                if ($response['http_code'] !== 200) {
                    json_response([
                        'error'  => 'Failed to update listener service ' . $listener['service_id']
                            . ' (HTTP ' . $response['http_code'] . '): '
                            . substr((string)json_encode($response['data']), 0, 400),
                        'failed' => 'listener',
                    ], 500);
                }

                $updated[] = (int)$listener['service_id'];
                $listener_rows[] = vip_listener_row($response['data']);
                continue;
            }

            $response = netbox_request('POST', '/api/ipam/services/', $token, $payload);

            if ($response['http_code'] !== 201) {
                json_response([
                    'error'  => 'Failed to create listener service ' . $listener['name']
                        . ' (HTTP ' . $response['http_code'] . '): '
                        . substr((string)json_encode($response['data']), 0, 400),
                    'failed' => 'listener',
                ], 500);
            }

            $created[] = (int)$response['data']['id'];
            $listener_rows[] = vip_listener_row($response['data']);
        }

        $redirect_ids = [];

        if ($plan['redirect'] !== null && $plan['address'] !== null) {
            if ($plan['redirect']['service_id'] !== null) {
                $redirect_ids[] = (int)$plan['redirect']['service_id'];
            } else {
                $response = netbox_request('POST', '/api/ipam/services/', $token, vip_redirect_payload($plan));

                if ($response['http_code'] !== 201) {
                    json_response([
                        'error'   => 'Listener services written, but the tcp/80 redirect failed (HTTP '
                            . $response['http_code'] . '): '
                            . substr((string)json_encode($response['data']), 0, 400),
                        'failed'  => 'redirect',
                        'created' => $created,
                    ], 500);
                }

                $redirect_ids[] = (int)$response['data']['id'];
            }
        }

        json_response([
            'ok'         => true,
            'fhrp_group' => $plan['group'],
            'address'    => $plan['address'],
            'created'    => $created,
            'updated'    => $updated,
            'redirect'   => $redirect_ids,
            'listeners'  => $listener_rows,
        ]);
        break;

    case 'delete':
        $body = vip_request_body();

        $service_id = isset($body['service_id']) && is_numeric($body['service_id']) ? (int)$body['service_id'] : 0;
        $fhrp_id = isset($body['fhrp_group']) && is_numeric($body['fhrp_group']) ? (int)$body['fhrp_group'] : 0;
        $name = vip_normalize_fqdn($body['dns_name'] ?? ($body['name'] ?? ''));

        $targets = [];

        if ($service_id > 0) {
            $response = netbox_request('GET', '/api/ipam/services/' . $service_id . '/', $token);

            if ($response['http_code'] !== 200 || !is_array($response['data'])) {
                json_response(['error' => 'service not found: ' . $service_id], 404);
            }

            $service = $response['data'];
            $fhrp_id = (int)($service['parent_object_id'] ?? 0);
            $targets[] = $service_id;

            // One listener's delete takes its own companion redirect, not
            // every other port on the VIP.
            if ((vip_service_port($service) ?? 0) !== VIP_REDIRECT_PORT) {
                $base = preg_replace('/_' . VIP_REDIRECT_PORT . '(_httpsRedirect)?_vs$/', '', (string)($service['name'] ?? ''));
                $base = preg_replace('/_[0-9]+_vs$/', '', $base);
                $services = vip_services_for_group($fhrp_id, $token);

                if ($services['state'] === 'ok' && $base !== '') {
                    foreach ($services['services'] as $row) {
                        $candidate = vip_listener_row($row);
                        if ($candidate['redirect'] && strpos((string)$candidate['name'], $base . '_') === 0) {
                            $targets[] = (int)$row['id'];
                        }
                    }
                }
            }
        } elseif ($fhrp_id > 0 && $name !== '') {
            $services = vip_services_for_group($fhrp_id, $token);

            if ($services['state'] !== 'ok') {
                json_response(['error' => $services['error']], 500);
            }

            foreach ($services['services'] as $row) {
                if (strpos((string)($row['name'] ?? ''), $name . '_') === 0) {
                    $targets[] = (int)$row['id'];
                }
            }

            if ($targets === []) {
                json_response(['error' => 'no listener services for ' . $name . ' on this load balancer'], 404);
            }
        } else {
            json_response(['error' => 'service_id or (fhrp_group and dns_name) is required'], 400);
        }

        $targets = array_values(array_unique($targets));
        $deleted = [];

        foreach ($targets as $id) {
            $response = netbox_request('DELETE', '/api/ipam/services/' . $id . '/', $token);

            if ($response['http_code'] !== 204) {
                json_response([
                    'error'   => 'Failed to delete service ' . $id . ' (HTTP ' . $response['http_code'] . ')',
                    'failed'  => 'service',
                    'deleted' => $deleted,
                ], 500);
            }

            $deleted[] = $id;
        }

        json_response(['ok' => true, 'deleted' => $deleted]);
        break;

    default:
        json_response(['error' => $action === '' ? 'Missing action' : 'Unknown action: ' . $action], 400);
}
?>
