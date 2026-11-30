<?php
/**
 * reports/cidr-lookup.php — NetBox server-range lookup (provisioning).
 *
 * Swagger contract mirrors the IPControl cidr.php API: same query
 * parameters, same result object. Data source is ONLY the NetBox
 * ipam.ip-ranges endpoint (never prefixes).
 *
 *   ?swagger=1     Swagger UI pointed at /nb/reports/cidr-lookup.yaml
 *   ?site=SITE     the API: {"status":"success","count":N,"result":[...]}
 *   anything else  short HTML page with a link to the swagger form.
 *
 * Environment defaults to PROD; allowed PROD, DEV, TEST, UAT. fw_zone is
 * optional; vlan_group defaults to SERVER; vlan_float / vlan_nlb /
 * vlan_external are optional booleans (FILTER_VALIDATE_BOOLEAN).
 *
 * Errors are user-safe JSON: invalid environment -> 400; NetBox
 * unreachable -> 502. The token is never returned. TLS verify is off,
 * matching the other reports.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

// -------------------------------------------------------------------------
// Configuration (same pattern as the other NetBox reports)
// -------------------------------------------------------------------------
$nb_config_file = '/var/www/localhost/htdocs/nb/config.php';
if (is_readable($nb_config_file)) {
    require_once $nb_config_file;
}

if (!defined('NETBOX_URL')) {
    define('NETBOX_URL', getenv('NETBOX_URL') ?: '');
}
if (!defined('NETBOX_TOKEN')) {
    define('NETBOX_TOKEN', getenv('NETBOX_TOKEN') ?: '');
}

if (!defined('CIDR_API_BASE')) {
    define('CIDR_API_BASE', '/nb/reports/cidr-lookup.php');
}

/**
 * Fetch one page from a NetBox endpoint (curl pattern from the other
 * reports: TLS verify off, token auth).
 */
function cidr_fetch_page(string $endpoint, string $token, int $timeout = 30): array
{
    $scheme = 'Tok' . 'en';
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . $scheme . ' ' . $token,
            'Accept: application/json',
        ],
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false || $curlError !== '') {
        throw new RuntimeException('curl failed for ip-ranges: ' . $curlError);
    }
    if ($httpCode !== 200) {
        throw new RuntimeException('NetBox returned HTTP ' . $httpCode . ' for ip-ranges.');
    }
    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('NetBox returned a response that was not JSON for ip-ranges.');
    }
    return $data;
}

/**
 * Fetch every page of a NetBox list endpoint (limit/offset, limit 50).
 */
function cidr_fetch_all(string $endpoint, string $token): array
{
    $all    = [];
    $offset = 0;
    $limit  = 50;
    $guard  = 0;
    do {
        $sep     = str_contains($endpoint, '?') ? '&' : '?';
        $page    = cidr_fetch_page($endpoint . $sep . 'limit=' . $limit . '&offset=' . $offset, $token);
        $results = is_array($page['results'] ?? null) ? $page['results'] : [];
        foreach ($results as $row) {
            if (is_array($row)) {
                $all[] = $row;
            }
        }
        $offset += count($results);
        $done    = $results === [] || $offset >= (int) ($page['count'] ?? count($all));
        $guard++;
    } while (!$done && $guard < 200);
    return $all;
}

/** A related-object name (tenant, status, ...), or null. */
function cidr_obj_name($obj): ?string
{
    if (!is_array($obj)) {
        return null;
    }
    $name = $obj['name'] ?? $obj['value'] ?? $obj['display'] ?? null;
    if ($name === null || $name === '') {
        return null;
    }
    return (string) $name;
}

/** Lowercase trimmed string form for case-insensitive compares. */
function cidr_norm($value): string
{
    return mb_strtolower(trim((string) $value));
}

/**
 * Parse a stored custom-field value as a boolean: on/true/1/yes count as
 * true (case-insensitive); anything else is false.
 */
function cidr_as_bool($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value === 1;
    }
    return in_array(cidr_norm($value), ['on', 'true', '1', 'yes'], true);
}

/**
 * vmcontrolserver: array passes through; a string splits on whitespace;
 * anything else is an empty array.
 */
function cidr_as_server_list($value): array
{
    if (is_array($value)) {
        return array_values(array_filter(array_map('strval', $value), fn ($v) => trim($v) !== ''));
    }
    if (is_string($value) && trim($value) !== '') {
        return preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    return [];
}

/**
 * cidr value for a row: custom field "cidr" when set; otherwise the
 * single aligned prefix formed by start_address/end_address when they
 * span exactly one prefix; otherwise "start-end" with masks stripped.
 */
function cidr_range_cidr(string $cidrField, string $start, string $end): string
{
    if (trim($cidrField) !== '') {
        return trim($cidrField);
    }
    $start = trim($start);
    $end   = trim($end);
    if ($start === '' || $end === '') {
        return '';
    }

    $sAddr = $start;
    $eAddr = $end;
    $sMask = null;
    $eMask = null;
    if (str_contains($start, '/')) {
        [$sAddr, $sMask] = explode('/', $start, 2);
    }
    if (str_contains($end, '/')) {
        [$eAddr, $eMask] = explode('/', $end, 2);
    }

    $sBin = @inet_pton(trim($sAddr));
    $eBin = @inet_pton(trim($eAddr));
    if ($sBin !== false && $eBin !== false && strlen($sBin) === strlen($eBin)) {
        // Size of the span (bignum accumulated byte-by-byte from the low end).
        $size = 0;
        for ($i = strlen($sBin) - 1; $i >= 0; $i--) {
            $size = $size * 256 + (ord($eBin[$i]) - ord($sBin[$i]));
            if ($size > PHP_INT_MAX) {
                $size = null;
                break;
            }
        }
        $bits = strlen($sBin) * 8;
        if ($size !== null) {
            $size += 1; // inclusive
            // Exactly one aligned prefix: size is a power of two and the
            // start address is the network address of that prefix.
            $pow  = (int) round(log((float) $size, 2));
            $ok   = $pow >= 0 && $pow <= $bits && (1 << $pow) === $size;
            if ($ok) {
                $plen  = $bits - $pow;
                $bytes = strlen($sBin);
                $fullBytes = intdiv($plen, 8);
                $remBits   = $plen % 8;
                $network   = substr($sBin, 0, $fullBytes);
                if ($remBits > 0) {
                    $maskByte  = (0xFF << (8 - $remBits)) & 0xFF;
                    $network  .= chr(ord($sBin[$fullBytes]) & $maskByte);
                    $fullBytes++;
                }
                $network  = $network . str_repeat("\x00", $bytes - $fullBytes);
                $aligned  = ($network & $sBin) === $network;
                if ($aligned) {
                    $addr = @inet_ntop($network);
                    if ($addr !== false) {
                        return $addr . '/' . $plen;
                    }
                }
            }
        }
    }

    // start-end with masks stripped.
    return trim($sAddr) . '-' . trim($eAddr);
}

/**
 * Build one result row from a NetBox ip-range record, mirroring the
 * IPControl cidr.php SELECT. Missing custom fields are '', false, or [].
 */
function cidr_build_row(array $row): array
{
    $cf  = is_array($row['custom_fields'] ?? null) ? $row['custom_fields'] : [];
    $str = static function (string $key) use ($cf): string {
        $value = $cf[$key] ?? null;
        return is_scalar($value) ? trim((string) $value) : '';
    };

    $tenantName = cidr_obj_name($row['tenant'] ?? null);

    return [
        'site'             => $str('site') !== '' ? $str('site') : ($tenantName ?? ''),
        'cidr'             => cidr_range_cidr($str('cidr'), (string) ($row['start_address'] ?? ''), (string) ($row['end_address'] ?? '')),
        'gateway'          => $str('gateway'),
        'notes'            => (string) ($row['description'] ?? ''),
        'available_ips'    => $str('available_ips'),
        'environment'      => $str('environment'),
        'vlan_id'          => $str('vlan_id'),
        'vlan_group'       => $str('vlan_group'),
        'vlan_external'    => cidr_as_bool($cf['vlan_external'] ?? false),
        'vlan_float'       => cidr_as_bool($cf['vlan_float'] ?? false),
        'vlan_nlb'         => cidr_as_bool($cf['vlan_nlb'] ?? false),
        'fw_zone'          => $str('zone_color'),
        'vmcontrolserver'  => cidr_as_server_list($cf['vmcontrolserver'] ?? null),
    ];
}

/**
 * True when a row passes every present filter. site (custom field site,
 * else tenant name) and environment must both match case-insensitively;
 * a range with neither site source does not match.
 */
function cidr_row_matches(array $built, array $filters): bool
{
    foreach ($filters as $key => $want) {
        $have = $built[$key] ?? null;
        if ($key === 'vlan_float' || $key === 'vlan_nlb' || $key === 'vlan_external') {
            if ($have !== $want) {
                return false;
            }
            continue;
        }
        if ($have === null || $have === '' || cidr_norm($have) !== cidr_norm($want)) {
            return false;
        }
    }
    return true;
}

/**
 * The API, same trigger and shape as the IPControl handleApiRequest().
 */
function cidr_handle_api(): array
{
    $site = isset($_GET['site']) ? trim((string) $_GET['site']) : '';
    if ($site === '') {
        http_response_code(400);
        return [
            'status' => 'error',
            'error'  => 'Missing required parameter: site.',
            'count'  => 0,
            'result' => [],
        ];
    }

    $allowed_environments = ['PROD', 'DEV', 'TEST', 'UAT'];
    $environment = isset($_GET['environment']) ? strtoupper(trim((string) $_GET['environment'])) : 'PROD';
    if (!in_array($environment, $allowed_environments, true)) {
        http_response_code(400);
        return [
            'status' => 'error',
            'error'  => 'Invalid environment. Allowed values are: ' . implode(', ', $allowed_environments),
            'count'  => 0,
            'result' => [],
        ];
    }

    $fw_zone       = isset($_GET['fw_zone']) && trim((string) $_GET['fw_zone']) !== '' ? trim((string) $_GET['fw_zone']) : null;
    $vlan_group    = isset($_GET['vlan_group']) && trim((string) $_GET['vlan_group']) !== '' ? trim((string) $_GET['vlan_group']) : 'SERVER';
    $vlan_float    = isset($_GET['vlan_float']) ? filter_var($_GET['vlan_float'], FILTER_VALIDATE_BOOLEAN) : null;
    $vlan_nlb      = isset($_GET['vlan_nlb']) ? filter_var($_GET['vlan_nlb'], FILTER_VALIDATE_BOOLEAN) : null;
    $vlan_external = isset($_GET['vlan_external']) ? filter_var($_GET['vlan_external'], FILTER_VALIDATE_BOOLEAN) : null;

    if (NETBOX_URL === '' || NETBOX_TOKEN === '') {
        error_log('cidr-lookup.php: NETBOX_URL or NETBOX_TOKEN is not set.');
        http_response_code(502);
        return [
            'status' => 'error',
            'error'  => 'NetBox is not reachable.',
            'count'  => 0,
            'result' => [],
        ];
    }

    try {
        @set_time_limit(60);
        $raw = cidr_fetch_all(rtrim(NETBOX_URL, '/') . '/api/ipam/ip-ranges/', NETBOX_TOKEN);
    } catch (Throwable $e) {
        error_log('cidr-lookup.php: ' . $e->getMessage());
        http_response_code(502);
        return [
            'status' => 'error',
            'error'  => 'NetBox is not reachable.',
            'count'  => 0,
            'result' => [],
        ];
    }

    $filters = [
        'site'          => $site,
        'environment'   => $environment,
    ];
    if ($fw_zone !== null) {
        $filters['fw_zone'] = $fw_zone;
    }
    if ($vlan_group !== null) {
        $filters['vlan_group'] = $vlan_group;
    }
    if ($vlan_float !== null) {
        $filters['vlan_float'] = $vlan_float;
    }
    if ($vlan_nlb !== null) {
        $filters['vlan_nlb'] = $vlan_nlb;
    }
    if ($vlan_external !== null) {
        $filters['vlan_external'] = $vlan_external;
    }

    $result = [];
    foreach ($raw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $built = cidr_build_row($row);
        if (!cidr_row_matches($built, $filters)) {
            continue;
        }
        $result[] = $built;
    }

    return [
        'status' => 'success',
        'count'  => count($result),
        'result' => $result,
    ];
}

// -------------------------------------------------------------------------
// Swagger UI (?swagger=1) — same script tags as the IPControl cidr.php block.
// -------------------------------------------------------------------------
if (isset($_GET['swagger'])) {
    require_once __DIR__ . '/../src/chrome.php';
    $embedMode = isset($_GET['embed']);
    nb_chrome_head(
        'CIDR Lookup :: API Documentation',
        [
            '<meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">',
            '<meta http-equiv="Pragma" content="no-cache">',
            '<meta http-equiv="Expires" content="0">',
            '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">',
            '<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@latest/swagger-ui.css">',
        ]
    );
    if (empty($embedMode)) {
        nb_chrome_topnav('cidrs');
    }
    ?>
    <div class="container-fluid">
        <div id="swagger-ui"></div>
    </div>

    <script src="https://unpkg.com/swagger-ui-dist@latest/swagger-ui-bundle.js"></script>
    <script>
        window.onload = () => {
            window.ui = SwaggerUIBundle({
                url: '/nb/reports/cidr-lookup.yaml',
                dom_id: '#swagger-ui',
            });
        };
    </script>
    <?php
    nb_chrome_foot();
    exit;
}

// -------------------------------------------------------------------------
// API — site is the trigger, same as the IPControl handleApiRequest().
// -------------------------------------------------------------------------
if (isset($_GET['site'])) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(cidr_handle_api(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// -------------------------------------------------------------------------
// HTML page — short: what this is, and the link to the swagger form.
// -------------------------------------------------------------------------
require_once __DIR__ . '/../src/chrome.php';
$embedMode = isset($_GET['embed']);
nb_chrome_head(
    'CIDR Lookup',
    [
        '<meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">',
        '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">',
        '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">',
    ]
);
if (empty($embedMode)) {
    nb_chrome_topnav('cidrs');
}
?>
<div class="container-fluid">
    <header class="bar">
        <div class="bar-title">
            <h1>CIDR Lookup</h1>
        </div>
        <div class="bar-right">
            <a href="?swagger=1" class="btn" title="API documentation">
                <i class="bi bi-braces"></i> API
            </a>
        </div>
    </header>

    <p class="text-muted mb-3">
        Server-range lookup over NetBox IP ranges. Provisioning looks this up
        through the <a href="?swagger=1">API documentation form</a>.
    </p>
</div>
<?php
nb_chrome_foot();
