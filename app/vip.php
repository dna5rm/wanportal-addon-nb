<?php

require_once __DIR__ . '/src/chrome.php';

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

$pageTitle = 'VIP Builder';

nb_chrome_head($pageTitle);
nb_chrome_topnav('vips');
?>
    <style>
        /* Embed fills the iframe (the SPA shell owns its 56px topnav);
           standalone subtracts the chrome topnav instead. */
<?php if (nb_chrome_embed()): ?>
        html, body {
            height: 100%;
            margin: 0;
            padding: 0;
            overflow: hidden;
        }

        .page-col {
            height: 100%;
            min-height: 0;
        }
<?php else: ?>
        .page-col {
            height: calc(100vh - 60px);
        }
<?php endif; ?>

        .page-col {
            display: flex;
            flex-direction: column;
            min-height: 0;
        }

        .app-body {
            display: flex;
            flex: 1;
            min-height: 0;
        }

        .bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 8px;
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

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: var(--panel);
            color: var(--text);
            border: 1px solid var(--panel-edge);
            border-radius: 6px;
            padding: 3px 10px;
            font-family: inherit;
            font-size: 12px;
            line-height: 1.45;
            cursor: pointer;
            text-decoration: none;
        }

        .btn:hover:not(:disabled) { border-color: var(--muted); color: var(--text); }
        .btn:disabled { opacity: .65; cursor: not-allowed; }

        .badge {
            display: inline-block;
            border-radius: 6px;
            padding: 3px 10px;
            font-size: 12px;
            border: 1px solid var(--panel-edge);
            background: var(--panel);
            color: var(--muted);
        }

        .badge.b-ok     { background: var(--up-bg);     color: var(--up);     border-color: var(--up); }
        .badge.b-warn   { background: var(--warn-bg);   color: var(--warn);   border-color: var(--warn); }
        .badge.b-danger { background: var(--danger-bg); color: var(--danger); border-color: var(--danger); }

        /* The form pane is the ONE scroll surface. */
        #form-pane {
            width: 380px;
            min-width: 340px;
            flex-shrink: 0;
            background: var(--panel);
            border-right: 1px solid var(--panel-edge);
            color: var(--text);
            display: flex;
            flex-direction: column;
            min-height: 0;
            padding: 12px;
            overflow-y: auto;
        }

        #diagram-pane {
            flex: 1;
            min-width: 0;
            min-height: 0;
            padding: 12px;
            overflow-y: auto;
        }

        .form-group { margin-bottom: 8px; }

        .form-group label {
            display: block;
            font-weight: 500;
            font-size: 13px;
            margin-bottom: 4px;
        }

        .form-control {
            display: block;
            width: 100%;
            box-sizing: border-box;
            padding: 5px 10px;
            font-family: inherit;
            font-size: 13px;
            background: var(--bg);
            color: var(--text);
            border: 1px solid var(--panel-edge);
            border-radius: 6px;
        }

        .form-control:focus {
            border-color: var(--up);
            outline: none;
            box-shadow: 0 0 0 .2rem var(--up-bg);
        }

        input[type="checkbox"] { accent-color: var(--up); }

        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

        /* The checkbox is a lookup indicator, never a control. */
        .check-row {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .check-row input[type="checkbox"],
        .m-row input[type="checkbox"] {
            flex: none;
            width: 15px;
            height: 15px;
            margin: 0;
            cursor: default;
        }

        .check-row .form-control { flex: 1; min-width: 0; }

        .check-line {
            font-size: 12px;
            margin-top: 3px;
            min-height: 16px;
            color: var(--muted);
        }

        .check-line.ok   { color: var(--up); }
        .check-line.miss { color: var(--muted); }
        .check-line.amb  { color: var(--warn); }
        .check-line.err  { color: var(--danger); }

        /* Load balancers are a check list, not a pick-one select: every
           checked group gets the same listeners on save. */
        .group-list {
            display: flex;
            flex-direction: column;
            gap: 1px;
            max-height: 168px;
            overflow-y: auto;
            background: var(--bg);
            border: 1px solid var(--panel-edge);
            border-radius: 6px;
            padding: 5px 8px;
        }

        .form-group .group-pick {
            display: flex;
            align-items: center;
            gap: 7px;
            font-size: 13px;
            font-weight: 400;
            margin: 0;
            padding: 2px 0;
            cursor: pointer;
        }

        .group-pick input[type="checkbox"] {
            flex: none;
            width: 15px;
            height: 15px;
            margin: 0;
            cursor: pointer;
        }

        .group-empty {
            font-size: 12px;
            color: var(--muted);
            padding: 2px 0;
        }

        .row-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 4px;
        }

        .row-head label { margin-bottom: 0; }

        .listener-box {
            background: var(--bg);
            border: 1px solid var(--panel-edge);
            border-radius: 6px;
            padding: 8px;
            margin-bottom: 8px;
        }

        .l-row {
            display: flex;
            align-items: flex-end;
            gap: 6px;
            flex-wrap: wrap;
            margin-bottom: 6px;
        }

        .l-field { display: flex; flex-direction: column; min-width: 0; }

        .l-lab {
            font-size: 11px;
            color: var(--muted);
            margin-bottom: 2px;
        }

        .l-w-port   { width: 74px; }

        .l-port {
            -moz-appearance: textfield;
            appearance: textfield;
        }
        .l-port::-webkit-outer-spin-button,
        .l-port::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        .l-w-proto  { width: 76px; }
        .l-w-node   { width: 74px; }
        .l-w-pers   { width: 100px; }
        .l-w-lb     { width: 140px; }

        .l-del { margin-left: auto; }

        .l-cert {
            font-size: 11px;
            color: var(--muted);
            padding-bottom: 5px;
        }

        .l-cert.ok  { color: var(--up); }
        .l-cert.bad { color: var(--warn); }

        .l-members-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin: 6px 0 4px;
        }

        .m-row {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 4px;
        }

        .m-addr { flex: 1; min-width: 0; }
        .m-del { padding: 3px 8px; }

        .form-msg {
            font-size: 12px;
            color: var(--danger);
            margin-top: 6px;
        }

        .action-msg {
            font-size: 12px;
            margin-top: 6px;
            min-height: 16px;
            color: var(--muted);
        }

        .action-msg.ok     { color: var(--up); }
        .action-msg.warn   { color: var(--warn); }
        .action-msg.danger { color: var(--danger); }

        .submit-row {
            margin-top: auto;
            padding-top: 8px;
        }

        #submit-btn {
            background: var(--up);
            border-color: var(--up);
            /* Ink on the theme-invariant --up fill stays literal (the dark
               --bg value) so it reads on green in both themes. */
            color: #0e1319;
            width: 100%;
            padding: 7px 10px;
            font-size: 13px;
        }

        #submit-btn:hover:not(:disabled) {
            border-color: var(--text);
        }


        #diagram {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 12px;
            line-height: 1.6;
            color: var(--text);
        }

        .dg-empty { color: var(--muted); }

        .dg-node {
            display: inline-block;
            position: relative;
            background: var(--panel);
            color: var(--text);
            border: 1px solid var(--panel-edge);
            border-radius: 6px;
            padding: 2px 8px;
        }

        .dg-limits { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; margin-bottom: 12px; }
        /* Box colors are role tints (lb / vip / listener / redirect), not health states. */
        .dg-lb     { font-weight: 600; max-width: 280px; overflow-wrap: anywhere;
                     border-color: var(--up); background: color-mix(in srgb, var(--up) 14%, var(--panel)); }
        .dg-vip    { font-weight: 600; max-width: 280px; overflow-wrap: anywhere;
                     border-color: #5b9cf6; background: color-mix(in srgb, #5b9cf6 14%, var(--panel)); }
        .dg-addr   { display: block; font-weight: 400; color: var(--muted); }
        .dg-none   { color: var(--muted); border-style: dashed; }

        /* One address, one head box: the DNS name under it, then a chip per
           load balancer, so N pairs never read as N stacked copies. */
        .dg-head      { display: block; max-width: 300px; }
        .dg-head-addr { font-weight: 600; overflow-wrap: anywhere; }
        .dg-chips {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 4px;
            margin-top: 2px;
        }
        .dg-chips .chip { margin-left: 0; }

        .chip {
            display: inline-block;
            margin-left: 6px;
            padding: 0 6px;
            border: 1px solid var(--panel-edge);
            border-radius: 5px;
            font-size: 11px;
            font-weight: 400;
            color: var(--muted);
            vertical-align: middle;
        }

        .chip-shared { color: var(--warn); border-color: var(--warn); }

        /* Listener node box: amber edge + faint amber fill, role not state. */
        .dg-node.dg-c-row { border-color: var(--warn);
                            background: color-mix(in srgb, var(--warn) 14%, var(--panel)); }

        .dg-line { color: var(--muted); font-size: 11px; }
        .dg-mem  { color: var(--text); }

        .dg-branch { margin-left: 12px; padding-left: 16px; border-left: 1px solid var(--panel-edge); }
        .dg-lists  { margin-top: 6px; }
        .dg-l      { margin: 10px 0; display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
        .dg-mems   { margin-left: 10px; display: flex; flex-direction: column; align-items: flex-start; gap: 1px; }
        .dg-redirw { margin-top: 6px; }

        /* Elbows pin to the node's first line, so wrapped names still connect. */
        .dg-branch > .dg-node::before,
        .dg-l > .dg-node::before,
        .dg-lists > .dg-node::before,
        .dg-redirw > .dg-node::before {
            content: '';
            position: absolute;
            left: -16px;
            top: 12px;
            width: 16px;
            border-top: 1px solid var(--panel-edge);
        }
        .dg-redirw > .dg-node::before { border-top-style: dashed; }
        /* Redirect: dashed amber-gold tint, role-not-state, visibly a redirect. */
        .dg-node.dg-redir { border-style: dashed; border-color: var(--warn);
                            background: color-mix(in srgb, var(--warn) 10%, var(--panel)); color: var(--muted); }
    </style>

    <div class="page-col">

        <header class="bar">
            <div class="bar-title">
                <h1>VIP Builder</h1>
            </div>
            <div class="bar-right">
                <span id="status-badge" class="badge">Idle</span>
                <a class="btn" href="/nb/vip-swagger">API</a>
                <button id="clear-btn" class="btn" type="button">Clear</button>
            </div>
        </header>

        <div class="app-body">

        <div id="form-pane">

            <div class="form-group">
                <label for="netbox-token">NetBox API Token</label>
                <input type="password" class="form-control" id="netbox-token" placeholder="Enter your NetBox API token">
            </div>

            <!-- Names the listener services and supplies the listener
                 certificate record (vip_server_ssl). -->
            <div class="form-group">
                <label for="fqdn">VIP DNS Name (CN)</label>
                <div class="check-row">
                    <input type="checkbox" id="fqdn-ok" class="lookup-check" disabled>
                    <input type="text" class="form-control" id="fqdn" placeholder="required for an https listener" autocomplete="off" spellcheck="false">
                </div>
                <div class="check-line" id="fqdn-line">&nbsp;</div>
            </div>

            <div class="form-group">
                <label for="vip-address">VIP address</label>
                <div class="check-row">
                    <input type="checkbox" id="addr-ok" class="lookup-check" disabled>
                    <input type="text" class="form-control" id="vip-address" placeholder="192.0.2.10" autocomplete="off" spellcheck="false">
                </div>
                <div class="check-line" id="addr-line">&nbsp;</div>
            </div>

            <!-- Every checked group is a load balancer the save writes to;
                 the listeners above are the same set on each one. -->
            <div class="form-group">
                <label id="fhrp-label">Load balancer</label>
                <div id="fhrp-groups" class="group-list" role="group" aria-labelledby="fhrp-label">
                    <div class="group-empty">loading load balancers…</div>
                </div>
                <div class="check-line" id="fhrp-line">&nbsp;</div>
            </div>

            <div class="form-group">
                <div class="row-head">
                    <label>Listeners</label>
                    <button id="listener-add" class="btn" type="button">+ listener</button>
                </div>
                <div id="listeners"></div>
            </div>

            

            <div id="form-msg" class="form-msg" hidden></div>
            <div id="action-msg" class="action-msg" hidden></div>

            <div class="submit-row">
                <button id="submit-btn" class="btn" type="button" disabled>Save VIP</button>
            </div>

        </div>

        <div id="diagram-pane">
            <div id="diagram"></div>
        </div>

    </div>

    </div>

    <script>
    (function () {
        'use strict';

        var API = '/nb/api/vip.php';   // caller's Bearer token is the NetBox token
        var LISTENER_PROTOCOLS = ['https', 'http', 'tcp'];
        var TARGET_PROTOCOLS = ['https', 'http', 'tcp'];
        var PERSISTENCE = [['source-ip', 'source-ip'], ['cookie', 'cookie'], ['none', 'none']];
        var LB_METHODS = [['round-robin', 'round-robin'], ['least-connections', 'least-connections']];

        function $(id) { return document.getElementById(id); }

        var tokenInput = $('netbox-token');
        var fqdnInput    = $('fqdn');
        var addrInput    = $('vip-address');
        var fqdnOk       = $('fqdn-ok');
        var addrOk       = $('addr-ok');
        var fqdnLine     = $('fqdn-line');
        var addrLine     = $('addr-line');
        var groupList    = $('fhrp-groups');
        var groupLine    = $('fhrp-line');
        var listenersBox = $('listeners');
        var listenerAdd  = $('listener-add');
                        var submitBtn    = $('submit-btn');
        var formMsg      = $('form-msg');
        var actionMsg    = $('action-msg');
        var badge        = $('status-badge');
        var clearBtn     = $('clear-btn');
        var diagram      = $('diagram');

        // idle | checking | found | missing | ambiguous | mismatch | error
        var fqdnState = 'idle', fqdnCount = 0, fqdnRecord = null, lastFqdn = null;
        var addrState = 'idle', addrDetail = '', addrGroup = null, lastAddr = null, addrErr = '', addrRoleUnset = false;
        var addrCount = 0, filledAddr = null;
        var addrCopies = null, addrCopiesDiffer = false;
        var groupsState = 'idle', groupsFor = null;
        var busyFlag = false;
        var redirectKnown = false;
        var keepGroupChecks = false;
        var fqdnTimer = null, addrTimer = null;

        function norm(s) { return String(s || '').trim().toLowerCase(); }
        function trim(s) { return String(s || '').trim(); }

        function el(tag, cls, text) {
            var n = document.createElement(tag);
            if (cls) n.className = cls;
            if (text !== undefined && text !== null) n.textContent = String(text);
            return n;
        }

        function getTok() { return trim(tokenInput.value); }

        // The token box persists in the browser only, under the key CertMgr
        // uses; it is never written into the page text.
        var TOKEN_KEY = 'wanportal-nb-token';
        function saveTok() {
            var t = getTok();
            try {
                if (t) window.localStorage.setItem(TOKEN_KEY, t);
                else window.localStorage.removeItem(TOKEN_KEY);
            } catch (e) { /* private mode / disabled storage: token just won't persist */ }
        }

        // A bare IPv4 address or the same address with /32; anything else invalid.
        function addrBare(s) {
            s = trim(s);
            if (/^\/\d+/.test(s)) return '';
            var i = s.indexOf('/');
            if (i === -1) return s;
            if (s.slice(i + 1) !== '32') return '';
            return s.slice(0, i);
        }

        // Pool members keep any prefix NetBox gave them: it is stripped at the
        // first '/' and the bare host address is used for lookup and save.
        function memberBare(s) {
            s = trim(s);
            var i = s.indexOf('/');
            return i === -1 ? s : s.slice(0, i);
        }

        function apiCall(method, qs, body) {
            var headers = {
                'Accept': 'application/json'
            };
            if (body) headers['Content-Type'] = 'application/json';
            // No token in the box: fail here instead of hitting the API.
            if (!getTok()) {
                return Promise.resolve({ status: 0, body: null, text: 'NetBox API token is required' });
            }
            headers['Authorization'] = 'Bearer ' + getTok();
            return fetch(API + '?' + qs, {
                method: method,
                headers: headers,
                body: body ? JSON.stringify(body) : undefined
            }).then(function (r) {
                return r.text().then(function (t) {
                    var j = null;
                    try { j = t ? JSON.parse(t) : null; } catch (e) { j = null; }
                    return { status: r.status, body: j, text: t };
                });
            });
        }

        function errText(r) {
            if (r && r.body && r.body.error) return String(r.body.error);
            if (r && r.text) return String(r.text).slice(0, 200);
            return 'unknown error';
        }

        function loadGroups() {
            if (!getTok()) {
                groupsState = 'idle';
                groupList.textContent = '';
                groupList.appendChild(el('div', 'group-empty', 'enter your NetBox API token'));
                paintGroup('enter your NetBox API token to load load balancers');
                return;
            }
            if (groupsFor !== null && groupsState === 'found') return;
            groupsFor = true;
            groupsState = 'checking';
            paintGroup();

            apiCall('GET', 'action=fhrp-groups').then(function (r) {
                var keep = checkedGroups().map(function (g) { return g.id; });

                if (r.status !== 200 || !r.body || !Array.isArray(r.body.groups)) {
                    groupsState = 'error';
                    groupList.textContent = '';
                    groupList.appendChild(el('div', 'group-empty', 'load balancers failed to load'));
                    paintGroup(errText(r));
                    refreshUI();
                    return;
                }

                groupsState = 'found';
                groupList.textContent = '';

                if (!r.body.groups.length) {
                    groupList.appendChild(el('div', 'group-empty', 'no load balancers in NetBox'));
                }

                r.body.groups.forEach(function (g) {
                    addGroupBox({ id: g.id, name: g.name });
                });

                if (keep.length) setCheckedGroups(keep);
                paintGroup();
                refreshUI();
            }).catch(function (e) {
                groupsState = 'error';
                groupList.textContent = '';
                groupList.appendChild(el('div', 'group-empty', 'load balancers failed to load'));
                paintGroup(e && e.message ? e.message : 'load balancers failed to load');
                refreshUI();
            });
        }

        function addGroupBox(g) {
            var wrap = el('label', 'group-pick');
            var box = el('input', 'group-box');
            box.type = 'checkbox';
            box.value = String(g.id);
            box.setAttribute('data-name', g.name || ('group ' + g.id));
            wrap.appendChild(box);
            wrap.appendChild(el('span', '', g.name || ('group ' + g.id)));
            groupList.appendChild(wrap);
            return box;
        }

        function groupBoxes() {
            return Array.prototype.slice.call(groupList.querySelectorAll('.group-box'));
        }

        // Every checked group is a load balancer the save writes to.
        function checkedGroups() {
            var out = [];
            groupBoxes().forEach(function (b) {
                if (!b.checked) return;
                out.push({
                    id: parseInt(b.value, 10),
                    name: b.getAttribute('data-name') || b.value
                });
            });
            return out;
        }

        // Check exactly this set: a group the list has not loaded yet (an
        // address copy names its own group) gets a box of its own.
        function checkOnlyGroups(pairs) {
            var want = {};
            (pairs || []).forEach(function (p) {
                want[String(p.id)] = p.name || ('group ' + p.id);
            });

            Object.keys(want).forEach(function (id) {
                var found = false;
                groupBoxes().forEach(function (b) { if (b.value === id) found = true; });
                if (!found) addGroupBox({ id: id, name: want[id] });
            });

            groupBoxes().forEach(function (b) {
                b.checked = Object.prototype.hasOwnProperty.call(want, b.value);
            });
        }

        function setCheckedGroups(ids) {
            var want = {};
            (ids || []).forEach(function (id) { want[String(id)] = true; });
            groupBoxes().forEach(function (b) {
                b.checked = Object.prototype.hasOwnProperty.call(want, b.value);
            });
        }

        function paintGroup(extra) {
            var cls = 'check-line', txt = extra || '';
            if (!txt) {
                if (groupsState === 'checking') txt = 'loading\u2026';
                else if (groupsState === 'found') {
                    var total = groupBoxes().length, picked = checkedGroups().length;
                    txt = total + ' group(s)' + (picked ? ' \u00b7 ' + picked + ' selected' : '');
                }
            }
            if (groupsState === 'error') cls += ' err';
            else if (groupsState === 'found' && !extra) cls += ' ok';
            groupLine.className = cls;
            groupLine.textContent = txt || '\u00a0';
        }

        function scheduleFqdn() {
            window.clearTimeout(fqdnTimer);
            fqdnTimer = window.setTimeout(checkFqdn, 450);
        }

        function scheduleAddr() {
            window.clearTimeout(addrTimer);
            addrTimer = window.setTimeout(checkAddress, 450);
        }

        function checkFqdn() {
            var v = norm(fqdnInput.value);
            if (!v) {
                fqdnState = 'idle'; fqdnCount = 0; fqdnRecord = null; lastFqdn = null;
                paintFqdn(); refreshUI();
                return;
            }
            if (v === lastFqdn && fqdnState !== 'checking' && fqdnState !== 'error') return;
            lastFqdn = v;
            fqdnState = 'checking'; paintFqdn();

            apiCall('GET', 'action=dns&fqdn=' + encodeURIComponent(v)).then(function (r) {
                if (norm(fqdnInput.value) !== v) return;
                if (r.status === 200) {
                    fqdnState = 'found'; fqdnCount = 1;
                    fqdnRecord = (r.body && r.body.dns_id) || null;

                    var linked = trim((r.body && r.body.address) || '');
                    if (linked && isIp(linked) && (trim(addrInput.value) === '' || trim(addrInput.value) === linked)) {
                        addrInput.value = linked;
                        lastAddr = null;
                        paintFqdn(); refreshUI();
                        checkAddress();
                        return;
                    }
                }
                else if (r.status === 404) { fqdnState = 'missing'; fqdnCount = 0; fqdnRecord = null; }
                else if (r.status === 409) { fqdnState = 'ambiguous'; fqdnCount = (r.body && r.body.count) || '>1'; fqdnRecord = null; }
                else { fqdnState = 'error'; fqdnCount = 0; fqdnRecord = null; }
                paintFqdn(); refreshUI();
            }).catch(function () {
                if (norm(fqdnInput.value) !== v) return;
                fqdnState = 'error'; fqdnCount = 0; fqdnRecord = null;
                paintFqdn(); refreshUI();
            });
        }

        function fieldValue(obj) {
            if (!obj || typeof obj !== 'object') return '';
            var v = obj.value;
            return (v === undefined || v === null) ? '' : String(v).trim();
        }

        function fieldShown(obj) {
            if (!obj || typeof obj !== 'object') return 'missing';
            var l = obj.label, v = obj.value;
            l = (l === undefined || l === null) ? '' : String(l).trim();
            v = (v === undefined || v === null) ? '' : String(v).trim();
            if (!l && !v) return 'missing';
            return l || v;
        }

        // Listeners bound to a found VIP address, in the same row shape
        // action=load returns. The FHRP group the IP is assigned to is
        // adopted too — a DNS/name mismatch never hides these rows.
        function fillFromAddress(body) {
            redirectKnown = (body.redirects || []).length > 0;
            var rows = (body.listeners || []).filter(function (l) { return !l.redirect; });
            if (!rows.length) return;
            listenersBox.textContent = '';
            rows.forEach(function (l) {
                addListenerRow({
                    service_id: l.service_id,
                    port: l.port,
                    listener_protocol: l.listener_protocol,
                    target_protocol: l.target_protocol,
                    node_port: l.node_port,
                    persistence: l.persistence,
                    lb_method: l.lb_method,
                    members: (l.members || []).map(function (m) {
                        return { address: addrBare(m.address) || trim(m.address) };
                    })
                });
            });
        }

        // One address on several load balancers: the copies normally share the
        // listener set, so the tree is drawn once. A port/node-port mismatch is
        // noted, never used to hide the first copy.
        function copiesDiffer(copies) {
            if (!copies || copies.length < 2) return false;

            function sig(copy) {
                return (copy.listeners || []).map(function (l) {
                    return String(l.port) + '/' +
                        String(l.node_port === null || l.node_port === undefined ? '' : l.node_port);
                }).sort().join(',');
            }

            var first = sig(copies[0]);
            for (var i = 1; i < copies.length; i++) {
                if (sig(copies[i]) !== first) return true;
            }

            return false;
        }

        // An address is looked up unscoped so every load balancer that holds it
        // comes back as a copy; a 409 (a mixed assigned/unassigned match) is
        // narrowed by the one group the operator checked.
        function fetchAddress(v, fhrpId) {
            var qs = 'action=address&address=' + encodeURIComponent(v);
            if (fhrpId) qs += '&fhrp_group=' + encodeURIComponent(fhrpId);
            return apiCall('GET', qs);
        }

        function checkAddress() {
            var v = addrBare(addrInput.value);
            if (!v || !isIp(v)) {
                addrState = 'idle'; lastAddr = null; addrDetail = ''; addrGroup = null; addrErr = ''; addrRoleUnset = false;
                addrCount = 0; filledAddr = null;
                addrCopies = null; addrCopiesDiffer = false;
                // Other prefix lengths than /32 are a hard error, not idle.
                if (v === '' && trim(addrInput.value).indexOf('/') !== -1) {
                    addrState = 'mismatch';
                    addrDetail = 'address must be bare or with /32';
                }
                paintAddr(); refreshUI();
                return;
            }
            if (v === lastAddr && addrState !== 'checking' && addrState !== 'error') return;
            lastAddr = v;
            addrState = 'checking'; redirectKnown = false; paintAddr();

            fetchAddress(v).then(function (r) {
                if (r.status !== 409) return r;
                var only = checkedGroups();
                return only.length === 1 ? fetchAddress(v, only[0].id) : r;
            }).then(function (r) {
                if (addrBare(addrInput.value) !== v) return;
                addrCopies = null; addrCopiesDiffer = false;
                if (r.status === 200) {
                    addrErr = ''; addrDetail = '';

                    // The same address exists on several load balancers: draw
                    // every one of them; only the listener tree is shared.
                    var copies = (r.body && r.body.copies && r.body.copies.length)
                        ? r.body.copies
                        : null;

                    if (copies) {
                        var firstCopy = copies[0] || {};

                        addrCopies = copies;
                        addrCopiesDiffer = copiesDiffer(copies);
                        addrGroup = null;
                        addrState = 'found';
                        addrRoleUnset = false;
                        redirectKnown = (firstCopy.redirects || []).length > 0;
                        addrCount = (firstCopy.listeners || []).filter(function (l) { return !l.redirect; }).length;

                        if (!norm(fqdnInput.value) && trim(firstCopy.dns_name)) {
                            fqdnInput.value = trim(firstCopy.dns_name);
                            lastFqdn = null;
                            checkFqdn();
                        }

                        // Check exactly the groups the address came back on;
                        // the operator can check or uncheck more before save.
                        // After a save the operator's own set is kept.
                        if (!keepGroupChecks) {
                            checkOnlyGroups(copies.map(function (c) {
                                return { id: c.group_id, name: c.group_name || ('group ' + c.group_id) };
                            }));
                        }
                        paintGroup();

                        // The form shows the first copy's listeners; the save
                        // still writes one body per checked group.
                        if (filledAddr !== v) {
                            fillFromAddress(firstCopy);
                            filledAddr = v;
                        }

                        paintAddr();
                        try { refreshUI(); } catch (e) { setMsg(String(e && e.message || e), 'danger'); }
                        return;
                    }

                    addrGroup = (r.body && r.body.group) || null;
                    // Every successful check restores the redirect existence,
                    // outside the row-fill guard, or a re-check after Save
                    // drops the :80 branch.
                    redirectKnown = (r.body && r.body.redirects || []).length > 0;

                    var role = fieldValue(r.body && r.body.role);
                    addrRoleUnset = (role === '');

                    // The IP's own DNS name fills the CN field only when the
                    // operator left it blank; a mismatch never hides the
                    // listener rows below.
                    if (!norm(fqdnInput.value) && trim(r.body && r.body.dns_name)) {
                        fqdnInput.value = trim(r.body.dns_name);
                        lastFqdn = null;
                        checkFqdn();
                    }

                    if (role !== '' && role.toLowerCase() !== 'vip') {
                        addrState = 'mismatch';
                        addrDetail = 'found, role ' + fieldShown(r.body && r.body.role) +
                            ', status ' + fieldShown(r.body && r.body.status) + ' \u2014 needs role VIP';
                        addrCount = 0; filledAddr = null;
                    } else {
                        // The address knows its load balancer; adopt it when
                        // the operator has checked none yet.
                        if (addrGroup && addrGroup.id && !checkedGroups().length) {
                            checkOnlyGroups([{
                                id: addrGroup.id,
                                name: addrGroup.name || ('group ' + addrGroup.id)
                            }]);
                            paintGroup();
                        }

                        var sel = checkedGroups();
                        var onGroup = false;
                        sel.forEach(function (g) { if (addrGroup && g.id === addrGroup.id) onGroup = true; });

                        if (addrGroup && addrGroup.id && !onGroup) {
                            addrState = 'mismatch';
                            addrDetail = 'assigned to ' + (addrGroup.name || ('group ' + addrGroup.id)) +
                                ' \u2014 check that load balancer';
                            addrCount = 0; filledAddr = null;
                        } else {
                            var body = r.body || {};
                            addrState = 'found';
                            addrCount = (body.listeners || []).filter(function (l) { return !l.redirect; }).length;
                            // Rows already filled for this address are kept:
                            // a second lookup on the same address must not
                            // wipe unsaved edits.
                            if (filledAddr !== v) {
                                fillFromAddress(body);
                                filledAddr = v;
                            }
                        }
                    }
                }
                else if (r.status === 404) { addrState = 'missing'; addrCount = 0; }
                else if (r.status === 409) {
                    addrState = 'ambiguous';
                    addrCount = parseInt((r.body && r.body.count) || 0, 10) || 0;
                }
                else { addrState = 'error'; addrErr = errText(r) || ('HTTP ' + r.status); }
                paintAddr();
                try { refreshUI(); } catch (e) { setMsg(String(e && e.message || e), 'danger'); }
            }).catch(function (e) {
                if (trim(addrInput.value) !== v) return;
                addrState = 'error'; addrErr = (e && e.message) ? e.message : 'lookup failed';
                paintAddr(); refreshUI();
            });
        }

        // A pool member is any NetBox IP address; no role gate.
        function checkMemberAddress(row, ok) {
            var a = row.querySelector('.m-addr');
            var v = memberBare(a ? a.value : '');
            if (!v) { ok.checked = false; refreshUI(); return; }
            apiCall('GET', 'action=address&address=' + encodeURIComponent(v)).then(function (r) {
                if (memberBare(a.value) !== v) return;
                ok.checked = (r.status === 200);
                refreshUI();
            }).catch(function () {
                if (memberBare(a.value) !== v) return;
                ok.checked = false;
                refreshUI();
            });
        }

        var memberRecheckTimer = null;
        function recheckMembers() {
            window.clearTimeout(memberRecheckTimer);
            memberRecheckTimer = window.setTimeout(function () {
                Array.prototype.forEach.call(listenersBox.querySelectorAll('.m-row'), function (row) {
                    var ok = row.querySelector('.lookup-check');
                    var a = row.querySelector('.m-addr');
                    if (ok && a && trim(a.value)) checkMemberAddress(row, ok);
                });
            }, 400);
        }

        function paintFqdn() {
            fqdnOk.checked = (fqdnState === 'found');
            var cls = 'check-line', txt = '';
            if (fqdnState === 'checking') { cls += ' miss'; txt = 'checking\u2026'; }
            else if (fqdnState === 'found') {
                cls += ' ok';
                txt = fqdnRecord ? ('found \u00b7 certificate record ' + fqdnRecord) : 'found';
            }
            else if (fqdnState === 'missing') { cls += ' miss'; txt = 'not found \u2014 an https listener needs this record'; }
            else if (fqdnState === 'ambiguous') { cls += ' amb'; txt = 'ambiguous (' + fqdnCount + ' records)'; }
            else if (fqdnState === 'error') { cls += ' err'; txt = 'lookup failed'; }
            fqdnLine.className = cls;
            fqdnLine.textContent = txt || '\u00a0';
            Array.prototype.forEach.call(document.querySelectorAll('.listener-box'), function (box) {
                if (typeof box._paintCert === 'function') box._paintCert();
            });
        }

        function paintAddr() {
            addrOk.checked = (addrState === 'found');
            var cls = 'check-line', txt = '';
            if (addrState === 'checking') { cls += ' miss'; txt = 'checking\u2026'; }
            else if (addrState === 'found') {
                cls += ' ok';
                var bits = [];
                if (addrCopies && addrCopies.length) bits.push(addrCopies.length + ' load balancers');
                if (addrRoleUnset) bits.push('role will be set to VIP on save');
                if (addrCount) bits.push(addrCount + ' listener(s) on this address');
                txt = bits.length ? 'found \u00b7 ' + bits.join(' \u00b7 ') : 'found';
            }
            else if (addrState === 'mismatch') { cls += ' amb'; txt = addrDetail || 'found, but not a usable VIP'; }
            else if (addrState === 'missing') { cls += ' miss'; txt = 'not found'; }
            else if (addrState === 'ambiguous') {
                cls += ' amb';
                // A mixed match (e.g. one assigned, one unassigned) cannot be
                // drawn as copies: scoping to a single group settles it.
                txt = 'ambiguous' + (addrCount > 1 ? ' (' + addrCount + ' IPs)' : '') +
                    ' \u2014 check one load balancer to narrow it';
            }
            else if (addrState === 'error') { cls += ' err'; txt = addrErr || 'lookup failed'; }
            addrLine.className = cls;
            addrLine.textContent = txt || '\u00a0';
        }

        function isPort(s) {
            return /^\d+$/.test(s) && +s >= 1 && +s <= 65535;
        }

        function isIp(s) {
            var m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(s);
            if (m) return +m[1] <= 255 && +m[2] <= 255 && +m[3] <= 255 && +m[4] <= 255;
            if (s.indexOf(':') !== -1) return /^[0-9A-Fa-f:.]{2,45}$/.test(s); // loose IPv6
            return false;
        }

        function currentShape() {
            var errs = [];
            var rows = [];

            Array.prototype.forEach.call(listenersBox.querySelectorAll('.listener-box'), function (box, i) {
                var n = i + 1;
                var port = trim(box.querySelector('.l-port').value);
                var lproto = box.querySelector('.l-lproto').value;
                var tproto = box.querySelector('.l-tproto').value;
                var nodePort = trim(box.querySelector('.l-node').value);
                var pers = box.querySelector('.l-pers').value;
                var lb = box.querySelector('.l-lb').value;
                var serviceId = box.getAttribute('data-service-id');
                var members = [];

                Array.prototype.forEach.call(box.querySelectorAll('.m-row'), function (row, j) {
                    var a = row.querySelector('.m-addr');
                    var raw = trim(a ? a.value : '');
                    var a2 = memberBare(raw);
                    if (!raw) return;
                    if (!isIp(a2)) errs.push('listener ' + n + ': member ' + (j + 1) + ' address must be an IP address');
                    var okBox = row.querySelector('.lookup-check');
                    if (!okBox || !okBox.checked) errs.push('listener ' + n + ': member ' + (j + 1) + ' address is not in NetBox');
                    members.push({ address: a2 });
                });

                if (!isPort(port)) errs.push('listener ' + n + ': port must be an integer 1-65535');
                if (!nodePort && members.length) errs.push('listener ' + n + ': node port is required when the listener has pool members');
                else if (nodePort && !isPort(nodePort)) errs.push('listener ' + n + ': node port must be an integer 1-65535');
                if (lproto === 'https' && fqdnState !== 'found') {
                    errs.push('listener ' + n + ': an https listener needs the VIP DNS record (listener certificate)');
                }

                rows.push({
                    service_id: serviceId ? parseInt(serviceId, 10) : null,
                    port: port,
                    listener_protocol: lproto,
                    target_protocol: tproto,
                    node_port: nodePort ? parseInt(nodePort, 10) : null,
                    persistence: pers,
                    lb_method: lb,
                    members: members
                });
            });

            return { errs: errs, rows: rows };
        }

        // The copy this group's address came back as, if the lookup returned
        // copies at all.
        function copyFor(groupId) {
            if (!addrCopies) return null;
            for (var i = 0; i < addrCopies.length; i++) {
                if (String(addrCopies[i].group_id) === String(groupId)) return addrCopies[i];
            }
            return null;
        }

        // The form rows were filled from the first copy, so a row's service id
        // belongs to that copy's group. Each group's body takes its own service
        // id for the same port, or none (create) when that group has no such
        // listener yet - a body never names another group's service.
        function serviceIdOn(groupId, port) {
            var copy = copyFor(groupId);
            if (!copy) return null;
            var id = null;
            (copy.listeners || []).forEach(function (l) {
                if (l.redirect) return;
                if (String(l.port) === String(port) && l.service_id) id = l.service_id;
            });
            return id;
        }

        function buildObject() {
            var shape = currentShape();
            var errs = shape.errs.slice();
            var groups = checkedGroups();
            var addr = addrBare(addrInput.value);
            var dns = norm(fqdnInput.value);

            if (!groups.length) errs.push('pick a load balancer');
            if (!addr) errs.push(trim(addrInput.value).indexOf('/') !== -1
                ? 'VIP address must be bare or with /32'
                : 'VIP address is required');
            else if (!isIp(addr)) errs.push('VIP address must be an IP address');
            else if (addrState !== 'found') errs.push('VIP address is not a usable VIP in NetBox');

            if (!shape.rows.length) errs.push('at least one listener is required');

            if (errs.length) return { errs: errs, builds: [] };

            return {
                errs: [],
                // One body per checked group: the same listeners, but each
                // body names its own group and that group's IP scopes the write.
                builds: groups.map(function (group) {
                    return {
                        group: group,
                        body: {
                            vip: {
                                fhrp_group: group.id,
                                dns_name: dns,
                                address: addr,
                                listeners: shape.rows.map(function (row) {
                                    var out = {
                                        port: row.port,
                                        listener_protocol: row.listener_protocol,
                                        target_protocol: row.target_protocol,
                                        node_port: row.node_port,
                                        persistence: row.persistence,
                                        lb_method: row.lb_method,
                                        members: row.members
                                    };
                                    var sid = addrCopies ? serviceIdOn(group.id, row.port) : row.service_id;
                                    if (sid) out.service_id = sid;
                                    return out;
                                })
                            }
                        }
                    };
                })
            };
        }

        function setBadge(text, cls) {
            badge.textContent = text;
            badge.className = 'badge' + (cls ? ' ' + cls : '');
        }

        function setMsg(text, kind) {
            var t = String(text || '');
            actionMsg.textContent = t;
            actionMsg.className = 'action-msg' + (kind ? ' ' + kind : '');
            actionMsg.hidden = !t;
        }

        function refreshUI() {
            var res = buildObject();

            if (res.errs.length) {
                formMsg.textContent = '';
                res.errs.slice(0, 6).forEach(function (e) {
                    formMsg.appendChild(el('div', '', '\u2022 ' + e));
                });
                formMsg.hidden = false;
            } else {
                formMsg.textContent = '';
                formMsg.hidden = true;
            }

            var ok = res.errs.length === 0;

            submitBtn.disabled = busyFlag || !ok;
                                    drawDiagram();
        }

        // The pairs that share this address: the checked groups that are one of
        // the copies, or the group that owns the single address body. With
        // nothing verified the checked set stands as the pairs being written.
        function headGroups(groups) {
            if (addrCopies) {
                var withCopy = [];
                groups.forEach(function (g) { if (copyFor(g.id)) withCopy.push(g); });
                return withCopy.length ? withCopy : groups;
            }
            if (addrGroup && addrGroup.id) {
                var owns = [];
                groups.forEach(function (g) { if (g.id === addrGroup.id) owns.push(g); });
                return owns.length ? owns : groups;
            }
            return groups;
        }

        function drawDiagram() {
            var shape = currentShape();
            var addr = addrBare(addrInput.value);
            var dns = norm(fqdnInput.value);
            var groups = checkedGroups();
            var pairs = headGroups(groups);

            if (!addr || !isIp(addr)) {
                if (!diagram.childElementCount) {
                    diagram.textContent = '';
                    diagram.appendChild(el('div', 'dg-empty', 'fill the form \u2014 the diagram draws here'));
                }
                return;
            }

            diagram.textContent = '';
            var root = el('div', 'dg');
            var head = el('div', 'dg-limits');

            if (pairs.length >= 2) {
                // More than one pair: draw the address once with the DNS name
                // under it and one chip per load balancer, then the single
                // listener tree below, so N pairs never read as N copies.
                var pair = el('div', 'dg-node dg-lb dg-head');
                pair.appendChild(el('div', 'dg-head-addr', addr));
                if (dns) pair.appendChild(el('div', 'dg-addr', dns));
                head.appendChild(pair);

                var chips = el('div', 'dg-chips');
                pairs.forEach(function (g) {
                    chips.appendChild(el('span', 'chip', g.name));
                });
                head.appendChild(chips);

                if (addrCopiesDiffer) head.appendChild(el('div', 'dg-line', 'listeners differ'));
            } else {
                // One pair keeps the single head line: group -> dns (address).
                var only = pairs.length ? pairs[0] : (groups.length ? groups[0] : null);
                var copy = only ? copyFor(only.id) : null;
                var name = only ? only.name
                    : (addrCopies && addrCopies[0]
                        ? (addrCopies[0].group_name || ('group ' + addrCopies[0].group_id))
                        : '(no load balancer)');
                var headDns = copy ? (norm(copy.dns_name) || dns) : dns;
                var labelText = name + (headDns ? ' -> ' + headDns : '') + ' (' + addr + ')';
                var headNode = el('div', 'dg-node dg-lb' + (only ? '' : ' dg-none'), labelText);
                if (addrState !== 'found') headNode.appendChild(el('span', 'chip', 'not verified'));
                head.appendChild(headNode);
            }
            root.appendChild(head);

            var branch = el('div', 'dg-branch');
            var lists = el('div', 'dg-lists');

            // A tcp/80 http pool with no members is the save-side redirect, drawn as a branch.
            function isRedirectRow(row) {
                return row.port === '80' && row.listener_protocol === 'http' && !row.members.length;
            }
            var listeners = shape.rows.filter(function (row) { return !isRedirectRow(row); });
            listeners.sort(function (a, b) {
                return (isPort(a.port) ? +a.port : Infinity) - (isPort(b.port) ? +b.port : Infinity);
            });

            if (!listeners.length) {
                lists.appendChild(el('div', 'dg-node dg-none', '(no listeners)'));
            }

            listeners.forEach(function (row) {
                var lw = el('div', 'dg-l');
                var node = el('div', 'dg-node dg-c-row');
                node.appendChild(el('span', 'dg-strong', 'Listener ' +
                    row.listener_protocol.toUpperCase() + '/' +
                    (isPort(row.port) ? row.port : '?')));
                if (row.listener_protocol === 'https') node.appendChild(el('span', 'chip chip-shared', 'cert'));
                lw.appendChild(node);

                var lineParts = [];
                if (row.target_protocol === 'https') lineParts.push('TLS');
                if (row.persistence) lineParts.push(row.persistence);
                if (row.lb_method) lineParts.push(row.lb_method);
                lw.appendChild(el('div', 'dg-line', lineParts.join(' \u00b7 ')));

                if (row.members.length) {
                    var mems = el('div', 'dg-mems');
                    row.members.forEach(function (m) {
                        mems.appendChild(el('div', 'dg-mem', m.address + ':' +
                            (row.node_port ? row.node_port : '\u2014')));
                    });
                    mems.appendChild(el('div', 'dg-line', row.members.length + ' member' +
                        (row.members.length === 1 ? '' : 's')));
                    lw.appendChild(mems);
                } else {
                    lw.appendChild(el('div', 'dg-line', '(no members)'));
                }

                lists.appendChild(lw);
            });

            if (redirectKnown || shape.rows.some(isRedirectRow)) {
                var rw = el('div', 'dg-redirw');
                rw.appendChild(el('div', 'dg-node dg-redir', 'Redirect 80 to 443'));
                lists.appendChild(rw);
            }

            branch.appendChild(lists);
            root.appendChild(branch);
            diagram.appendChild(root);
        }

        function addMemberRow(list, m) {
            var row = el('div', 'm-row');
            var ok = el('input', 'lookup-check');
            ok.type = 'checkbox';
            ok.disabled = true;
            var a = el('input', 'form-control m-addr');
            a.type = 'text';
            a.placeholder = 'member IP';
            a.autocomplete = 'off';
            a.spellcheck = false;
            a.value = (m && m.address) ? memberBare(m.address) : '';
            var del = el('button', 'btn m-del', '\u00d7');
            del.type = 'button';
            del.title = 'remove member';
            row.appendChild(ok); row.appendChild(a); row.appendChild(del);
            list.appendChild(row);

            var mTimer = null;
            a.addEventListener('input', function () {
                window.clearTimeout(mTimer);
                mTimer = window.setTimeout(function () { checkMemberAddress(row, ok); }, 400);
            });
            if (trim(a.value)) checkMemberAddress(row, ok);
        }

        function addListenerRow(data) {
            data = data || {};
            var box = el('div', 'listener-box');
            if (data.service_id) box.setAttribute('data-service-id', String(data.service_id));

            var r1 = el('div', 'l-row');

            var portField = el('div', 'l-field l-w-port');
            portField.appendChild(el('span', 'l-lab', 'port'));
            var port = el('input', 'form-control l-port');
            port.type = 'number'; port.min = '1'; port.max = '65535';
            port.placeholder = '443';
            port.value = (data.port !== undefined && data.port !== null) ? String(data.port) : '';
            portField.appendChild(port);
            r1.appendChild(portField);

            var lprotoField = el('div', 'l-field l-w-proto');
            lprotoField.appendChild(el('span', 'l-lab', 'listener'));
            var lproto = el('select', 'form-control l-lproto');
            LISTENER_PROTOCOLS.forEach(function (v) {
                var o = el('option', '', v); o.value = v; lproto.appendChild(o);
            });
            lproto.value = data.listener_protocol || 'https';
            lprotoField.appendChild(lproto);
            r1.appendChild(lprotoField);

            var tprotoField = el('div', 'l-field l-w-proto');
            tprotoField.appendChild(el('span', 'l-lab', 'target'));
            var tproto = el('select', 'form-control l-tproto');
            TARGET_PROTOCOLS.forEach(function (v) {
                var o = el('option', '', v); o.value = v; tproto.appendChild(o);
            });
            tproto.value = data.target_protocol || 'http';
            tprotoField.appendChild(tproto);
            r1.appendChild(tprotoField);

            var nodeField = el('div', 'l-field l-w-node');
            nodeField.appendChild(el('span', 'l-lab', 'node port'));
            var node = el('input', 'form-control l-node');
            node.type = 'number'; node.min = '1'; node.max = '65535';
            node.placeholder = '8080';
            node.value = (data.node_port !== undefined && data.node_port !== null) ? String(data.node_port) : '';
            nodeField.appendChild(node);
            r1.appendChild(nodeField);
            box.appendChild(r1);

            var r2 = el('div', 'l-row');

            var persField = el('div', 'l-field l-w-pers');
            persField.appendChild(el('span', 'l-lab', 'persistence'));
            var pers = el('select', 'form-control l-pers');
            PERSISTENCE.forEach(function (pair) {
                var o = el('option', '', pair[1]); o.value = pair[0]; pers.appendChild(o);
            });
            pers.value = data.persistence;
            if (!pers.value) pers.value = 'source-ip';
            persField.appendChild(pers);
            r2.appendChild(persField);

            var lbField = el('div', 'l-field l-w-lb');
            lbField.appendChild(el('span', 'l-lab', 'load balancing'));
            var lb = el('select', 'form-control l-lb');
            LB_METHODS.forEach(function (pair) {
                var o = el('option', '', pair[1]); o.value = pair[0]; lb.appendChild(o);
            });
            lb.value = data.lb_method || 'round-robin';
            lbField.appendChild(lb);
            r2.appendChild(lbField);

            var cert = el('span', 'l-cert', '');
            var paintCert = function () {
                if (lproto.value !== 'https') {
                    cert.textContent = '';
                    cert.className = 'l-cert';
                } else if (fqdnRecord) {
                    cert.textContent = 'cert ' + (norm(fqdnInput.value) || 'record') + ' #' + fqdnRecord;
                    cert.className = 'l-cert ok';
                } else if (norm(fqdnInput.value)) {
                    cert.textContent = 'cert needs a DNS record';
                    cert.className = 'l-cert bad';
                } else {
                    cert.textContent = 'cert from the VIP DNS record';
                    cert.className = 'l-cert';
                }
            };
            box._paintCert = paintCert;
            lproto.addEventListener('change', paintCert);
            fqdnInput.addEventListener('input', paintCert);
            paintCert();
            r2.appendChild(cert);

            var del = el('button', 'btn l-del', 'remove');
            del.type = 'button';
            r2.appendChild(del);
            box.appendChild(r2);

            var mem = el('div', 'l-members');
            var mhead = el('div', 'l-members-head');
            mhead.appendChild(el('span', 'l-lab', 'pool members'));
            var madd = el('button', 'btn m-add', '+ member');
            madd.type = 'button';
            mhead.appendChild(madd);
            mem.appendChild(mhead);
            var mlist = el('div', 'm-list');
            mem.appendChild(mlist);
            box.appendChild(mem);

            if (data.members) {
                data.members.forEach(function (m) { addMemberRow(mlist, m); });
            }

            listenersBox.appendChild(box);
        }

        function resetRows() {
            listenersBox.textContent = '';
            addListenerRow({});
        }

        function fillFromPayload(vip) {
            vip = vip || {};

            if (vip.fhrp_group) checkOnlyGroups([{ id: vip.fhrp_group, name: '' }]);
            fqdnInput.value = vip.dns_name || '';
            addrInput.value = vip.address || '';
            listenersBox.textContent = '';

            (vip.listeners || []).forEach(function (l) {
                addListenerRow({
                    service_id: l.service_id,
                    port: l.port,
                    listener_protocol: l.listener_protocol,
                    target_protocol: l.target_protocol,
                    node_port: l.node_port,
                    persistence: l.persistence,
                    lb_method: l.lb_method,
                    members: (l.members || []).map(function (m) {
                        return { address: typeof m === 'string' ? m : m.address };
                    })
                });
            });

            if (!listenersBox.childElementCount) addListenerRow({});
        }

        // Validate every group before writing any of them, then write them one
        // at a time so a rejected group never leaves a half-saved VIP.
        function saveEach(builds, i, saved) {
            if (i >= builds.length) return Promise.resolve(saved);

            var b = builds[i];

            return apiCall('POST', 'action=save', b.body).then(function (s) {
                if (s.status !== 200) {
                    var done = saved.map(function (x) { return x.group; }).join(', ');
                    setMsg('save failed on ' + b.group.name + ' (validate passed)'
                        + (done ? '; already saved: ' + done : '; nothing saved')
                        + ': ' + errText(s), 'danger');
                    return null;
                }
                saved.push({ group: b.group.name, body: s.body || {} });
                return saveEach(builds, i + 1, saved);
            });
        }

        function doSave() {
            if (busyFlag) return;
            var res = buildObject();
            if (!res.builds.length) {
                setMsg('cannot save yet: ' + (res.errs[0] || 'form incomplete'), 'danger');
                return;
            }

            busy(true, 'Saving');

            var checks = res.builds.map(function (b) {
                return apiCall('POST', 'action=validate', b.body);
            });

            Promise.all(checks).then(function (vs) {
                for (var i = 0; i < vs.length; i++) {
                    if (vs[i].status !== 200) {
                        busy(false);
                        setMsg('validate rejected ' + res.builds[i].group.name
                            + ' (nothing saved): ' + errText(vs[i]), 'danger');
                        return null;
                    }
                }
                return saveEach(res.builds, 0, []);
            }).then(function (saved) {
                if (saved === null) return;

                // Tag the rows with one group's service ids; the next build
                // re-derives each group's own ids from the address copies.
                var first = saved.length ? (saved[0].body || {}) : {};
                (first.listeners || []).forEach(function (l) {
                    Array.prototype.forEach.call(listenersBox.querySelectorAll('.listener-box'), function (box) {
                        if (box.getAttribute('data-service-id')) return;
                        var port = trim(box.querySelector('.l-port').value);
                        if (String(l.name || '').indexOf('_' + port + '_vs') !== -1) {
                            box.setAttribute('data-service-id', String(l.service_id));
                        }
                    });
                });

                var bits = saved.map(function (d) {
                    var b = d.body, parts = [];
                    if (b.created && b.created.length) parts.push('created ' + b.created.join(', '));
                    if (b.updated && b.updated.length) parts.push('updated ' + b.updated.join(', '));
                    if (b.redirect && b.redirect.length) { redirectKnown = true; parts.push('tcp/80 redirect ' + b.redirect.join(', ')); }
                    return d.group + (parts.length ? ': ' + parts.join(' \u00b7 ') : ': no changes');
                });

                busy(false);
                setMsg('saved \u2014 ' + (bits.join(' \u00b7 ') || 'no changes'), 'ok');
                lastFqdn = null; lastAddr = null;
                keepGroupChecks = true;
                checkFqdn(); checkAddress();
                refreshUI();
            }).catch(function (e) {
                busy(false);
                setMsg('save failed: ' + (e && e.message ? e.message : 'network error'), 'danger');
            });
        }

        function doDeleteService(serviceId, box) {
            busy(true, 'Deleting');
            apiCall('POST', 'action=delete', { service_id: serviceId }).then(function (r) {
                busy(false);
                if (r.status !== 200) {
                    setMsg('delete failed: ' + errText(r), 'danger');
                    return;
                }
                var ids = (r.body && r.body.deleted) || [];
                if (box) box.remove();
                setMsg('deleted service(s) ' + (ids.join(', ') || '(none)'), 'ok');
                refreshUI();
            }).catch(function (e) {
                busy(false);
                setMsg('delete failed: ' + (e && e.message ? e.message : 'network error'), 'danger');
            });
        }

        
        function busy(flag, label) {
            busyFlag = flag;
            if (flag) setBadge(label || 'Running', 'b-warn');
            else setBadge('Idle', '');
            refreshUI();
        }

        function doClear() {
            fqdnInput.value = '';
            addrInput.value = '';
            setCheckedGroups([]);
            resetRows();
            fqdnState = 'idle'; fqdnCount = 0; fqdnRecord = null; lastFqdn = null;
            addrState = 'idle'; lastAddr = null; addrDetail = ''; addrGroup = null; addrErr = ''; addrRoleUnset = false;
            fqdnOk.checked = false; addrOk.checked = false;
            addrCount = 0; filledAddr = null;
            addrCopies = null; addrCopiesDiffer = false;
            redirectKnown = false;
            keepGroupChecks = false;
            paintFqdn(); paintAddr(); paintGroup();
            setMsg('', 'muted');
            setBadge('Idle', '');
            refreshUI();
        }

        var formPane = $('form-pane');

        var tokenTimer = null;
        tokenInput.addEventListener('input', function () {
            saveTok();
            window.clearTimeout(tokenTimer);
            tokenTimer = window.setTimeout(function () {
                groupsFor = null;
                groupsState = 'idle';
                loadGroups();
            }, 450);
        });
        tokenInput.addEventListener('change', saveTok);

        formPane.addEventListener('input', function (e) {
            if (e.target === fqdnInput) { scheduleFqdn(); }
            if (e.target === addrInput) {
                // A new address re-decides which groups the copies check.
                keepGroupChecks = false;
                scheduleAddr();
            }
            refreshUI();
        });

        formPane.addEventListener('change', function (e) {
            // Checking a group is a write target, not a new address lookup:
            // the checked set is the operator's until the address changes.
            if (e.target && e.target.classList && e.target.classList.contains('group-box')) {
                keepGroupChecks = true;
                paintGroup();
                // A mixed 409 or another group's assignment can be settled by
                // the check itself, so only those states re-run the lookup.
                if (addrState === 'ambiguous' || addrState === 'mismatch') {
                    lastAddr = null;
                    checkAddress();
                }
            }
            refreshUI();
        });

        formPane.addEventListener('click', function (e) {
            var t = e.target;
            if (!(t instanceof Element)) return;

            if (t.classList.contains('l-del')) {
                var box = t.closest('.listener-box');
                if (!box) return;
                var sid = box.getAttribute('data-service-id');
                if (sid) {
                    if (!window.confirm('Delete the saved listener service ' + sid + ' (and its tcp/80 redirect)?')) return;
                    doDeleteService(parseInt(sid, 10), box);
                    return;
                }
                box.remove();
                refreshUI();
            } else if (t.classList.contains('m-add')) {
                var wrap = t.closest('.l-members');
                if (wrap) addMemberRow(wrap.querySelector('.m-list'), {});
                refreshUI();
            } else if (t.classList.contains('m-del')) {
                var row = t.closest('.m-row');
                if (row) row.remove();
                refreshUI();
            }
        });

        listenerAdd.addEventListener('click', function () {
            addListenerRow({});
            refreshUI();
        });

                        submitBtn.addEventListener('click', doSave);
        clearBtn.addEventListener('click', doClear);

        resetRows();
        paintFqdn();
        paintAddr();
        paintGroup();
        setBadge('Idle', '');

        // A stored token restores the field and runs the same load-groups
        // path a typed token runs.
        try {
            var storedTok = window.localStorage.getItem(TOKEN_KEY);
            if (storedTok && trim(storedTok)) {
                tokenInput.value = trim(storedTok);
            }
        } catch (e) { /* storage unavailable */ }
        loadGroups();
        refreshUI();
    })();
    </script>
<?php nb_chrome_foot(); ?>
