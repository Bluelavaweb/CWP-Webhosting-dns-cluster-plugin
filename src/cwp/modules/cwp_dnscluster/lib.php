<?php
// DNS Cluster Connector - AJAX handlers. All privileged work happens in engine.php.
if (!isset($include_path) && !isset($ajax_file)) { echo "invalid access"; exit(); }
if (empty($_SESSION['logged']) || empty($_SESSION['token'])) { http_response_code(403); echo "admin login required"; exit(); }
if (defined('CWP_DNSCLUSTER_LIB')) { return; }
define('CWP_DNSCLUSTER_LIB', 1);
const CWP_DNSCLUSTER_CMD = ['/usr/local/cwp/php71/bin/php', '-d', 'disable_functions=', '-d', 'open_basedir=', '/usr/local/lib/cwp_dnscluster/engine.php'];

function cwp_dnscluster_json($v) { return json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); }
function cwp_dnscluster_csrf() { return hash_hmac('sha256', 'cwp_dnscluster_csrf', (string)$_SESSION['token']); }
function cwp_dnscluster_out($ok, $data, $http = 200)
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo cwp_dnscluster_json($ok ? ['ok' => true, 'data' => $data] : ['ok' => false, 'error' => $data]);
    exit();
}

// One quoted command line: proc_open() takes an array only since PHP 7.4, and CWP can ship 7.2.
function cwp_dnscluster_cmdline(array $cmd) { return 'exec ' . implode(' ', array_map('escapeshellarg', $cmd)); }
// Settings (with the token) go through stdin, never the process list.
function cwp_dnscluster_run(array $args, $stdin = '')
{
    $in = tmpfile(); $out = tmpfile(); $err = tmpfile();
    fwrite($in, $stdin);
    rewind($in);
    $p = @proc_open(cwp_dnscluster_cmdline(array_merge(CWP_DNSCLUSTER_CMD, $args)), [0 => $in, 1 => $out, 2 => $err], $pipes, '/', ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C']);
    if (!is_resource($p)) { cwp_dnscluster_out(false, 'Cannot start the engine. Run install.sh again.'); }
    $rc = proc_close($p);
    rewind($out); rewind($err);
    $data = json_decode((string)stream_get_contents($out), true);
    if ($rc !== 0 || !is_array($data)) { cwp_dnscluster_out(false, substr(trim((string)stream_get_contents($err)), 0, 500) ?: 'The engine failed'); }
    cwp_dnscluster_out(true, $data);
}
function cwp_dnscluster_background(array $args)
{
    $null = ['file', '/dev/null', 'r+'];
    $p = @proc_open(cwp_dnscluster_cmdline(array_merge(['setsid', '-f'], CWP_DNSCLUSTER_CMD, $args)), [0 => $null, 1 => $null, 2 => $null], $pipes, '/', ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C']);
    if (!is_resource($p) || proc_close($p) !== 0) { cwp_dnscluster_out(false, 'Cannot start the sync'); }
    cwp_dnscluster_out(true, ['started' => true]);
}

function cwp_dnscluster_dispatch($acc)
{
    if ($acc === 'status') { cwp_dnscluster_run(['status']); }
    if (!in_array($acc, ['save', 'check', 'push', 'pushall', 'dismiss', 'hooksinstall', 'hooksremove'], true)) { cwp_dnscluster_out(false, 'Unknown action', 404); }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { cwp_dnscluster_out(false, 'POST required', 405); }
    $csrf = $_POST['csrf'] ?? '';
    if (!is_string($csrf) || !hash_equals(cwp_dnscluster_csrf(), $csrf)) { cwp_dnscluster_out(false, 'Security token expired. Reload the page.', 403); }
    if ($acc === 'check') { cwp_dnscluster_run(['check']); }
    if ($acc === 'hooksinstall') { cwp_dnscluster_run(['hooks-install']); }
    if ($acc === 'hooksremove') { cwp_dnscluster_run(['hooks-remove']); }
    if ($acc === 'pushall') { cwp_dnscluster_background(['push-all']); }
    if ($acc === 'save') {
        $s = [];
        foreach (['url', 'token', 'format', 'ca_file', 'nameservers', 'exclude'] as $k) { $s[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : ''; }
        $s['enabled'] = ($_POST['enabled'] ?? '') === '1';
        cwp_dnscluster_run(['save'], (string)json_encode($s));
    }
    $zone = $_POST['zone'] ?? '';
    if (!is_string($zone) || !preg_match('/^[a-z0-9_][a-z0-9_.\/-]{1,252}$/D', $zone)) { cwp_dnscluster_out(false, 'Invalid zone'); }
    cwp_dnscluster_run([$acc, $zone]);
}
