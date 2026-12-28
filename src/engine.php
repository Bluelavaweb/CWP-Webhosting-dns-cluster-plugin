<?php
/**
 * DNS Cluster Connector - engine. Runs as root from cron and from the admin module.
 * Pushes the zones this server is master for to a WebHosting DNS Cluster ingress API.
 *
 *   engine.php sync              push new and changed zones (cron, every minute)
 *   engine.php push ZONE         push one zone now, even while automatic sync is off
 *   engine.php push-all          mark every zone for a fresh push, then sync
 *   engine.php status            JSON status (never contains the token)
 *   engine.php save              read settings as JSON on stdin
 *   engine.php check             test network and TLS only (the token is not sent)
 *   engine.php dismiss ZONE      forget a zone listed as removed
 *   engine.php hooks-install     install or repair the CWP action hooks
 *   engine.php hooks-remove      remove them (files that are not ours are never touched)
 *   engine.php hook EVENT        called by the hooks: wait briefly, then sync
 *
 * Compatible with PHP 7.2 and later.
 */
if (PHP_SAPI !== 'cli') { exit("cli only\n"); }
umask(0077);

define('CDC_CONF', getenv('CDC_CONF') ?: '/etc/cwp_dnscluster/config.json');
define('CDC_VAR', getenv('CDC_VAR') ?: '/var/lib/cwp_dnscluster');
define('CDC_LOG', getenv('CDC_LOG') ?: '/var/log/cwp_dnscluster.log');
const CDC_RE_ZONE = '/^(?=.{1,253}$)([a-z0-9_]([a-z0-9_\/-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])$/D';
const CDC_SKIP = ['localhost.localdomain', '1.0.0.127.in-addr.arpa', '0.in-addr.arpa', '127.in-addr.arpa', '255.in-addr.arpa',
    '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.ip6.arpa'];
define('CDC_ADMIN', getenv('CDC_ADMIN') ?: '/usr/local/cwpsrv/htdocs/resources/admin');
const CDC_PHP = '/usr/local/cwp/php71/bin/php'; // fixed path, so hooks survive CWP's PHP updates
const CDC_HOOK_MARK = 'cwp_dnscluster managed hook';
// CWP action hooks that can change DNS: https://wiki.centos-webpanel.com/action-hooks
const CDC_EVENTS = [
    'dns_new_zone_add' => 'DNS zone added',
    'dns_zone_remove' => 'DNS zone deleted',
    'dns_serial_update' => 'DNS zone serial updated',
    'dns_new_subdomain_add' => 'DNS records added for a subdomain',
    'dns_subdomain_remove' => 'DNS records removed for a subdomain',
    'account_new' => 'Account created',
    'account_remove' => 'Account deleted',
    'account_new_domain' => 'Addon domain added',
    'account_remove_domain' => 'Addon domain removed',
    'account_new_subdomain' => 'Subdomain added',
    'account_remove_subdomain' => 'Subdomain removed',
];
// The vendor documents two request formats; see README.
const CDC_PATHS = ['zonefile' => '/api/ingress/zones', 'records' => '/ingress/zone'];

class CdcError extends Exception {}

function cdc_log($msg)
{
    @file_put_contents(CDC_LOG, date('c') . ' ' . preg_replace('/[\x00-\x1f\x7f]+/', ' ', $msg) . "\n", FILE_APPEND | LOCK_EX);
}
function cdc_read($file, array $default)
{
    if (!is_file($file)) { return $default; }
    $d = json_decode((string)file_get_contents($file), true);
    if (!is_array($d)) { throw new CdcError("Cannot read $file: invalid JSON"); }
    return array_merge($default, $d);
}
function cdc_write($file, array $data)
{
    if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true)) { throw new CdcError('Cannot create ' . dirname($file)); }
    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new CdcError("Cannot write $file");
    }
}
function cdc_config()
{
    return cdc_read(CDC_CONF, ['enabled' => false, 'url' => '', 'token' => '', 'format' => 'auto', 'ca_file' => '', 'nameservers' => [], 'exclude' => []]);
}
function cdc_state()
{
    return cdc_read(CDC_VAR . '/state.json', ['zones' => [], 'removed' => [], 'format' => '', 'last_run' => 0, 'last_error' => '']);
}
function cdc_lock($wait)
{
    if (!is_dir(CDC_VAR)) { @mkdir(CDC_VAR, 0700, true); }
    $h = @fopen(CDC_VAR . '/lock', 'c');
    if (!$h) { throw new CdcError('Cannot open the lock file in ' . CDC_VAR . ' (is the engine running as root?)'); }
    $end = time() + $wait;
    while (!flock($h, LOCK_EX | LOCK_NB)) {
        if (time() >= $end) { return null; }
        usleep(200000);
    }
    return $h;
}

/** One quoted command line. proc_open() takes an argument array only since PHP 7.4, and CWP can ship 7.2. */
function cdc_cmdline(array $cmd) { return 'exec ' . implode(' ', array_map('escapeshellarg', $cmd)); }

/** Run a program with every argument quoted. Output goes to temp files so large zones cannot block a pipe. */
function cdc_exec(array $cmd)
{
    $o = tmpfile(); $e = tmpfile();
    $p = proc_open(cdc_cmdline($cmd), [0 => ['file', '/dev/null', 'r'], 1 => $o, 2 => $e], $pipes, '/',
        ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/sbin:/usr/local/bin', 'LANG' => 'C']);
    if (!is_resource($p)) { throw new CdcError('Cannot run ' . $cmd[0]); }
    $rc = proc_close($p);
    rewind($o); rewind($e);
    return [$rc, stream_get_contents($o), stream_get_contents($e)];
}

// ---------- zones on this server ----------

/** Master zones from BIND's own parsed configuration: [zone => file]. Throws instead of returning a partial list. */
function cdc_local_zones(array $exclude)
{
    list($rc, $conf) = cdc_exec(['named-checkconf', '-p']);
    if ($rc !== 0) { throw new CdcError('named-checkconf failed; fix /etc/named.conf first'); }
    $dir = preg_match('/^\s*directory\s+"([^"]+)"/m', $conf, $m) ? $m[1] : '/var/named';
    $zones = [];
    $pos = 0;
    while (preg_match('/^\s*zone\s+"([^"]+)"[^{;]*\{/m', $conf, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $start = $m[0][1] + strlen($m[0][0]);
        $len = strlen($conf);
        for ($i = $start, $depth = 1, $q = false; $i < $len && $depth > 0; $i++) {
            $c = $conf[$i];
            if ($q) { if ($c === '\\') { $i++; } elseif ($c === '"') { $q = false; } }
            elseif ($c === '"') { $q = true; }
            elseif ($c === '{') { $depth++; }
            elseif ($c === '}') { $depth--; }
        }
        $body = substr($conf, $start, $i - $start - 1);
        $pos = $i;
        $name = strtolower(rtrim($m[1][0], '.'));
        if (!preg_match('/(^|\s)type\s+(master|primary)\s*;/', $body) || !preg_match('/(^|\s)file\s+"([^"]+)"/', $body, $f)) { continue; }
        if (!preg_match(CDC_RE_ZONE, $name) || in_array($name, CDC_SKIP, true) || in_array($name, $exclude, true) || isset($zones[$name])) { continue; }
        $zones[$name] = $f[2][0] === '/' ? $f[2] : "$dir/{$f[2]}";
    }
    ksort($zones);
    return $zones;
}

/** Validate a zone with BIND and return its records, one [name, ttl, type, rdata] each, all names absolute. */
function cdc_parse_zone($zone, $file)
{
    list($rc, $out, $err) = cdc_exec(['named-compilezone', '-i', 'none', '-k', 'ignore', '-n', 'ignore', '-m', 'ignore',
        '-M', 'ignore', '-S', 'ignore', '-f', 'text', '-F', 'text', '-s', 'full', '-o', '-', $zone, $file]);
    if ($rc !== 0) { throw new CdcError('BIND rejects this zone file: ' . substr(trim($err ?: $out), 0, 250)); }
    $rr = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^(\S+)\s+(\d+)\s+IN\s+(\S+)\s+(.*\S)\s*$/', $line, $m)) {
            if (in_array($m[3], ['RRSIG', 'NSEC', 'NSEC3', 'NSEC3PARAM', 'DNSKEY'], true)) { continue; } // the cluster signs
            $rr[] = [strtolower($m[1]), (int)$m[2], $m[3], $m[4]];
        }
    }
    if (!$rr) { throw new CdcError('No records found in the zone file'); }
    return $rr;
}

/** Replace the NS set at the zone apex (and the SOA primary) with the cluster's name servers. */
function cdc_replace_ns(array $rr, $zone, array $ns)
{
    $apex = "$zone.";
    $ttl = 86400;
    $keep = [];
    foreach ($rr as $r) {
        if ($r[0] === $apex && $r[2] === 'NS') { $ttl = $r[1]; continue; }
        if ($r[2] === 'SOA') { $r[3] = preg_replace('/^\S+/', $ns[0] . '.', $r[3]); }
        $keep[] = $r;
    }
    foreach ($ns as $n) { $keep[] = [$apex, $ttl, 'NS', "$n."]; }
    return $keep;
}

function cdc_body($format, $zone, $raw, array $rr, array $ns, array $omit = [])
{
    if ($ns) { $rr = cdc_replace_ns($rr, $zone, $ns); }
    if ($omit) { $rr = array_values(array_filter($rr, function ($r) use ($omit) { return !isset($omit[$r[0]]); })); }
    if ($format === 'zonefile') {
        // CWP's own file goes out untouched unless it had to be rewritten or is not portable as is.
        if ($raw === null || $ns || $omit || preg_match('/^\s*\$INCLUDE/mi', $raw) || !preg_match('//u', $raw)) {
            $raw = "\$ORIGIN $zone.\n\$TTL " . $rr[0][1] . "\n";
            foreach ($rr as $r) { $raw .= "{$r[0]} {$r[1]} IN {$r[2]} {$r[3]}\n"; }
        }
        $body = ['panel' => 'cwp', 'zone' => $zone, 'payload' => $raw];
    } else {
        $list = [];
        foreach ($rr as $r) {
            if ($r[2] === 'SOA') { continue; } // managed by the cluster
            $name = $r[0] === "$zone." ? '@' : substr($r[0], 0, -strlen(".$zone."));
            $list[] = ['name' => $name, 'type' => $r[2], 'content' => $r[3], 'ttl' => $r[1]];
        }
        $body = ['panel' => 'cwp', 'zone' => $zone, 'records' => $list];
    }
    $json = json_encode($body, JSON_UNESCAPED_SLASHES);
    if ($json === false) { throw new CdcError('Cannot encode the zone as JSON'); }
    return $json;
}

// ---------- cluster API ----------

/** Returns [http code (0 = no connection), body, error, content type]. Redirects are not followed, so the token stays on this host. */
function cdc_http(array $cfg, $path, $json = null)
{
    $c = curl_init($cfg['url'] . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'cwp-dnscluster/1.3'];
    if ($cfg['ca_file'] !== '') { $o[CURLOPT_CAINFO] = $cfg['ca_file']; }
    if ($json !== null) {
        $o[CURLOPT_POST] = true;
        $o[CURLOPT_POSTFIELDS] = $json;
        $o[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $cfg['token'], 'Content-Type: application/json', 'Accept: application/json', 'Expect:'];
    }
    curl_setopt_array($c, $o);
    $body = curl_exec($c);
    return [(int)curl_getinfo($c, CURLINFO_HTTP_CODE), (string)$body, curl_error($c), (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE)];
}

/** Push one zone. Returns [ok, message, stop]: stop means other zones would fail the same way. $state['format'] remembers what works. */
/**
 * The same answer for $name in the other record type: a CNAME to a name in this zone becomes that name's addresses,
 * and addresses equal to the zone's own become a CNAME to the zone. Null when there is no equal form.
 */
function cdc_other_type(array $rr, $zone, $name)
{
    $at = function ($n) use ($rr) {
        $o = ['addr' => [], 'cname' => null, 'more' => false, 'ttl' => 300];
        foreach ($rr as $r) {
            if ($r[0] !== $n) { continue; }
            if ($r[2] === 'A' || $r[2] === 'AAAA') { $o['addr'][] = "$r[2] $r[3]"; $o['ttl'] = $r[1]; }
            elseif ($r[2] === 'CNAME') { $o['cname'] = strtolower($r[3]); $o['ttl'] = $r[1]; }
            else { $o['more'] = true; }
        }
        sort($o['addr']);
        return $o;
    };
    $me = $at($name);
    $apex = $at("$zone.");
    $put = [];
    if ($me['cname'] !== null) {
        $to = $at($me['cname']);
        if ($to['cname'] !== null) { $to = $at($to['cname']); }
        foreach ($to['addr'] as $a) { $put[] = array_merge([$name, $me['ttl']], explode(' ', $a, 2)); }
    } elseif ($me['addr'] && !$me['more'] && $me['addr'] === $apex['addr']) {
        $put[] = [$name, $me['ttl'], 'CNAME', "$zone."];
    }
    if (!$put) { return null; }
    $keep = [];
    foreach ($rr as $r) { if ($r[0] !== $name) { $keep[] = $r; } }
    return array_merge($keep, $put);
}

/**
 * Push a zone. The cluster refuses the whole zone when a name changes between CNAME and another type, because its old
 * record is still there. Each refusal names one record. First choice: send the same answer in the type the cluster has,
 * which leaves no gap. Otherwise send the zone without the name and then in full, which works if the cluster removes
 * the old record. It was seen to keep records that another server had sent.
 */
function cdc_send(array $cfg, array &$state, $zone, $raw, array $rr)
{
    $conflict = '';
    $res = cdc_send_once($cfg, $state, $zone, $raw, $rr, [], $conflict);
    $as = $omit = [];
    while (!$res[0] && $conflict !== '' && !isset($omit[$conflict]) && count($as) + count($omit) < 50) {
        $alt = isset($as[$conflict]) ? null : cdc_other_type($rr, $zone, $conflict);
        if ($alt !== null) { $rr = $alt; $raw = null; $as[$conflict] = true; } else { $omit[$conflict] = true; }
        $conflict = '';
        $res = cdc_send_once($cfg, $state, $zone, $raw, $rr, $omit, $conflict);
    }
    $list = function (array $n) { return implode(', ', array_map(function ($x) { return rtrim($x, '.'); }, array_keys($n))); };
    if ($as && $res[0]) { cdc_log("NOTE   $zone sent with the record type the cluster already has: " . $list($as)); }
    if (!$omit || !$res[0]) { return $res; }
    for ($i = 0; $i < 3; $i++) {
        if ($i) { sleep(2); }
        $conflict = '';
        $res = cdc_send_once($cfg, $state, $zone, $raw, $rr, [], $conflict);
        if ($res[0]) { cdc_log("FIXED  $zone changed record type, old records replaced: " . $list($omit)); return $res; }
        if ($conflict !== '') { break; }
    }
    $res[1] = $conflict !== ''
        ? 'All other records were sent, but the cluster kept an older record of another type. Delete it on the cluster, then push again: ' . $list($omit)
        : 'These names may be missing on the cluster until the next push works: ' . $list($omit) . '. ' . $res[1];
    return $res;
}
function cdc_send_once(array $cfg, array &$state, $zone, $raw, array $rr, array $omit, &$conflict)
{
    if ($cfg['format'] !== 'auto') { $formats = [$cfg['format']]; }
    elseif ($state['format'] === 'records') { $formats = ['records', 'zonefile']; }
    else { $formats = ['zonefile', 'records']; }
    foreach ($formats as $f) {
        list($code, $body, $err, $type) = cdc_http($cfg, CDC_PATHS[$f], cdc_body($f, $zone, $raw, $rr, $cfg['nameservers'], $omit));
        if ($code === 0) { return [false, "Cannot reach the cluster: $err", true]; }
        $html = stripos($type, 'text/html') !== false || preg_match('/^\s*</', $body);
        // Not this endpoint: unknown path, a redirect to a login page, or the web console answering for every path.
        if ($code === 404 || $code === 405 || ($code >= 300 && $code < 400) || ($code < 300 && $html)) { $missing = $code; continue; }
        $msg = $html ? '' : ': ' . substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $body)), 0, 200);
        if ($code === 401 || $code === 403) { return [false, "The cluster refused the token (HTTP $code). Check that the ingress source is enabled and its type is CWP" . $msg, true]; }
        if (($code === 422 || $code === 409) && preg_match('/RRset\s+(\S+)\s+IN\s+\S+?:\s+Conflicts with pre-existing RRset/i', $body, $m)) {
            $name = strtolower(rtrim($m[1], '.')) . '.';
            // Only names below the zone's own: the zone itself is never sent without its SOA and NS records.
            if (substr($name, -strlen(".$zone.")) === ".$zone.") { $conflict = $name; }
            return [false, 'The cluster still has an older record of another type for ' . rtrim($name, '.') . '. Delete that record on the cluster, then push again', false];
        }
        if ($code >= 300) { return [false, "The cluster answered HTTP $code$msg", $code === 429]; }
        $j = json_decode($body, true);
        if (is_array($j) && (!empty($j['error']) || (isset($j['ok']) && $j['ok'] === false) || (isset($j['success']) && $j['success'] === false))) {
            return [false, "The cluster reported an error$msg", false];
        }
        $state['format'] = $f;
        return [true, 'ok', false];
    }
    return [false, "No ingress API at this address (HTTP $missing). Check the URL and port", true];
}

function cdc_fingerprint(array $cfg) { return sha1(json_encode([$cfg['url'], $cfg['format'], $cfg['nameservers']])); }

/** Push one zone and record the outcome in $state. */
function cdc_process(array $cfg, array &$state, $zone, $file, $sig)
{
    $prev = isset($state['zones'][$zone]) ? $state['zones'][$zone] : [];
    $stop = false;
    try {
        $raw = @file_get_contents($file);
        if ($raw === false) { throw new CdcError("Cannot read $file"); }
        list($ok, $msg, $stop) = cdc_send($cfg, $state, $zone, $raw, cdc_parse_zone($zone, $file));
    } catch (CdcError $e) {
        $ok = false; $msg = $e->getMessage();
    }
    $now = time();
    if ($ok) {
        $state['zones'][$zone] = ['sig' => $sig, 'status' => 'ok', 'error' => '', 'synced' => $now, 'fails' => 0, 'retry' => 0, 'tried' => $sig];
    } else {
        $fails = (isset($prev['fails']) ? $prev['fails'] : 0) + 1;
        $state['zones'][$zone] = ['sig' => '', 'status' => 'error', 'error' => $msg, 'synced' => isset($prev['synced']) ? $prev['synced'] : 0,
            'fails' => $fails, 'retry' => $now + min(3600, 30 * (1 << min($fails, 7))), 'tried' => $sig];
    }
    cdc_log(($ok ? 'OK    ' : 'ERROR ') . $zone . ($ok ? '' : " $msg"));
    return [$ok, $msg, $stop];
}

function cdc_ready(array $cfg)
{
    if ($cfg['url'] === '' || $cfg['token'] === '') { throw new CdcError('Enter the cluster URL and token first'); }
}
function cdc_sig($file, array $cfg)
{
    clearstatcache(true, $file);
    $s = @stat($file);
    return $s ? "{$s['ino']}:{$s['size']}:{$s['mtime']}:" . cdc_fingerprint($cfg) : '';
}

// ---------- CWP action hooks (optional) ----------

function cdc_hook_file($event) { return CDC_ADMIN . '/hooks/' . strtok($event, '_') . "/$event.php"; }

/** The hook only starts this engine in the background. It passes no event data and can never break the panel action. */
function cdc_hook_code($event)
{
    $cmd = var_export(cdc_cmdline(['setsid', '-f', CDC_PHP, '-d', 'disable_functions=', '-d', 'open_basedir=', __FILE__, 'hook', $event]), true);
    $engine = var_export(__FILE__, true);
    $mark = CDC_HOOK_MARK;
    return <<<PHP
<?php
// $mark: starts a DNS cluster sync. Install, repair or remove it on the DNS Cluster Connector page.
function $event(\$array = null)
{
    try {
        if (!is_file($engine)) { return; }
        \$null = ['file', '/dev/null', 'r+'];
        \$p = @proc_open($cmd, [0 => \$null, 1 => \$null, 2 => \$null], \$pipes, '/', ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C']);
        if (is_resource(\$p)) { proc_close(\$p); }
    } catch (\Throwable \$e) {
    }
}

PHP;
}

/** missing, ok, outdated (ours, but changed) or other (someone else's hook, never touched). */
function cdc_hook_state($event)
{
    $f = cdc_hook_file($event);
    clearstatcache(true, $f);
    if (!file_exists($f) && !is_link($f)) { return 'missing'; }
    $code = (string)@file_get_contents($f);
    if ($code === cdc_hook_code($event)) { return 'ok'; }
    return strpos($code, '// ' . CDC_HOOK_MARK . ':') !== false ? 'outdated' : 'other';
}

function cdc_hooks()
{
    $out = [];
    foreach (CDC_EVENTS as $e => $label) {
        $t = CDC_VAR . "/hooks/$e";
        clearstatcache(true, $t);
        $out[] = ['event' => $e, 'label' => $label, 'state' => cdc_hook_state($e), 'last' => is_file($t) ? filemtime($t) : 0];
    }
    return $out;
}

/** Install or remove all hooks. CWP may set the immutable flag on its folders, so clear it where found and put it back. */
function cdc_cmd_hooks($install)
{
    if (!is_dir(CDC_ADMIN)) { throw new CdcError('CWP admin folder not found'); }
    $lock = cdc_lock(20);
    if (!$lock) { throw new CdcError('A sync is running; try again in a moment'); }
    umask(0022);
    $paths = [CDC_ADMIN, CDC_ADMIN . '/hooks', CDC_ADMIN . '/hooks/dns', CDC_ADMIN . '/hooks/account'];
    foreach (CDC_EVENTS as $e => $x) { if (cdc_hook_state($e) === 'outdated' || (!$install && cdc_hook_state($e) === 'ok')) { $paths[] = cdc_hook_file($e); } }
    $locked = [];
    foreach ($paths as $p) {
        if (!file_exists($p)) { continue; }
        list($rc, $flags) = cdc_exec(['lsattr', '-d', $p]);
        if ($rc === 0 && strpos((string)strtok($flags, ' '), 'i') !== false) { cdc_exec(['chattr', '-i', $p]); $locked[] = $p; }
    }
    $failed = [];
    foreach (CDC_EVENTS as $e => $x) {
        $f = cdc_hook_file($e);
        $st = cdc_hook_state($e);
        if ($st === 'other') { continue; }
        if ($install && $st !== 'ok') {
            if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0755, true); }
            $tmp = dirname($f) . "/.$e." . getmypid() . '.tmp'; // not .php, so CWP cannot load a half-written hook
            if (@file_put_contents($tmp, cdc_hook_code($e)) === false || !@chmod($tmp, 0644) || !@rename($tmp, $f)) { @unlink($tmp); }
        } elseif (!$install && $st !== 'missing') {
            @unlink($f);
        }
        if (cdc_hook_state($e) !== ($install ? 'ok' : 'missing')) { $failed[] = $e; }
    }
    foreach ($locked as $p) { if (file_exists($p)) { cdc_exec(['chattr', '+i', $p]); } }
    umask(0077);
    cdc_log('Hooks ' . ($install ? 'installed' : 'removed') . ($failed ? ', failed: ' . implode(', ', $failed) : ''));
    if ($failed) { throw new CdcError('Could not ' . ($install ? 'write' : 'remove') . ': ' . implode(', ', $failed)); }
    return ['hooks' => cdc_hooks()];
}

/** Runs detached from the panel. One waiting sync covers a burst of events. */
function cdc_cmd_hook($event)
{
    if (!isset(CDC_EVENTS[$event])) { throw new CdcError('Unknown event'); }
    if (!is_dir(CDC_VAR . '/hooks')) { @mkdir(CDC_VAR . '/hooks', 0700, true); }
    touch(CDC_VAR . "/hooks/$event");
    if (!cdc_config()['enabled']) { return ['message' => 'Automatic sync is off']; }
    $w = fopen(CDC_VAR . '/hook.lock', 'c');
    if (!$w || !flock($w, LOCK_EX | LOCK_NB)) { return ['message' => 'A sync is already waiting']; }
    sleep(3); // let CWP finish writing the zone and named.conf
    flock($w, LOCK_UN); // from here on a new event starts its own wait
    fclose($w);
    cdc_log("HOOK   $event");
    for ($i = 0; $i < 5; $i++) {
        $r = cdc_cmd_sync(120);
        if (empty($r['fresh'])) { break; }
        sleep(2); // a zone was still being written
    }
    return $r;
}

// ---------- commands ----------

function cdc_cmd_sync($wait = 0)
{
    $cfg = cdc_config();
    if (!$cfg['enabled']) { return ['message' => 'Automatic sync is off']; }
    cdc_ready($cfg);
    $lock = cdc_lock($wait);
    if (!$lock) { return ['message' => 'A sync is already running']; }
    $state = cdc_state();
    $n = ['pushed' => 0, 'failed' => 0, 'fresh' => 0];
    try {
        $zones = cdc_local_zones($cfg['exclude']);
        $flag = CDC_VAR . '/force';
        if (is_file($flag)) {
            unlink($flag);
            foreach ($state['zones'] as $z => $s) { $state['zones'][$z]['sig'] = ''; $state['zones'][$z]['retry'] = 0; }
        }
        foreach (array_diff_key($state['zones'], $zones) as $z => $s) {
            unset($state['zones'][$z]);
            if ($s['synced'] && !in_array($z, $cfg['exclude'], true)) { $state['removed'][$z] = time(); cdc_log("GONE   $z removed from this server, still on the cluster"); }
        }
        $state['removed'] = array_diff_key($state['removed'], $zones);
        $state['last_error'] = '';
        $row = 0;
        foreach ($zones as $z => $file) {
            $sig = cdc_sig($file, $cfg);
            $s = isset($state['zones'][$z]) ? $state['zones'][$z] : null;
            if ($s && $sig !== '' && $s['sig'] === $sig) { continue; }
            if ($s && $s['retry'] > time() && $s['tried'] === $sig) { continue; } // an edited file is retried at once
            if ($sig !== '' && filemtime($file) > time() - 2) { $n['fresh']++; continue; } // still being written; next run takes it
            list($ok, $msg, $stop) = cdc_process($cfg, $state, $z, $file, $sig);
            $n[$ok ? 'pushed' : 'failed']++;
            $row = $ok ? 0 : $row + 1;
            cdc_write(CDC_VAR . '/state.json', $state);
            if ($stop || $row >= 5) { $state['last_error'] = $msg; break; }
        }
    } catch (CdcError $e) {
        if ($state['last_error'] !== $e->getMessage()) { cdc_log('ERROR ' . $e->getMessage()); }
        $state['last_error'] = $e->getMessage();
    }
    $state['last_run'] = time();
    cdc_write(CDC_VAR . '/state.json', $state);
    return $n;
}

function cdc_cmd_push($zone)
{
    $cfg = cdc_config();
    cdc_ready($cfg);
    $lock = cdc_lock(20);
    if (!$lock) { throw new CdcError('A sync is running; try again in a moment'); }
    $zones = cdc_local_zones([]);
    if (!isset($zones[$zone])) { throw new CdcError('This server is not master for that zone'); }
    $state = cdc_state();
    list($ok, $msg) = cdc_process($cfg, $state, $zone, $zones[$zone], cdc_sig($zones[$zone], $cfg));
    cdc_write(CDC_VAR . '/state.json', $state);
    if (!$ok) { throw new CdcError($msg); }
    return ['zone' => $zone, 'format' => $state['format']];
}

function cdc_cmd_status()
{
    $cfg = cdc_config();
    $state = cdc_state();
    $error = $state['last_error'];
    try { $zones = cdc_local_zones([]); } catch (CdcError $e) { $zones = []; $error = $e->getMessage(); }
    $list = [];
    foreach ($zones as $z => $file) {
        $s = isset($state['zones'][$z]) ? $state['zones'][$z] : null;
        if (in_array($z, $cfg['exclude'], true)) { $st = 'excluded'; }
        elseif (!$s) { $st = 'pending'; }
        elseif ($s['status'] === 'ok' && $s['sig'] !== cdc_sig($file, $cfg)) { $st = 'pending'; }
        else { $st = $s['status']; }
        $list[] = ['zone' => $z, 'status' => $st, 'synced' => $s ? $s['synced'] : 0, 'error' => $s ? $s['error'] : ''];
    }
    $cfg['has_token'] = $cfg['token'] !== '';
    unset($cfg['token']);
    $removed = [];
    foreach ($state['removed'] as $z => $t) { $removed[] = ['zone' => $z, 'time' => $t]; }
    return ['config' => $cfg, 'zones' => $list, 'removed' => $removed, 'format' => $state['format'], 'last_run' => $state['last_run'], 'last_error' => $error, 'hooks' => cdc_hooks()];
}

function cdc_names($v, $what)
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower(is_string($v) ? $v : ''), -1, PREG_SPLIT_NO_EMPTY) as $n) {
        $n = rtrim($n, '.');
        if (!preg_match(CDC_RE_ZONE, $n)) { throw new CdcError("$what: \"" . substr($n, 0, 80) . '" is not a valid name'); }
        $out[$n] = $n;
    }
    return array_values($out);
}

function cdc_cmd_save($json)
{
    $in = json_decode($json, true);
    if (!is_array($in)) { throw new CdcError('Invalid settings'); }
    $str = function ($k) use ($in) { return isset($in[$k]) && is_string($in[$k]) ? trim($in[$k]) : ''; };
    $cfg = cdc_config();
    $url = rtrim($str('url'), '/');
    if (!preg_match('~^https://([a-z0-9.-]+|\[[0-9a-f:]+\])(:\d{1,5})?$~i', $url)) {
        throw new CdcError('The cluster URL must look like https://dns.example.com:8899, without a path');
    }
    $token = $str('token');
    if ($token !== '' && !preg_match('/^[\x21-\x7e]{8,4096}$/D', $token)) { throw new CdcError('The token contains spaces or invalid characters'); }
    if ($token === '' && $cfg['token'] !== '' && $cfg['url'] !== $url) { throw new CdcError('Enter the token again when you change the URL'); }
    if ($token === '' && $cfg['token'] === '') { throw new CdcError('Enter the ingress token'); }
    $format = $str('format');
    if ($format !== 'auto' && !isset(CDC_PATHS[$format])) { throw new CdcError('Unknown format'); }
    $ca = $str('ca_file');
    if ($ca !== '' && ($ca[0] !== '/' || !is_file($ca) || !is_readable($ca) || strpos((string)file_get_contents($ca, false, null, 0, 200000), 'BEGIN CERTIFICATE') === false)) {
        throw new CdcError('The CA file must be the full path of a PEM certificate on this server');
    }
    $new = ['enabled' => !empty($in['enabled']), 'url' => $url, 'token' => $token !== '' ? $token : $cfg['token'], 'format' => $format, 'ca_file' => $ca,
        'nameservers' => cdc_names($str('nameservers'), 'Name servers'), 'exclude' => cdc_names($str('exclude'), 'Excluded zones')];
    $lock = cdc_lock(20);
    if (!$lock) { throw new CdcError('A sync is running; try again in a moment'); }
    cdc_write(CDC_CONF, $new);
    // New connection details: let failed zones retry at once.
    $state = cdc_state();
    $state['format'] = '';
    $state['last_error'] = '';
    foreach ($state['zones'] as $z => $s) { $state['zones'][$z]['retry'] = 0; }
    cdc_write(CDC_VAR . '/state.json', $state);
    cdc_log('Settings saved, automatic sync ' . ($new['enabled'] ? 'on' : 'off'));
    return ['saved' => true];
}

function cdc_main(array $argv)
{
    $cmd = isset($argv[1]) ? $argv[1] : '';
    $zone = isset($argv[2]) ? strtolower(rtrim($argv[2], '.')) : '';
    if (in_array($cmd, ['push', 'dismiss'], true) && !preg_match(CDC_RE_ZONE, $zone)) { throw new CdcError('Invalid zone name'); }
    switch ($cmd) {
        case 'sync': return cdc_cmd_sync();
        case 'push': return cdc_cmd_push($zone);
        case 'push-all':
            $cfg = cdc_config();
            cdc_ready($cfg);
            if (!$cfg['enabled']) { throw new CdcError('Turn on automatic sync first'); }
            if (!is_dir(CDC_VAR)) { mkdir(CDC_VAR, 0700, true); }
            touch(CDC_VAR . '/force');
            return cdc_cmd_sync();
        case 'status': return cdc_cmd_status();
        case 'save': return cdc_cmd_save((string)stream_get_contents(STDIN));
        case 'hooks-install': return cdc_cmd_hooks(true);
        case 'hooks-remove': return cdc_cmd_hooks(false);
        case 'hook': return cdc_cmd_hook(isset($argv[2]) ? $argv[2] : '');
        case 'check':
            $cfg = cdc_config();
            cdc_ready($cfg);
            list($code, , $err) = cdc_http($cfg, '/');
            if ($code === 0) { throw new CdcError("Cannot reach the cluster: $err"); }
            return ['http' => $code];
        case 'dismiss':
            $lock = cdc_lock(20);
            if (!$lock) { throw new CdcError('A sync is running; try again in a moment'); }
            $state = cdc_state();
            unset($state['removed'][$zone]);
            cdc_write(CDC_VAR . '/state.json', $state);
            return ['dismissed' => $zone];
    }
    throw new CdcError('usage: engine.php sync | push ZONE | push-all | status | save | check | dismiss ZONE | hooks-install | hooks-remove');
}

try {
    echo json_encode(cdc_main($argv), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
} catch (CdcError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
