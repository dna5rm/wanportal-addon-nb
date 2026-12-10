<?php
/**
 * api/v1/index.php - VIP resource API for the wanportal NetBox addon.
 *
 * Routes, all under /nb/api/v1:
 *   GET    /vips?fhrp_group={name}                    addresses on one group
 *   GET    /vips/{group}/{address}                    one VIP and its listeners
 *   PUT    /vips/{group}/{address}                    replace that listener set
 *   DELETE /vips/{group}/{address}/listeners/{port}   delete one listener
 *
 * The key is (FHRP group, address, listener port), not the address alone:
 * per the object model (SPEC-vip-model.md DRAFT v9, D2d/D6) the same address
 * text on two FHRP groups is two VIPs, and no request here may touch the
 * other one. The lookup is the three-step path of D2a-1: group by exact name,
 * IP by bare address scoped to that group's id, then services by
 * ip_address_id - with the service's parent id and address binding re-checked
 * server-side, because the fhrpgroup_id filter is not dependable on this
 * instance (an ignored filter would return the table, not an error). A bare
 * address is never passed to the `ip_address` filter (HTTP 400 there) and
 * `ipaddresses` is never used as a filter.
 *
 * Authentication: Authorization Bearer is the caller NetBox token. The scheme match is
 * case-insensitive and HTTP_AUTHORIZATION is also read. The value is relayed
 * Relayed to NetBox as Authorization Token. A missing header or a
 * non-Bearer scheme is 401 before any NetBox lookup. This file holds no
 * credential, never reads the container's environment token, and never echoes
 * the header.
 *
 * Error envelope: {"error":{"code":"...","message":"..."}} from the closed
 * set in vipapi_error(). Messages carry addresses, ports and group names
 * only - never a token, a stack, a file path or a NetBox URL.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/utils.php';
require_once __DIR__ . '/../../src/netbox/client.php';

define('VIPAPI_PARENT_TYPE', 'ipam.fhrpgroup');
define('VIPAPI_PROTOCOLS', ['http', 'https', 'tcp']);
define('VIPAPI_PERSISTENCE', ['cookie', 'source-ip', 'none']);
define('VIPAPI_LB_METHODS', ['round-robin', 'least-connections']);
define('VIPAPI_HEALTH', ['tcp', 'http', 'https']);
define('VIPAPI_REDIRECT_PORT', 80);
define('VIPAPI_TLS_PORT', 443);
define('VIPAPI_NAME_MAX', 100);

// ---------------------------------------------------------------------------
// Error envelope. `code` is closed: nothing outside this map is ever emitted.
// ---------------------------------------------------------------------------
function vipapi_error($code, $message, array $extra = []) {
    static $status = [
        'bad_address'          => 400,
        'bad_request'          => 400,
        'bad_listener'         => 400,
        'duplicate_port'       => 400,
        'persistence_required' => 400,
        'lb_method_required'   => 400,
        'empty_pool'           => 400,
        'member_not_found'     => 400,
        'fhrp_group_required'  => 400,
        'fhrp_group_not_found' => 400,
        'dns_record_not_found' => 400,
        'token'                => 401,
        'address_not_found'    => 404,
        'not_found'            => 404,
        'method_not_allowed'   => 405,
        'redirect_protected'   => 409,
        'partial_write'        => 500,
        'upstream_error'       => 502,
    ];

    if (!isset($status[$code])) {
        $code = 'bad_request';
    }

    $error = ['code' => $code, 'message' => (string)$message];

    foreach ($extra as $key => $value) {
        $error[$key] = $value;
    }

    json_response(['error' => $error], $status[$code]);
}

// ---------------------------------------------------------------------------
// NetBox plumbing: one wrapper that classifies transport/auth/upstream so a
// route never has to read an HTTP code from the raw client.
// ---------------------------------------------------------------------------
function vipapi_nb($method, $endpoint, $token, $data = null) {
    $response = netbox_request($method, $endpoint, $token, $data);
    $http = (int)($response['http_code'] ?? 0);

    if ($http === 0) {
        return ['state' => 'upstream', 'http' => 0, 'data' => null];
    }

    if ($http === 401 || $http === 403) {
        return ['state' => 'unauthorized', 'http' => $http, 'data' => null];
    }

    if ($http >= 500) {
        return ['state' => 'upstream', 'http' => $http, 'data' => null];
    }

    return ['state' => 'ok', 'http' => $http, 'data' => $response['data']];
}

// Follow NetBox `next` links so a group or address is never a partial page.
function vipapi_nb_all($endpoint, $token) {
    $rows = [];
    $next = $endpoint;
    $pages = 0;

    while ($next !== null) {
        $response = vipapi_nb('GET', $next, $token);

        if ($response['state'] !== 'ok' || $response['http'] !== 200) {
            return [
                'state'   => $response['state'] === 'ok' ? 'upstream' : $response['state'],
                'results' => [],
            ];
        }

        $data = is_array($response['data']) ? $response['data'] : [];
        $page = isset($data['results']) && is_array($data['results']) ? $data['results'] : [];

        foreach ($page as $row) {
            $rows[] = $row;
        }

        $link = isset($data['next']) && is_string($data['next']) ? $data['next'] : '';
        $next = null;

        if ($link !== '') {
            $path = parse_url($link, PHP_URL_PATH);
            $query = parse_url($link, PHP_URL_QUERY);
            $next = $path . ($query ? '?' . $query : '');
        }

        if (++$pages > 200) {
            return ['state' => 'upstream', 'results' => []];
        }
    }

    return ['state' => 'ok', 'results' => $rows];
}

// ---------------------------------------------------------------------------
// Value normalisation
// ---------------------------------------------------------------------------
function vipapi_scalar($raw) {
    if (is_array($raw)) {
        $raw = $raw['value'] ?? null;
    }

    if ($raw === null) {
        return null;
    }

    $value = trim((string)$raw);

    return $value === '' ? null : $value;
}

function vipapi_int($raw) {
    if (is_array($raw)) {
        $raw = $raw['id'] ?? $raw['value'] ?? null;
    }

    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return null;
    }

    return (int)$raw;
}

function vipapi_bare_address($raw) {
    $value = trim((string)$raw);

    return $value === '' ? '' : explode('/', $value)[0];
}

function vipapi_fqdn($raw) {
    return rtrim(strtolower(trim((string)$raw)), '.');
}

// Path address: bare IPv4 only. A prefix in the path is a distinct spelling
// of the same key, so it is refused instead of silently stripped.
function vipapi_path_address($raw) {
    $value = trim((string)$raw);

    if ($value === '' || strpos($value, '/') !== false) {
        return null;
    }

    if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return null;
    }

    return $value;
}

// Path port: integer 1-65535.
function vipapi_path_port($raw) {
    $value = trim((string)$raw);

    if ($value === '' || !preg_match('/^\d{1,5}$/', $value)) {
        return null;
    }

    $port = (int)$value;

    return ($port >= 1 && $port <= 65535) ? $port : null;
}

function vipapi_port($service) {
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

function vipapi_member_ids($service) {
    $fields = is_array($service['custom_fields'] ?? null) ? $service['custom_fields'] : [];
    $ids = [];

    if (is_array($fields['vip_pool_members'] ?? null)) {
        foreach ($fields['vip_pool_members'] as $member) {
            $id = vipapi_int($member);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
    }

    return $ids;
}

// The companion redirect is identified by shape - port 80, bound to the same
// VIP address, empty pool - never by its name (model invariant 2).
function vipapi_is_redirect($service) {
    return vipapi_port($service) === VIPAPI_REDIRECT_PORT
        && count(vipapi_member_ids($service)) === 0;
}

function vipapi_listener_out($service) {
    $fields = is_array($service['custom_fields'] ?? null) ? $service['custom_fields'] : [];
    $members = [];

    if (is_array($fields['vip_pool_members'] ?? null)) {
        foreach ($fields['vip_pool_members'] as $member) {
            $address = is_array($member) ? (string)($member['address'] ?? '') : (string)$member;
            if ($address !== '') {
                $members[] = vipapi_bare_address($address);
            }
        }
    }

    $ssl = null;
    $raw_ssl = $fields['vip_server_ssl'] ?? null;

    if (is_array($raw_ssl) && !empty($raw_ssl['fqdn'])) {
        $ssl = vipapi_fqdn($raw_ssl['fqdn']);
    } elseif (is_string($raw_ssl) && trim($raw_ssl) !== '') {
        $ssl = vipapi_fqdn($raw_ssl);
    }

    $node_port = vipapi_int($fields['vip_node_port'] ?? null);

    return [
        'service_id'        => isset($service['id']) ? (int)$service['id'] : null,
        'port'              => vipapi_port($service),
        'listener_protocol' => vipapi_scalar($fields['vip_listener_protocol'] ?? null),
        'target_protocol'   => vipapi_scalar($fields['vip_target_protocol'] ?? null),
        'node_port'         => $node_port,
        'members'           => $members,
        'persistence'       => vipapi_scalar($fields['vip_persistence'] ?? null),
        'lb_method'         => vipapi_scalar($fields['vip_lb_method'] ?? null),
        'health'            => vipapi_scalar($fields['vip_health'] ?? null),
        'server_ssl'        => $ssl,
    ];
}

// ---------------------------------------------------------------------------
// Lookups - the three measured steps of D2a-1, in order.
// ---------------------------------------------------------------------------
function vipapi_group($name, $token) {
    $lookup = vipapi_nb_all('/api/ipam/fhrp-groups/?name=' . urlencode($name) . '&limit=0', $token);

    if ($lookup['state'] !== 'ok') {
        return ['state' => $lookup['state'], 'group' => null, 'count' => 0];
    }

    $matches = [];

    foreach ($lookup['results'] as $row) {
        if (is_array($row) && (string)($row['name'] ?? '') === (string)$name) {
            $matches[] = $row;
        }
    }

    if (count($matches) === 0) {
        return ['state' => 'missing', 'group' => null, 'count' => 0];
    }

    if (count($matches) > 1) {
        return ['state' => 'ambiguous', 'group' => null, 'count' => count($matches)];
    }

    $row = $matches[0];

    return [
        'state' => 'ok',
        'count' => 1,
        'group' => [
            'id'       => (int)($row['id'] ?? 0),
            'name'     => (string)($row['name'] ?? ''),
            'protocol' => vipapi_scalar($row['protocol'] ?? null) ?? '',
        ],
    ];
}

function vipapi_ip($group_id, $address, $token) {
    $endpoint = '/api/ipam/ip-addresses/?address=' . urlencode($address)
        . '&assigned_object_type=' . VIPAPI_PARENT_TYPE
        . '&assigned_object_id=' . (int)$group_id
        . '&limit=0';

    $lookup = vipapi_nb_all($endpoint, $token);

    if ($lookup['state'] !== 'ok') {
        return ['state' => $lookup['state'], 'ip' => null];
    }

    $matches = [];

    foreach ($lookup['results'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (vipapi_bare_address($row['address'] ?? '') !== $address) {
            continue;
        }
        if (($row['assigned_object_type'] ?? '') !== VIPAPI_PARENT_TYPE) {
            continue;
        }
        if ((int)($row['assigned_object_id'] ?? 0) !== (int)$group_id) {
            continue;
        }
        $matches[] = $row;
    }

    if (count($matches) === 0) {
        return ['state' => 'missing', 'ip' => null];
    }

    if (count($matches) > 1) {
        return ['state' => 'ambiguous', 'ip' => null];
    }

    return ['state' => 'ok', 'ip' => $matches[0]];
}

// Services bound to the VIP address. The fhrpgroup_id filter cannot be trusted
// on this 4.7.5 instance (a silently ignored filter returns the whole table),
// so the parent type, the parent id and the address binding are re-checked
// here and only a service that passes all three is part of the pair.
function vipapi_pair_services($group_id, $ip_id, $token) {
    $endpoint = '/api/ipam/services/?ip_address_id=' . (int)$ip_id . '&limit=0';

    $lookup = vipapi_nb_all($endpoint, $token);

    if ($lookup['state'] !== 'ok') {
        return ['state' => $lookup['state'], 'services' => []];
    }

    $services = [];

    foreach ($lookup['results'] as $service) {
        if (!is_array($service)) {
            continue;
        }
        if (($service['parent_object_type'] ?? '') !== VIPAPI_PARENT_TYPE) {
            continue;
        }
        if ((int)($service['parent_object_id'] ?? 0) !== (int)$group_id) {
            continue;
        }

        $bound = false;

        foreach (($service['ipaddresses'] ?? []) as $ip) {
            $id = is_array($ip) ? (int)($ip['id'] ?? 0) : (int)$ip;
            if ($id === (int)$ip_id) {
                $bound = true;
                break;
            }
        }

        if (!$bound) {
            continue;
        }

        $services[] = $service;
    }

    return ['state' => 'ok', 'services' => $services];
}

function vipapi_dns_record($fqdn, $token, array &$cache) {
    $fqdn = vipapi_fqdn($fqdn);

    if ($fqdn === '') {
        return ['state' => 'missing', 'record' => null];
    }

    if (array_key_exists($fqdn, $cache)) {
        return $cache[$fqdn];
    }

    $result = ['state' => 'missing', 'record' => null];

    foreach ([$fqdn . '.', $fqdn] as $candidate) {
        $lookup = vipapi_nb_all(
            '/api/plugins/netbox-dns/records/?fqdn=' . urlencode($candidate) . '&limit=0',
            $token
        );

        if ($lookup['state'] !== 'ok') {
            $result = ['state' => $lookup['state'], 'record' => null];
            break;
        }

        $matches = [];

        foreach ($lookup['results'] as $row) {
            if (is_array($row) && vipapi_fqdn($row['fqdn'] ?? '') === $fqdn) {
                $matches[] = $row;
            }
        }

        if (count($matches) > 0) {
            $result = count($matches) > 1
                ? ['state' => 'ambiguous', 'record' => null]
                : ['state' => 'ok', 'record' => $matches[0]];
            break;
        }
    }

    $cache[$fqdn] = $result;

    return $result;
}

function vipapi_member($spec, $token, array &$cache) {
    $id = null;
    $address = null;

    if (is_array($spec)) {
        if (isset($spec['id'])) {
            $id = vipapi_int($spec['id']);
        }
        if (isset($spec['address'])) {
            $address = vipapi_bare_address($spec['address']);
        }
    } elseif (is_int($spec) || (is_string($spec) && preg_match('/^\d+$/', trim($spec)))) {
        $id = (int)trim((string)$spec);
    } elseif (is_string($spec)) {
        $address = vipapi_bare_address($spec);
    }

    if ($id !== null) {
        $key = 'id:' . $id;

        if (!array_key_exists($key, $cache)) {
            $response = vipapi_nb('GET', '/api/ipam/ip-addresses/' . $id . '/', $token);
            $cache[$key] = ($response['state'] === 'ok' && $response['http'] === 200
                && is_array($response['data']))
                ? ['state' => 'ok', 'id' => $id,
                   'address' => vipapi_bare_address($response['data']['address'] ?? '')]
                : ['state' => $response['state'] === 'ok' ? 'missing' : $response['state']];
        }

        return $cache[$key];
    }

    if ($address === null || $address === '') {
        return ['state' => 'missing'];
    }

    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return ['state' => 'missing'];
    }

    $key = 'addr:' . $address;

    if (!array_key_exists($key, $cache)) {
        $lookup = vipapi_nb_all('/api/ipam/ip-addresses/?address=' . urlencode($address) . '&limit=0', $token);

        if ($lookup['state'] !== 'ok') {
            $cache[$key] = ['state' => $lookup['state']];
        } else {
            $matches = [];

            foreach ($lookup['results'] as $row) {
                if (is_array($row) && vipapi_bare_address($row['address'] ?? '') === $address) {
                    $matches[] = $row;
                }
            }

            if (count($matches) === 1) {
                $cache[$key] = [
                    'state'   => 'ok',
                    'id'      => (int)($matches[0]['id'] ?? 0),
                    'address' => $address,
                ];
            } elseif (count($matches) === 0) {
                $cache[$key] = ['state' => 'missing'];
            } else {
                $cache[$key] = ['state' => 'ambiguous'];
            }
        }
    }

    return $cache[$key];
}

// Resolve (group, address) or answer with the closed-set error for it.
function vipapi_resolve($group_name, $address, $token) {
    $group = vipapi_group($group_name, $token);

    if ($group['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($group['state'] === 'upstream') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    if ($group['state'] === 'missing') {
        vipapi_error('fhrp_group_not_found', 'no FHRP group named ' . $group_name);
    }

    if ($group['state'] === 'ambiguous') {
        vipapi_error(
            'fhrp_group_not_found',
            'FHRP group name ' . $group_name . ' matches ' . $group['count'] . ' groups'
        );
    }

    $ip = vipapi_ip((int)$group['group']['id'], $address, $token);

    if ($ip['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($ip['state'] === 'upstream') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    if ($ip['state'] === 'ambiguous') {
        vipapi_error(
            'bad_request',
            'more than one IP address ' . $address . ' is assigned to ' . $group['group']['name']
        );
    }

    if ($ip['state'] === 'missing') {
        vipapi_error(
            'address_not_found',
            'no IP address ' . $address . ' on FHRP group ' . $group['group']['name']
        );
    }

    return ['group' => $group['group'], 'ip' => $ip['ip']];
}

function vipapi_services_or_fail($group_id, $ip_id, $token, $group_name, $address) {
    $lookup = vipapi_pair_services($group_id, $ip_id, $token);

    if ($lookup['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($lookup['state'] !== 'ok') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    return $lookup['services'];
}

// The read shape: listeners and redirects reported separately, never merged.
function vipapi_read($group, $ip, $token) {
    $services = vipapi_services_or_fail(
        (int)$group['id'],
        (int)$ip['id'],
        $token,
        $group['name'],
        vipapi_bare_address($ip['address'] ?? '')
    );

    $listeners = [];
    $redirects = [];

    foreach ($services as $service) {
        $port = vipapi_port($service);

        if ($port === null) {
            continue;
        }

        if (vipapi_is_redirect($service)) {
            $redirects[] = [
                'service_id'        => isset($service['id']) ? (int)$service['id'] : null,
                'port'              => $port,
                'listener_protocol' => 'tcp',
                'members'           => [],
                'persistence'       => 'none',
            ];
            continue;
        }

        $listeners[] = vipapi_listener_out($service);
    }

    usort($listeners, function ($a, $b) { return ($a['port'] ?? 0) <=> ($b['port'] ?? 0); });
    usort($redirects, function ($a, $b) { return ($a['port'] ?? 0) <=> ($b['port'] ?? 0); });

    return [
        'address'    => vipapi_bare_address($ip['address'] ?? ''),
        'dns_name'   => (string)($ip['dns_name'] ?? ''),
        'fhrp_group' => $group,
        'listeners'  => $listeners,
        'redirects'  => $redirects,
    ];
}

// ---------------------------------------------------------------------------
// Listener validation. Everything here runs before the first write.
// ---------------------------------------------------------------------------
function vipapi_listener_validate($raw, $index, $dns_name, $token, array &$member_cache, array &$dns_cache) {
    $n = $index + 1;

    if (!is_array($raw)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': not an object'];
    }

    $port = vipapi_int($raw['port'] ?? null);

    if ($port === null || $port < 1 || $port > 65535) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': port must be an integer 1-65535'];
    }

    $listener_protocol = vipapi_scalar($raw['listener_protocol'] ?? null);

    if ($listener_protocol === null || !in_array($listener_protocol, VIPAPI_PROTOCOLS, true)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': listener_protocol must be http, https or tcp'];
    }

    $target_protocol = vipapi_scalar($raw['target_protocol'] ?? null);

    if ($target_protocol === null || !in_array($target_protocol, VIPAPI_PROTOCOLS, true)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': target_protocol must be http, https or tcp'];
    }

    $node_port = vipapi_int($raw['node_port'] ?? null);

    if ($node_port === null || $node_port < 1 || $node_port > 65535) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': node_port must be an integer 1-65535'];
    }

    $health = vipapi_scalar($raw['health'] ?? null);

    if ($health === null || !in_array($health, VIPAPI_HEALTH, true)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': health must be tcp, http or https'];
    }

    $persistence = vipapi_scalar($raw['persistence'] ?? null);

    if ($persistence === null) {
        return ['ok' => false, 'code' => 'persistence_required', 'message' => 'listener ' . $n . ': persistence is required'];
    }

    if (!in_array($persistence, VIPAPI_PERSISTENCE, true)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': persistence must be cookie, source-ip or none'];
    }

    $lb_method = vipapi_scalar($raw['lb_method'] ?? null);

    if ($lb_method === null) {
        return ['ok' => false, 'code' => 'lb_method_required', 'message' => 'listener ' . $n . ': lb_method is required'];
    }

    if (!in_array($lb_method, VIPAPI_LB_METHODS, true)) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': lb_method must be round-robin or least-connections'];
    }

    $members_in = $raw['members'] ?? null;

    if (!is_array($members_in) || count($members_in) === 0) {
        return ['ok' => false, 'code' => 'empty_pool', 'message' => 'listener ' . $n . ' (port ' . $port . '): members must not be empty'];
    }

    $member_ids = [];
    $member_addresses = [];

    foreach ($members_in as $member) {
        $resolved = vipapi_member($member, $token, $member_cache);

        if ($resolved['state'] === 'unauthorized') {
            return ['ok' => false, 'code' => 'token', 'message' => 'the supplied token was rejected by NetBox'];
        }

        if ($resolved['state'] === 'upstream') {
            return ['ok' => false, 'code' => 'upstream_error', 'message' => 'the NetBox API could not be reached'];
        }

        if ($resolved['state'] !== 'ok') {
            $label = is_array($member) ? (string)($member['address'] ?? $member['id'] ?? '') : (string)$member;
            return [
                'ok'      => false,
                'code'    => 'member_not_found',
                'message' => 'listener ' . $n . ': member address ' . $label
                    . ' is not exactly one NetBox IP address',
            ];
        }

        $member_ids[] = (int)$resolved['id'];
        $member_addresses[] = (string)$resolved['address'];
    }

    $server_ssl = null;
    $ssl_in = $raw['server_ssl'] ?? null;

    if ($listener_protocol === 'https') {
        $wanted = null;

        if (is_array($ssl_in)) {
            $ssl_id = vipapi_int($ssl_in['id'] ?? null);
            $wanted = $ssl_id === null ? vipapi_fqdn($ssl_in['fqdn'] ?? '') : null;

            if ($ssl_id !== null) {
                $response = vipapi_nb('GET', '/api/plugins/netbox-dns/records/' . $ssl_id . '/', $token);

                if ($response['state'] === 'unauthorized') {
                    return ['ok' => false, 'code' => 'token', 'message' => 'the supplied token was rejected by NetBox'];
                }

                if ($response['state'] === 'upstream') {
                    return ['ok' => false, 'code' => 'upstream_error', 'message' => 'the NetBox API could not be reached'];
                }

                if ($response['http'] !== 200 || !is_array($response['data'])) {
                    return ['ok' => false, 'code' => 'dns_record_not_found', 'message' => 'listener ' . $n . ': certificate record ' . $ssl_id . ' does not exist'];
                }

                $server_ssl = $ssl_id;
            }
        } elseif (is_int($ssl_in) || (is_string($ssl_in) && preg_match('/^\d+$/', trim($ssl_in)))) {
            $ssl_id = (int)trim((string)$ssl_in);
            $response = vipapi_nb('GET', '/api/plugins/netbox-dns/records/' . $ssl_id . '/', $token);

            if ($response['state'] === 'unauthorized') {
                return ['ok' => false, 'code' => 'token', 'message' => 'the supplied token was rejected by NetBox'];
            }

            if ($response['state'] === 'upstream') {
                return ['ok' => false, 'code' => 'upstream_error', 'message' => 'the NetBox API could not be reached'];
            }

            if ($response['http'] !== 200 || !is_array($response['data'])) {
                return ['ok' => false, 'code' => 'dns_record_not_found', 'message' => 'listener ' . $n . ': certificate record ' . $ssl_id . ' does not exist'];
            }

            $server_ssl = $ssl_id;
        } elseif (is_string($ssl_in) && trim($ssl_in) !== '') {
            $wanted = vipapi_fqdn($ssl_in);
        }

        if ($server_ssl === null) {
            if ($wanted === null || $wanted === '') {
                $wanted = vipapi_fqdn($dns_name);
            }

            if ($wanted === '') {
                return ['ok' => false, 'code' => 'dns_record_not_found', 'message' => 'listener ' . $n . ': an https listener needs the VIP dns_name to resolve a certificate record'];
            }

            $record = vipapi_dns_record($wanted, $token, $dns_cache);

            if ($record['state'] === 'unauthorized') {
                return ['ok' => false, 'code' => 'token', 'message' => 'the supplied token was rejected by NetBox'];
            }

            if ($record['state'] === 'upstream') {
                return ['ok' => false, 'code' => 'upstream_error', 'message' => 'the NetBox API could not be reached'];
            }

            if ($record['state'] !== 'ok') {
                return ['ok' => false, 'code' => 'dns_record_not_found', 'message' => 'listener ' . $n . ': no DNS record with FQDN ' . $wanted];
            }

            $server_ssl = (int)($record['record']['id'] ?? 0) ?: null;

            if ($server_ssl === null) {
                return ['ok' => false, 'code' => 'dns_record_not_found', 'message' => 'listener ' . $n . ': no DNS record with FQDN ' . $wanted];
            }
        }
    } elseif ($ssl_in !== null && $ssl_in !== '' && $ssl_in !== []) {
        return ['ok' => false, 'code' => 'bad_listener', 'message' => 'listener ' . $n . ': server_ssl is only valid on an https listener'];
    }

    return [
        'ok'       => true,
        'listener' => [
            'port'              => $port,
            'listener_protocol' => $listener_protocol,
            'target_protocol'   => $target_protocol,
            'node_port'         => $node_port,
            'health'            => $health,
            'persistence'       => $persistence,
            'lb_method'         => $lb_method,
            'member_ids'        => $member_ids,
            'member_addresses'  => $member_addresses,
            'server_ssl'        => $server_ssl,
        ],
    ];
}

function vipapi_custom_fields($listener) {
    return [
        'vip_pool_members'      => array_values($listener['member_ids']),
        'vip_listener_protocol' => $listener['listener_protocol'],
        'vip_target_protocol'   => $listener['target_protocol'],
        'vip_node_port'         => (int)$listener['node_port'],
        'vip_health'            => $listener['health'],
        'vip_persistence'       => $listener['persistence'],
        'vip_lb_method'         => $listener['lb_method'],
        'vip_server_ssl'        => $listener['server_ssl'],
    ];
}

function vipapi_service_name($base, $port) {
    $name = $base . '_' . (int)$port . '_vs';

    if (strlen($name) > VIPAPI_NAME_MAX) {
        $name = substr($name, 0, VIPAPI_NAME_MAX);
    }

    return $name;
}

// True when NetBox already stores exactly what the caller asked for, so a
// repeat PUT writes nothing.
function vipapi_listener_matches($service, $listener) {
    $current = vipapi_listener_out($service);
    $current_ids = vipapi_member_ids($service);
    $wanted_ids = array_values($listener['member_ids']);

    sort($current_ids);
    sort($wanted_ids);

    $current_ssl = null;
    $raw_ssl = is_array($service['custom_fields'] ?? null) ? ($service['custom_fields']['vip_server_ssl'] ?? null) : null;

    if (is_array($raw_ssl)) {
        $current_ssl = vipapi_int($raw_ssl['id'] ?? null);
    } elseif ($raw_ssl !== null && $raw_ssl !== '') {
        $current_ssl = vipapi_int($raw_ssl);
    }

    return (string)$current['listener_protocol'] === (string)$listener['listener_protocol']
        && (string)$current['target_protocol'] === (string)$listener['target_protocol']
        && (int)$current['node_port'] === (int)$listener['node_port']
        && (string)$current['health'] === (string)$listener['health']
        && (string)$current['persistence'] === (string)$listener['persistence']
        && (string)$current['lb_method'] === (string)$listener['lb_method']
        && $current_ssl === $listener['server_ssl']
        && $current_ids === $wanted_ids;
}

// ---------------------------------------------------------------------------
// Routes
// ---------------------------------------------------------------------------
function vipapi_route_list($token, $query) {
    $name = trim((string)($query['fhrp_group'] ?? ''));

    if ($name === '') {
        vipapi_error('fhrp_group_required', 'the fhrp_group query parameter is required');
    }

    $group = vipapi_group($name, $token);

    if ($group['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($group['state'] === 'upstream') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    if ($group['state'] === 'missing') {
        vipapi_error('fhrp_group_not_found', 'no FHRP group named ' . $name);
    }

    if ($group['state'] === 'ambiguous') {
        vipapi_error('fhrp_group_not_found', 'FHRP group name ' . $name . ' matches ' . $group['count'] . ' groups');
    }

    $group_id = (int)$group['group']['id'];

    $services = vipapi_nb_all(
        '/api/ipam/services/?parent_object_type=' . VIPAPI_PARENT_TYPE
            . '&parent_object_id=' . $group_id . '&limit=100',
        $token
    );

    if ($services['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($services['state'] !== 'ok') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    $ports_by_ip = [];

    foreach ($services['results'] as $service) {
        if (!is_array($service)) {
            continue;
        }
        // parent_object_id is not a dependable filter either: re-check the
        // parent type and id, and only count ports for addresses that belong
        // to this group's IP rows.
        if (($service['parent_object_type'] ?? '') !== VIPAPI_PARENT_TYPE) {
            continue;
        }
        if ((int)($service['parent_object_id'] ?? 0) !== $group_id) {
            continue;
        }

        $port = vipapi_port($service);

        if ($port === null || vipapi_is_redirect($service)) {
            continue;
        }

        foreach (($service['ipaddresses'] ?? []) as $ip) {
            $ip_id = is_array($ip) ? (int)($ip['id'] ?? 0) : (int)$ip;
            if ($ip_id <= 0) {
                continue;
            }
            $ports_by_ip[$ip_id][] = $port;
        }
    }

    $addresses = vipapi_nb_all(
        '/api/ipam/ip-addresses/?assigned_object_type=' . VIPAPI_PARENT_TYPE
            . '&assigned_object_id=' . $group_id . '&limit=0',
        $token
    );

    if ($addresses['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($addresses['state'] !== 'ok') {
        vipapi_error('upstream_error', 'the NetBox API could not be reached');
    }

    $results = [];

    foreach ($addresses['results'] as $ip) {
        if (!is_array($ip)) {
            continue;
        }
        if (($ip['assigned_object_type'] ?? '') !== VIPAPI_PARENT_TYPE) {
            continue;
        }
        if ((int)($ip['assigned_object_id'] ?? 0) !== $group_id) {
            continue;
        }

        $ip_id = (int)($ip['id'] ?? 0);
        $ports = $ports_by_ip[$ip_id] ?? [];

        if (count($ports) === 0) {
            continue; // role=vip with no listeners is not a VIP object (R46)
        }

        $ports = array_values(array_unique($ports));
        sort($ports);

        $results[] = [
            'address'        => vipapi_bare_address($ip['address'] ?? ''),
            'dns_name'       => (string)($ip['dns_name'] ?? ''),
            'ports'          => $ports,
            'listener_count' => count($ports),
        ];
    }

    usort($results, function ($a, $b) {
        return ip2long($a['address']) <=> ip2long($b['address']);
    });

    json_response([
        'fhrp_group' => $group['group'],
        'count'      => count($results),
        'next'       => null,
        'results'    => $results,
    ]);
}

function vipapi_route_get($token, $group_name, $address) {
    $resolved = vipapi_resolve($group_name, $address, $token);

    json_response(vipapi_read($resolved['group'], $resolved['ip'], $token));
}

function vipapi_route_put($token, $group_name, $address) {
    $raw = file_get_contents('php://input');
    $body = json_decode((string)$raw, true);

    if (!is_array($body)) {
        vipapi_error('bad_request', 'request body must be a JSON object');
    }

    $listen_in = $body['listeners'] ?? null;

    if (!is_array($listen_in)) {
        vipapi_error('bad_request', 'request body must carry a listeners array');
    }

    $dns_in = $body['dns_name'] ?? null;
    $dns_name = null;

    if ($dns_in !== null && $dns_in !== '') {
        $dns_name = vipapi_fqdn($dns_in);

        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $dns_name)) {
            vipapi_error('bad_request', 'dns_name is not a valid hostname: ' . $dns_name);
        }
    }

    $body_group = $body['fhrp_group'] ?? null;

    if ($body_group !== null && trim((string)$body_group) !== '') {
        if (strcasecmp(trim((string)$body_group), $group_name) !== 0) {
            vipapi_error(
                'bad_request',
                'fhrp_group ' . trim((string)$body_group) . ' does not match the path group ' . $group_name
            );
        }
    }

    // Local validation first - no NetBox call, no write.
    $member_cache = [];
    $dns_cache = [];
    $listeners = [];
    $seen_ports = [];

    // The https certificate default uses the body dns_name when given, else
    // the dns_name already stored on the IP.
    $effective_dns = $dns_name;

    $pending = [];
    foreach (array_values($listen_in) as $index => $raw_listener) {
        if (!is_array($raw_listener)) {
            vipapi_error('bad_listener', 'listener ' . ($index + 1) . ': not an object');
        }

        $port = vipapi_int($raw_listener['port'] ?? null);

        if ($port === null || $port < 1 || $port > 65535) {
            vipapi_error('bad_listener', 'listener ' . ($index + 1) . ': port must be an integer 1-65535');
        }

        if (isset($seen_ports[$port])) {
            vipapi_error('duplicate_port', 'port ' . $port . ' is used by more than one listener');
        }

        $seen_ports[$port] = true;
        $pending[$index] = $raw_listener;
    }

    $resolved = vipapi_resolve($group_name, $address, $token);

    if ($dns_name === null) {
        $effective_dns = vipapi_fqdn($resolved['ip']['dns_name'] ?? '');
    }

    // A caller listener never owns port 80 when a companion redirect must
    // exist on the same address in the same group (natural key, one per port).
    $needs_redirect = false;

    foreach ($pending as $raw_listener) {
        if (vipapi_int($raw_listener['port'] ?? null) === VIPAPI_TLS_PORT) {
            $protocol = vipapi_scalar($raw_listener['listener_protocol'] ?? null);
            if ($protocol === 'tcp' || $protocol === 'https') {
                $needs_redirect = true;
            }
        }
    }

    if ($needs_redirect && isset($seen_ports[VIPAPI_REDIRECT_PORT])) {
        vipapi_error('duplicate_port', 'port 80 is reserved by the companion redirect of the 443 listener');
    }

    foreach ($pending as $index => $raw_listener) {
        $checked = vipapi_listener_validate(
            $raw_listener,
            $index,
            $effective_dns,
            $token,
            $member_cache,
            $dns_cache
        );

        if (!$checked['ok']) {
            vipapi_error($checked['code'], $checked['message']);
        }

        $listeners[$checked['listener']['port']] = $checked['listener'];
    }

    ksort($listeners);

    $group = $resolved['group'];
    $ip = $resolved['ip'];
    $group_id = (int)$group['id'];
    $ip_id = (int)$ip['id'];

    $existing = vipapi_services_or_fail($group_id, $ip_id, $token, $group['name'], $address);

    $existing_by_port = [];
    $existing_redirect = null;

    foreach ($existing as $service) {
        $port = vipapi_port($service);

        if ($port === null) {
            continue;
        }

        if (vipapi_is_redirect($service)) {
            if ($existing_redirect === null) {
                $existing_redirect = $service;
            }
            continue;
        }

        if (!isset($existing_by_port[$port])) {
            $existing_by_port[$port] = $service;
        }
    }

    $base = $effective_dns !== '' ? $effective_dns : $address;
    $written = [];

    // 1. dns_name: written first so the https certificate default and the
    //    stored name agree, and only when it actually changes (round-trip
    //    PUT stays a no-op).
    if ($dns_name !== null && $dns_name !== vipapi_fqdn($ip['dns_name'] ?? '')) {
        $response = vipapi_nb('PATCH', '/api/ipam/ip-addresses/' . $ip_id . '/', $token, ['dns_name' => $dns_name]);

        if ($response['state'] === 'unauthorized') {
            vipapi_error('token', 'the supplied token was rejected by NetBox');
        }

        if ($response['state'] !== 'ok' || $response['http'] !== 200) {
            vipapi_error('partial_write', 'the IP address dns_name could not be written', ['ports' => []]);
        }
    }

    // 2. Listeners: patch in place by (group, address, port), create a miss.
    foreach ($listeners as $port => $listener) {
        $payload_fields = vipapi_custom_fields($listener);

        if (isset($existing_by_port[$port])) {
            $service = $existing_by_port[$port];

            if (!vipapi_listener_matches($service, $listener)) {
                $response = vipapi_nb(
                    'PATCH',
                    '/api/ipam/services/' . (int)$service['id'] . '/',
                    $token,
                    ['custom_fields' => $payload_fields]
                );

                if ($response['state'] === 'unauthorized') {
                    vipapi_error('token', 'the supplied token was rejected by NetBox');
                }

                if ($response['state'] !== 'ok' || $response['http'] !== 200) {
                    vipapi_error('partial_write', 'listener ' . $port . ' could not be updated', ['ports' => $written]);
                }
            }

            $written[] = $port;
            continue;
        }

        $payload = [
            'name'               => vipapi_service_name($base, $port),
            'parent_object_type' => VIPAPI_PARENT_TYPE,
            'parent_object_id'   => $group_id,
            'port_mappings'      => ['tcp/' . (int)$port],
            'ipaddresses'        => [$ip_id],
            'custom_fields'      => $payload_fields,
        ];

        $response = vipapi_nb('POST', '/api/ipam/services/', $token, $payload);

        if ($response['state'] === 'unauthorized') {
            vipapi_error('token', 'the supplied token was rejected by NetBox');
        }

        if ($response['state'] !== 'ok' || $response['http'] !== 201) {
            vipapi_error('partial_write', 'listener ' . $port . ' could not be created', ['ports' => $written]);
        }

        $written[] = $port;
    }

    // 3. Listeners the caller no longer lists are deleted - service rows only.
    foreach ($existing_by_port as $port => $service) {
        if (isset($listeners[$port])) {
            continue;
        }

        $response = vipapi_nb('DELETE', '/api/ipam/services/' . (int)$service['id'] . '/', $token);

        if ($response['state'] === 'unauthorized') {
            vipapi_error('token', 'the supplied token was rejected by NetBox');
        }

        if ($response['state'] !== 'ok' || ($response['http'] !== 204 && $response['http'] !== 404)) {
            vipapi_error('partial_write', 'listener ' . $port . ' could not be deleted', ['ports' => $written]);
        }
    }

    // 4. The companion redirect: exactly one while a 443 tcp/https listener
    //    exists, gone when it does not. Never sent by the caller.
    if ($needs_redirect) {
        if ($existing_redirect === null) {
            $response = vipapi_nb('POST', '/api/ipam/services/', $token, [
                'name'               => substr($base . '_80_httpsRedirect_vs', 0, VIPAPI_NAME_MAX),
                'parent_object_type' => VIPAPI_PARENT_TYPE,
                'parent_object_id'   => $group_id,
                'port_mappings'      => ['tcp/' . VIPAPI_REDIRECT_PORT],
                'ipaddresses'        => [$ip_id],
                'custom_fields'      => [
                    'vip_pool_members'      => [],
                    // Legacy shape the GUI reads back as a redirect; the model
                    // only requires the empty pool and persistence none.
                    'vip_listener_protocol' => 'http',
                    'vip_target_protocol'   => null,
                    'vip_node_port'         => null,
                    'vip_health'            => null,
                    'vip_persistence'       => 'none',
                    'vip_server_ssl'        => null,
                ],
            ]);

            if ($response['state'] === 'unauthorized') {
                vipapi_error('token', 'the supplied token was rejected by NetBox');
            }

            if ($response['state'] !== 'ok' || $response['http'] !== 201) {
                vipapi_error('partial_write', 'the companion redirect could not be created', ['ports' => $written]);
            }
        }
    } elseif ($existing_redirect !== null) {
        $response = vipapi_nb('DELETE', '/api/ipam/services/' . (int)$existing_redirect['id'] . '/', $token);

        if ($response['state'] === 'unauthorized') {
            vipapi_error('token', 'the supplied token was rejected by NetBox');
        }

        if ($response['state'] !== 'ok' || ($response['http'] !== 204 && $response['http'] !== 404)) {
            vipapi_error('partial_write', 'the companion redirect could not be deleted', ['ports' => $written]);
        }
    }

    // Read the address back from NetBox so the response is the stored state,
    // not the pre-write snapshot (a dns_name PATCH is part of this request).
    $fresh = vipapi_ip($group_id, $address, $token);

    if ($fresh['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($fresh['state'] !== 'ok') {
        vipapi_error('upstream_error', 'the written VIP could not be read back');
    }

    json_response(vipapi_read($group, $fresh['ip'], $token));
}

function vipapi_route_delete($token, $group_name, $address, $port) {
    $resolved = vipapi_resolve($group_name, $address, $token);
    $group = $resolved['group'];
    $ip = $resolved['ip'];

    $services = vipapi_services_or_fail((int)$group['id'], (int)$ip['id'], $token, $group['name'], $address);

    $target = null;
    $redirect = null;

    foreach ($services as $service) {
        if (vipapi_port($service) === VIPAPI_REDIRECT_PORT && vipapi_is_redirect($service)) {
            if ($redirect === null) {
                $redirect = $service;
            }
            continue;
        }

        if (vipapi_port($service) === (int)$port && $target === null) {
            $target = $service;
        }
    }

    // The redirect may be addressed by its own port.
    if ((int)$port === VIPAPI_REDIRECT_PORT && $target === null && $redirect !== null) {
        $target = $redirect;
        $redirect = null;
    }

    if ($target === null) {
        json_response([
            'fhrp_group'       => $group,
            'address'          => vipapi_bare_address($ip['address'] ?? ''),
            'port'             => (int)$port,
            'deleted'          => false,
            'redirect_deleted' => false,
        ]);
    }

    $is_redirect_target = vipapi_is_redirect($target);

    // Deleting the companion while a 443 listener remains is refused and
    // deletes nothing: the redirect's lifetime is owned by that listener.
    if ($is_redirect_target) {
        $has_tls_listener = false;

        foreach ($services as $service) {
            if (vipapi_is_redirect($service)) {
                continue;
            }
            if (vipapi_port($service) !== VIPAPI_TLS_PORT) {
                continue;
            }

            $protocol = vipapi_scalar($service['custom_fields']['vip_listener_protocol'] ?? null);

            if ($protocol === 'tcp' || $protocol === 'https') {
                $has_tls_listener = true;
                break;
            }
        }

        if ($has_tls_listener) {
            vipapi_error(
                'redirect_protected',
                'the port 80 companion of the 443 listener cannot be deleted while that listener exists'
            );
        }
    }

    $deleted_redirect = false;
    $response = vipapi_nb('DELETE', '/api/ipam/services/' . (int)$target['id'] . '/', $token);

    if ($response['state'] === 'unauthorized') {
        vipapi_error('token', 'the supplied token was rejected by NetBox');
    }

    if ($response['state'] !== 'ok' || ($response['http'] !== 204 && $response['http'] !== 404)) {
        vipapi_error('upstream_error', 'the listener could not be deleted');
    }

    if ((int)$port === VIPAPI_TLS_PORT && $redirect !== null) {
        $response = vipapi_nb('DELETE', '/api/ipam/services/' . (int)$redirect['id'] . '/', $token);

        if ($response['state'] === 'unauthorized') {
            vipapi_error('token', 'the supplied token was rejected by NetBox');
        }

        if ($response['state'] !== 'ok' || ($response['http'] !== 204 && $response['http'] !== 404)) {
            vipapi_error(
                'partial_write',
                'the 443 listener was deleted but its companion redirect could not be',
                ['ports' => [(int)$port]]
            );
        }

        $deleted_redirect = true;
    }

    json_response([
        'fhrp_group'       => $group,
        'address'          => vipapi_bare_address($ip['address'] ?? ''),
        'port'             => (int)$port,
        'deleted'          => true,
        'redirect_deleted' => $deleted_redirect,
    ]);
}

// ---------------------------------------------------------------------------
// Bearer auth: the only credential source. No environment fallback, no
// container token, nothing read from the process environment.
// ---------------------------------------------------------------------------
function vipapi_bearer() {
    $header = '';

    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
            $header = $_SERVER[$key];
            break;
        }
    }

    if ($header === '' && function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $name => $value) {
            if (strcasecmp((string)$name, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }

    if (!preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $match)) {
        return null;
    }

    return $match[1];
}

// ---------------------------------------------------------------------------
// Router
// ---------------------------------------------------------------------------
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$token = vipapi_bearer();

if ($token === null) {
    vipapi_error('token', 'an Authorization: Bearer token is required');
}

$uri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')), '/');

if ($base !== '' && strpos($uri, $base) === 0) {
    $uri = substr($uri, strlen($base));
}

$path = trim($uri, '/');
$segments = $path === '' ? [] : explode('/', $path);

// /vips?fhrp_group=...
if (count($segments) === 1 && $segments[0] === 'vips') {
    if ($method !== 'GET') {
        header('Allow: GET');
        vipapi_error('method_not_allowed', $method . ' is not allowed on this route');
    }

    vipapi_route_list($token, $_GET);
}

if ($segments === [] || $segments[0] !== 'vips' || count($segments) < 3) {
    vipapi_error('not_found', 'no route matches this path');
}

$group_name = rawurldecode($segments[1]);
$address_raw = rawurldecode($segments[2]);
$address = vipapi_path_address($address_raw);

if ($group_name === '') {
    vipapi_error('bad_request', 'the FHRP group name is required in the path');
}

// One spelling of the key: a prefix in the path is 400, including the
// /vips/{group}/{address}/32 shape which is otherwise not a route.
if ($address === null) {
    vipapi_error('bad_address', 'path address must be a bare IPv4 address: ' . $address_raw);
}

if (count($segments) === 4 && preg_match('/^\d{1,3}$/', $segments[3])) {
    vipapi_error('bad_address', 'path address must be a bare IPv4 address: ' . $address_raw . '/' . $segments[3]);
}

// /vips/{group}/{address}
if (count($segments) === 3) {
    if ($method === 'GET') {
        vipapi_route_get($token, $group_name, $address);
    }

    if ($method === 'PUT') {
        vipapi_route_put($token, $group_name, $address);
    }

    header('Allow: GET, PUT');
    vipapi_error('method_not_allowed', $method . ' is not allowed on this route');
}

// /vips/{group}/{address}/listeners/{port}
if (count($segments) === 5 && $segments[3] === 'listeners') {
    $port = vipapi_path_port(rawurldecode($segments[4]));

    if ($port === null) {
        vipapi_error('bad_listener', 'path port must be an integer 1-65535: ' . rawurldecode($segments[4]));
    }

    if ($method === 'DELETE') {
        vipapi_route_delete($token, $group_name, $address, $port);
    }

    header('Allow: DELETE');
    vipapi_error('method_not_allowed', $method . ' is not allowed on this route');
}

vipapi_error('not_found', 'no route matches this path');
