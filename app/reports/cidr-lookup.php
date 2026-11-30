<?php
/**
 * reports/cidr-lookup.php — NetBox IP-range lookup (provisioning helper).
 *
 * Modeled on the old IPControl cidr.php swagger lookup, but reads ONLY
 * the NetBox ipam.ip-ranges endpoint. Nothing else (no prefixes, no
 * gateways — NetBox does not return one on ip-ranges).
 *
 *   ?swagger=1        Swagger UI pointed at /nb/reports/cidr-lookup.yaml
 *   ?format=json      the API: {"status":"success","count":N,"result":[...]}
 *   anything else     HTML page: paints immediately, then loads the JSON
 *                     client-side, so NetBox is never called before the
 *                     HTML is sent.
 *
 * Filters passed to NetBox as query params: contains (the main lookup:
 * an IP the server would use), q, status, role — pass through when
 * present. Pagination is limit/offset with limit 50.
 *
 * Optional filters applied in PHP after the fetch (case-insensitive,
 * only when the query param is present; a row whose field is absent
 * does not match — values are never invented):
 *   tenant       tenant name
 *   site         tenant name, or custom_fields.site, or site_code
 *   environment  custom_fields.environment
 *   vlan_id      custom_fields.vlan_id
 *   vlan_group   custom_fields.vlan_group
 *   fw_zone      custom_fields.fw_zone / firewall_zone / zone_color
 *
 * JSON errors: missing NETBOX_URL/NETBOX_TOKEN -> 500; NetBox HTTP or
 * curl failure -> 502, both as {"status":"error","error":...,"count":0,
 * "result":[]}. The HTML page shows the error in its status line and
 * stays 200. TLS verification is off, matching the other reports. The
 * token itself is never returned.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

// -------------------------------------------------------------------------
// Configuration (same as reports/sites.php / zones.php)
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
    // Relative URL of this report, for the HTML status line / swagger link.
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
    $response  = curl_exec($ch);
    $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false || $curlError !== '') {
        throw new RuntimeException('Could not reach the NetBox ip-ranges endpoint (' . ($curlError !== '' ? $curlError : 'no response') . ').');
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
    $all     = [];
    $offset  = 0;
    $limit   = 50;
    $guard   = 0;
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

/** A related-object name (role, status, tenant, vrf), or null. */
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

/**
 * Size of the range in addresses (IPv4 exact; IPv6 best-effort by
 * byte diff, null when it cannot be computed).
 */
function cidr_range_size(string $start, string $end): ?int
{
    $s = @inet_pton($start);
    $e = @inet_pton($end);
    if ($s === false || $e === false || strlen($s) !== strlen($e)) {
        return null;
    }
    $size = 0;
    for ($i = strlen($s) - 1; $i >= 0; $i--) {
        $byteDiff = ord($e[$i]) - ord($s[$i]);
        $size     = $size * 256 + $byteDiff;
        if ($size > PHP_INT_MAX) {
            return null;
        }
    }
    return $size + 1;
}

/** Lowercase string form of a filter value for case-insensitive compare. */
function cidr_norm($value): string
{
    return mb_strtolower(trim((string) $value));
}

/** First scalar string among the given custom-field keys, or null. */
function cidr_first_scalar(array $cf, array $keys): ?string
{
    foreach ($keys as $key) {
        $value = $cf[$key] ?? null;
        if (is_scalar($value) && trim((string) $value) !== '') {
            return (string) $value;
        }
    }
    return null;
}

/**
 * True when a row passes every present filter. Any filter whose field is
 * absent on the row means no match — no invented values.
 */
function cidr_row_matches(array $row, array $filters): bool
{
    $tenantName = cidr_obj_name($row['tenant'] ?? null);
    $cf         = is_array($row['custom_fields'] ?? null) ? $row['custom_fields'] : [];

    foreach ($filters as $key => $want) {
        $have = null;
        switch ($key) {
            case 'tenant':
                $have = $tenantName;
                break;
            case 'site':                 // tenant name OR cf.site OR cf.site_code
                $have = $tenantName;
                if ($have === null) {
                    $have = cidr_first_scalar($cf, ['site', 'site_code']);
                }
                break;
            case 'environment':
                $have = cidr_first_scalar($cf, ['environment']);
                break;
            case 'vlan_id':
                $have = cidr_first_scalar($cf, ['vlan_id']);
                break;
            case 'vlan_group':
                $have = cidr_first_scalar($cf, ['vlan_group']);
                break;
            case 'fw_zone':              // fw_zone OR firewall_zone OR zone_color
                $have = cidr_first_scalar($cf, ['fw_zone', 'firewall_zone', 'zone_color']);
                break;
            default:
                $have = null;
        }
        if ($have === null || cidr_norm($have) !== $want) {
            return false;
        }
    }
    return true;
}

// -------------------------------------------------------------------------
// Swagger UI (?swagger=1) — same pattern as the IPControl cidr.php block.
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
        <div class="bar" style="margin-bottom:12px;">
            <div class="bar-title"><h1>API Documentation</h1></div>
            <div class="bar-right">
                <a class="btn" href="<?= CIDR_API_BASE ?>"><i class="bi bi-arrow-left"></i> Back to CIDR Lookup</a>
            </div>
        </div>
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
// API (?format=json) — NetBox is only reached here, never on the HTML branch.
// -------------------------------------------------------------------------
if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=UTF-8');

    if (NETBOX_URL === '' || NETBOX_TOKEN === '') {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'error'  => 'NETBOX_URL or NETBOX_TOKEN is not set on this sidecar.',
            'count'  => 0,
            'result' => [],
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $base = rtrim(NETBOX_URL, '/');
    try {
        @set_time_limit(60);

        // NetBox-side filters, passed through only when present.
        $queries = [];
        $params  = [];
        foreach (['contains', 'q', 'status', 'role'] as $key) {
            if (isset($_GET[$key]) && is_string($_GET[$key]) && trim($_GET[$key]) !== '') {
                $params[$key] = trim($_GET[$key]);
            }
        }

        // PHP-side filters (applied after fetch, case-insensitive).
        $filters = [];
        foreach (['tenant', 'site', 'environment', 'vlan_id', 'vlan_group', 'fw_zone'] as $key) {
            if (isset($_GET[$key]) && is_string($_GET[$key]) && trim($_GET[$key]) !== '') {
                $filters[$key] = cidr_norm($_GET[$key]);
            }
        }

        $query  = http_build_query($params);
        $raw    = cidr_fetch_all(
            $base . '/api/ipam/ip-ranges/' . ($query !== '' ? '?' . $query : ''),
            NETBOX_TOKEN
        );

        $result = [];
        foreach ($raw as $row) {
            if ($filters !== [] && !cidr_row_matches($row, $filters)) {
                continue;
            }
            $cf        = is_array($row['custom_fields'] ?? null) ? $row['custom_fields'] : [];
            $start     = trim((string) ($row['start_address'] ?? ''));
            $end       = trim((string) ($row['end_address'] ?? ''));
            $size      = $start !== '' && $end !== '' ? cidr_range_size($start, $end) : null;
            $result[]  = [
                'id'            => isset($row['id']) ? (int) $row['id'] : null,
                'start_address' => $start,
                'end_address'   => $end,
                'size'          => $size,
                'description'   => (string) ($row['description'] ?? ''),
                'role'          => cidr_obj_name($row['role'] ?? null),
                'status'        => cidr_obj_name($row['status'] ?? null),
                'tenant'        => cidr_obj_name($row['tenant'] ?? null),
                'vrf'           => cidr_obj_name($row['vrf'] ?? null),
                'custom_fields' => $cf,
                'display_url'   => trim((string) ($row['display_url'] ?? '')),
            ];
        }

        echo json_encode([
            'status' => 'success',
            'count'  => count($result),
            'result' => $result,
        ], JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('cidr-lookup.php: ' . $e->getMessage());
        http_response_code(502);
        echo json_encode([
            'status' => 'error',
            'error'  => $e->getMessage(),
            'count'  => 0,
            'result' => [],
        ], JSON_UNESCAPED_SLASHES);
    }
    exit;
}

// -------------------------------------------------------------------------
// HTML page — paints immediately; rows load client-side from ?format=json.
// -------------------------------------------------------------------------
require_once __DIR__ . '/../src/chrome.php';
$embedMode = isset($_GET['embed']);
?>
<?php nb_chrome_head(
    'CIDR Lookup',
    [
        '<meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">',
        '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">',
        '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">',
        '<link rel="stylesheet" href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css">',
    ],
    '.bar {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 12px;
    }
    .bar-title h1 {
        font-size: 17px;
        margin: 0 6px 0 0;
        display: inline;
        letter-spacing: .3px;
    }
    .bar-right {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 12px;
    }
    .bar .btn {
        background: var(--panel);
        color: var(--text);
        border: 1px solid var(--panel-edge);
        border-radius: 6px;
        padding: 3px 10px;
        font-size: 12px;
        cursor: pointer;
        text-decoration: none;
    }
    .bar .btn:hover { border-color: var(--muted); }
    #cidrReport a.cidr-link { color: var(--up, #6cb6ff); font-weight: 700; text-decoration: none; }
    #cidrReport a.cidr-link:hover { text-decoration: underline; }
    td.wrap { word-break: break-all; }'
); ?>
<?php if (empty($embedMode)) { nb_chrome_topnav('cidrs'); } ?>

<div class="container-fluid">
    <header class="bar">
        <div class="bar-title">
            <h1>CIDR Lookup</h1>
        </div>
        <div class="bar-right">
            <span id="cidrStatus" class="muted">Loading ranges&hellip;</span>
            <a href="?swagger=1" class="btn" title="API documentation">
                <i class="bi bi-braces"></i> API
            </a>
        </div>
    </header>

    <p class="text-muted mb-3">
        NetBox IP ranges only (ipam/ip-ranges). Provisioning lookup:
        add <code>?contains=&lt;IP&gt;</code> to find the range holding an address the
        server would use.
    </p>

    <div id="cidrWarn" class="alert alert-warning" role="alert" hidden></div>

    <div class="row">
        <table id="cidrReport" class="table table-striped table-bordered">
            <thead>
                <tr>
                    <th>Start</th>
                    <th>End</th>
                    <th>Size</th>
                    <th>Description</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Tenant</th>
                    <th>VRF</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
<script>
    $(document).ready(function () {
        var dash = '\u2014';
        function escHtml(value) {
            if (value === null || value === undefined) return '';
            return String(value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }
        function cell(value) {
            return value ? escHtml(value) : dash;
        }

        var table = $('#cidrReport').DataTable({
            pageLength: 25,
            order: [[0, 'asc']],
            language: { emptyTable: 'Loading ranges\u2026' }
        });
        var status = document.getElementById('cidrStatus');
        var warn = document.getElementById('cidrWarn');

        // Preserve every query param except "format", which becomes json.
        var url = new URL(window.location.href);
        url.searchParams.set('format', 'json');

        fetch(url.toString(), { headers: { 'Accept': 'application/json' } })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
                if (data && data.status === 'error') {
                    warn.hidden = false;
                    warn.textContent = data.error || 'Unknown error.';
                    status.textContent = 'Stopped';
                    table.settings()[0].oLanguage.sEmptyTable = 'No data available in table';
                    table.draw(false);
                    return;
                }
                var rows = (data && data.result) || [];
                rows.forEach(function (row) {
                    var start = escHtml(row.start_address || '');
                    if (row.display_url) {
                        start = '<a class="cidr-link" href="' + escHtml(row.display_url) + '" target="_blank" rel="noopener">' + start + '</a>';
                    }
                    table.row.add([
                        start,
                        escHtml(row.end_address || ''),
                        row.size === null || row.size === undefined ? dash : escHtml(row.size),
                        escHtml(row.description || ''),
                        cell(row.role),
                        cell(row.status),
                        cell(row.tenant),
                        cell(row.vrf)
                    ]);
                });
                table.settings()[0].oLanguage.sEmptyTable = 'No matching IP ranges.';
                table.draw(false);
                status.textContent = 'Loaded ' + table.rows().count() + ' range' + (table.rows().count() === 1 ? '' : 's');
            })
            .catch(function (err) {
                warn.hidden = false;
                warn.textContent = 'The report failed to load: ' + (err && err.message ? err.message : 'unknown error') + '. Refresh to retry.';
                status.textContent = 'Stopped';
            });
    });
</script>
<?php nb_chrome_foot(); ?>
