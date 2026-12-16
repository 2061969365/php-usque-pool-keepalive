<?php
/**
 * zen-node on PHP-only hosting: multi-tunnel usque MASQUE pool + opencode2api.
 *
 * Standalone single-file template (`php-usque-pool`).
 * - 4-class process model: thin PHP web handler, 1 persistent opencode2api,
 *   N live usque MASQUE tunnels (1..4), and a single-instance --maint-worker.
 * - Warm pre-registered standby pool for instant slot replacement on 429/503.
 * - IPv6 /64 + IPv4 /24 prefix deduplication & duplicate-prefix circuit breaker.
 * - Strict <= 128 MiB peak RSS tuning via GOMEMLIMIT/GOGC/GOMAXPROCS/madvdontneed.
 */

// ---------------------------------------------------------------------------
// Settings & Constants
// ---------------------------------------------------------------------------

const RELAY_BUILD = '2026.12.15.1-usque-pool';

const O2A_VERSION = 'v1.5.2-o2a.1';
const O2A_TAR_MEMBER = 'opencode2api_v1.5.2-o2a.1_linux_amd64/opencode2api';
const O2A_TAR_SHA256 = '6a3b0dbfcd649b668248296a65ea1b605358cd59565f4d4827788f3142f9d709';
const O2A_SHA256 = '817c5620b4faecb7c30a700c29ee85efade09a06cde6b4aea75058a29bb38f87';
const O2A_SIZE = 13930680;

const MAINT_MAX_SEC = 180;
const BURNED_PREFIX_TTL_SEC = 1800; // 30 minutes
const LOG_MAX_BYTES = 2097152;      // 2 MiB
const LOG_KEEP_BYTES = 131072;      // 128 KiB

function setting(string $name, string $default = ''): string
{
    $v = getenv($name);
    return (is_string($v) && $v !== '') ? $v : $default;
}

function zen_port(): int
{
    return max(1, (int) setting('ZEN_PORT', '18081'));
}

function warp_port(): int
{
    return max(1, (int) setting('WARP_PORT', '18080'));
}

function live_tunnel_count(): int
{
    $n = (int) setting('USQUE_LIVE_TUNNELS', '4');
    return max(1, min(4, $n));
}

function standby_pool_size(): int
{
    $n = (int) setting('USQUE_POOL_SIZE', '3');
    return max(0, min(6, $n));
}

function reg_interval_sec(): int
{
    return max(1, (int) setting('USQUE_REG_INTERVAL_SEC', '15'));
}

function dup_prefix_pause_sec(): int
{
    return max(0, (int) setting('DUP_PREFIX_PAUSE_SEC', '300'));
}

function live_ports(): array
{
    $count = live_tunnel_count();
    $zen = zen_port();
    $p = warp_port();
    $ports = [];
    while (count($ports) < $count) {
        if ($p !== $zen) {
            $ports[] = $p;
        }
        $p++;
    }
    return $ports;
}

function state_dir(): string
{
    $d = rtrim(setting('LOG_DIR', __DIR__ . '/.zen'), '/');
    if (!@is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function ensure_dirs(): void
{
    $d = state_dir();
    foreach (['pids', 'tmp', 'home', 'usque-pool', 'usque-pool/standby'] as $sub) {
        $p = $d . '/' . $sub;
        if (!@is_dir($p)) {
            @mkdir($p, 0700, true);
        }
    }
}

function asset_base(): string
{
    return rtrim(setting(
        'ASSETS_BASE_URL',
        'https://github.com/2061969365/zen-node-assets/releases/download/v2026.12.02'
    ), '/');
}

function expected_sha256(string $name): string
{
    $pinned = [
        'usque' => 'a3ad4dce52cc33825fd8bfab520bb2a03f80891b69920819aa391d6a42c6bf10',
    ];
    return strtolower(setting(strtoupper(str_replace('-', '_', $name)) . '_SHA256', $pinned[$name] ?? ''));
}

function o2a_tar_url(): string
{
    return setting(
        'OPENCODE2API_TARBALL_URL',
        'https://github.com/2061969365/zen-node-assets/releases/download/o2a-gw-v1.5.2-o2a.1/opencode2api-v1.5.2-o2a.1-linux-amd64.tar.gz'
    );
}

function o2a_raw_url(): string
{
    return setting('OPENCODE2API_URL', '');
}

function o2a_raw_sha(): string
{
    return strtolower(setting('OPENCODE2API_SHA256', O2A_SHA256));
}

function o2a_expected_size(): int
{
    return max(1024, (int) setting('OPENCODE2API_SIZE', (string) O2A_SIZE));
}

// ---------------------------------------------------------------------------
// Primitives & Logging
// ---------------------------------------------------------------------------

function zlog(string $msg): void
{
    @file_put_contents(
        state_dir() . '/php-node.log',
        date('c') . ' ' . $msg . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function can_spawn(): bool
{
    $off = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    foreach (['exec', 'shell_exec', 'proc_open'] as $f) {
        if (function_exists($f) && !in_array($f, $off, true)) {
            return true;
        }
    }
    return false;
}

function port_open(int $port, float $timeout = 0.4): bool
{
    $fp = @fsockopen('127.0.0.1', $port, $e, $s, $timeout);
    if ($fp === false) {
        return false;
    }
    fclose($fp);
    return true;
}

function wait_port(int $port, int $tries, int $sleepUs = 250000): bool
{
    for ($i = 0; $i < $tries; $i++) {
        if (port_open($port)) {
            return true;
        }
        usleep($sleepUs);
    }
    return false;
}

function read_json_file(string $path, array $default = []): array
{
    if (!@is_file($path)) {
        return $default;
    }
    $d = json_decode((string) @file_get_contents($path), true);
    return is_array($d) ? $d : $default;
}

function write_json_file(string $path, array $data): void
{
    $tmp = $path . '.tmp.' . getmypid();
    @file_put_contents(
        $tmp,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
    @chmod($tmp, 0600);
    @rename($tmp, $path);
}

function find_php_cli(): string
{
    $php = '';
    if (defined('PHP_CLI_BINARY') && PHP_CLI_BINARY !== '') {
        $php = PHP_CLI_BINARY;
    }
    if ($php === '' || strpos($php, 'php-fpm') !== false) {
        $out = [];
        @exec('command -v php 2>/dev/null || command -v php8.4 2>/dev/null || command -v php-cli 2>/dev/null', $out);
        $php = $out[0] ?? '';
    }
    if ($php === '' && defined('PHP_BINARY') && PHP_BINARY !== '' && strpos(PHP_BINARY, 'php-fpm') === false) {
        $php = PHP_BINARY;
    }
    return $php !== '' ? $php : 'php';
}

function spawn_cmd(string $cmd, string $log): ?int
{
    $out = [];
    $rc = 0;
    @exec('nohup env ' . $cmd . ' >> ' . escapeshellarg($log) . ' 2>&1 & echo $!', $out, $rc);
    $pid = isset($out[0]) ? trim($out[0]) : '';
    return ($pid !== '' && ctype_digit($pid)) ? (int) $pid : null;
}

function pid_alive(int $pid): bool
{
    if ($pid <= 0) {
        return false;
    }
    if (@is_dir('/proc/' . $pid)) {
        return true;
    }
    $rc = 1;
    @exec('kill -0 ' . $pid . ' 2>/dev/null', $out, $rc);
    return $rc === 0;
}

function kill_pid_file(string $file, float $waitSec = 3.0): void
{
    if (!@is_file($file)) {
        return;
    }
    $pid = (int) trim((string) @file_get_contents($file));
    if ($pid > 0 && pid_alive($pid)) {
        @exec('kill ' . $pid . ' 2>/dev/null');
        $deadline = microtime(true) + $waitSec;
        while (microtime(true) < $deadline && pid_alive($pid)) {
            usleep(100000);
        }
        if (pid_alive($pid)) {
            @exec('kill -9 ' . $pid . ' 2>/dev/null');
        }
    }
    @unlink($file);
}

// ---------------------------------------------------------------------------
// PID Manifest, Orphan Reaping & Disk GC
// ---------------------------------------------------------------------------

function manifest_file(): string
{
    return state_dir() . '/pids/manifest.json';
}

function manifest_set(string $key, int $pid): void
{
    ensure_dirs();
    $m = read_json_file(manifest_file());
    if ($pid > 0) {
        $m[$key] = $pid;
    } else {
        unset($m[$key]);
    }
    write_json_file(manifest_file(), $m);
}

function manifest_remove(string $key): void
{
    manifest_set($key, 0);
}

function reap_orphans(): array
{
    $dir = state_dir();
    $m = read_json_file(manifest_file());
    $authorized = [];
    foreach ($m as $k => $p) {
        $pid = (int) $p;
        if ($pid > 0) {
            $authorized[$pid] = $k;
        }
    }
    // Also trust pid files directly in case manifest lagged slightly.
    foreach (@glob($dir . '/pids/*.pid') ?: [] as $pf) {
        $pid = (int) trim((string) @file_get_contents($pf));
        if ($pid > 0) {
            $authorized[$pid] = basename($pf, '.pid');
        }
    }
    $authorized[getmypid()] = 'self';

    $reaped = [];
    $procDirs = @glob('/proc/[0-9]*', GLOB_ONLYDIR);
    if (is_array($procDirs) && count($procDirs) > 0) {
        foreach ($procDirs as $pd) {
            $pid = (int) basename($pd);
            if ($pid <= 1 || isset($authorized[$pid])) {
                continue;
            }
            $rawCmd = @file_get_contents($pd . '/cmdline');
            if (!is_string($rawCmd) || $rawCmd === '') {
                continue;
            }
            $cmd = str_replace("\0", ' ', $rawCmd);
            $isOurs = strpos($cmd, $dir) !== false || strpos($cmd, __FILE__) !== false;
            if (!$isOurs) {
                continue;
            }
            if (strpos($cmd, 'usque') !== false || strpos($cmd, 'opencode2api') !== false) {
                @exec('kill -9 ' . $pid . ' 2>/dev/null');
                $reaped[] = ['pid' => $pid, 'reason' => 'unlisted-binary'];
            } elseif (strpos($cmd, '--maint-worker') !== false) {
                $stat = @stat($pd);
                $age = is_array($stat) ? (time() - (int) $stat['mtime']) : 0;
                if ($age > MAINT_MAX_SEC) {
                    @exec('kill -9 ' . $pid . ' 2>/dev/null');
                    $reaped[] = ['pid' => $pid, 'reason' => 'stale-maint'];
                }
            }
        }
    } else {
        $out = [];
        @exec('ps -eo pid=,etimes=,args= 2>/dev/null', $out);
        foreach ($out as $line) {
            if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(.+)$/', $line, $mm)) {
                continue;
            }
            $pid = (int) $mm[1];
            $etimes = (int) $mm[2];
            $cmd = $mm[3];
            if ($pid <= 1 || isset($authorized[$pid])) {
                continue;
            }
            $isOurs = strpos($cmd, $dir) !== false || strpos($cmd, __FILE__) !== false;
            if (!$isOurs) {
                continue;
            }
            if (strpos($cmd, 'usque') !== false || strpos($cmd, 'opencode2api') !== false) {
                @exec('kill -9 ' . $pid . ' 2>/dev/null');
                $reaped[] = ['pid' => $pid, 'reason' => 'unlisted-binary'];
            } elseif (strpos($cmd, '--maint-worker') !== false && $etimes > MAINT_MAX_SEC) {
                @exec('kill -9 ' . $pid . ' 2>/dev/null');
                $reaped[] = ['pid' => $pid, 'reason' => 'stale-maint'];
            }
        }
    }
    if ($reaped) {
        zlog('reap_orphans: reaped ' . count($reaped) . ' process(es)');
    }
    return $reaped;
}

function gc_disk(): void
{
    $dir = state_dir();
    foreach (@glob($dir . '/*.log') ?: [] as $log) {
        clearstatcache(true, $log);
        $sz = @filesize($log);
        if ($sz !== false && $sz > LOG_MAX_BYTES) {
            $fp = @fopen($log, 'rb');
            if ($fp !== false) {
                fseek($fp, max(0, $sz - LOG_KEEP_BYTES));
                $tail = (string) fread($fp, LOG_KEEP_BYTES);
                fclose($fp);
                @file_put_contents($log, $tail, LOCK_EX);
            }
        }
    }
    // Prune *.rotated.*.bak keeping at most 2 newest files.
    $baks = @glob($dir . '/usque-pool/*.rotated.*.bak') ?: [];
    if (count($baks) > 2) {
        usort($baks, static fn(string $a, string $b): int => (@filemtime($b) <=> @filemtime($a)));
        foreach (array_slice($baks, 2) as $old) {
            @unlink($old);
        }
    }
}

function collect_memory_summary(): array
{
    $dir = state_dir();
    $m = read_json_file(manifest_file());
    $procs = [];
    $totalKb = 0;

    $readRssKb = static function (int $pid): int {
        if ($pid <= 0) {
            return 0;
        }
        $st = @file_get_contents('/proc/' . $pid . '/status');
        if (is_string($st) && preg_match('/^VmRSS:\s+(\d+)\s+kB/mi', $st, $mm)) {
            return (int) $mm[1];
        }
        $out = [];
        @exec('ps -p ' . $pid . ' -o rss= 2>/dev/null', $out);
        return isset($out[0]) ? (int) trim($out[0]) : 0;
    };

    foreach ($m as $name => $pid) {
        $p = (int) $pid;
        if ($p > 0 && pid_alive($p)) {
            $kb = $readRssKb($p);
            $totalKb += $kb;
            $procs[$name] = ['pid' => $p, 'rssMiB' => round($kb / 1024, 2)];
        }
    }
    return [
        'totalRssMiB' => round($totalKb / 1024, 2),
        'budgetMiB' => 128,
        'processes' => $procs,
    ];
}

// ---------------------------------------------------------------------------
// Asset Download & Verification
// ---------------------------------------------------------------------------

function fetch_asset(string $url, string $dest, string $wantSha): bool
{
    $tmp = $dest . '.part';
    @unlink($tmp);
    $ok = false;

    if (function_exists('curl_init')) {
        $fp = @fopen($tmp, 'wb');
        if ($fp !== false) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_NOPROXY => '*',
            ]);
            $ok = (bool) curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            if (!$ok) {
                zlog("curl failed for {$url}: {$err}");
            }
        }
    }
    if (!$ok) {
        $ctx = stream_context_create([
            'http' => ['timeout' => 600, 'follow_location' => 1],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data !== false) {
            $ok = (bool) @file_put_contents($tmp, $data);
        }
    }

    if (!$ok || !@is_file($tmp) || @filesize($tmp) < 1024) {
        @unlink($tmp);
        zlog("download failed: {$url}");
        return false;
    }
    if ($wantSha !== '') {
        $got = @hash_file('sha256', $tmp);
        if (!is_string($got) || !hash_equals($wantSha, strtolower($got))) {
            zlog("checksum mismatch for {$url}: got " . ($got ?: 'none') . ", want {$wantSha}");
            @unlink($tmp);
            return false;
        }
    }
    @chmod($tmp, 0755);
    return @rename($tmp, $dest);
}

function release_sums(bool $refresh = false): array
{
    $cache = state_dir() . '/sha256sums.txt';
    $ttl = 300;
    $stale = !@is_file($cache) || (time() - (int) @filemtime($cache)) >= $ttl;
    if ($refresh || $stale) {
        $ctx = stream_context_create([
            'http' => ['timeout' => 20, 'follow_location' => 1],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $text = @file_get_contents(asset_base() . '/sha256sums.txt', false, $ctx);
        if (is_string($text) && $text !== '' && strpos($text, 'usque') !== false) {
            @file_put_contents($cache, $text);
        }
    }
    $text = @is_file($cache) ? (string) @file_get_contents($cache) : '';
    $out = [];
    foreach (preg_split('/\R/', $text) as $line) {
        if (preg_match('/^([0-9a-f]{64})[ \t]+\*?([A-Za-z0-9._-]+)$/i', trim($line), $m)) {
            $out[$m[2]] = strtolower($m[1]);
        }
    }
    return $out;
}

function ensure_usque(): string
{
    $dir = state_dir();
    $path = $dir . '/usque';
    $local = @is_file($path) ? strtolower((string) @hash_file('sha256', $path)) : '';
    $sums = release_sums(false);
    $want = $sums['usque'] ?? expected_sha256('usque');
    if ($local !== '' && ($want === '' || hash_equals($want, $local))) {
        @chmod($path, 0755);
        return $path;
    }
    if ($local !== '') {
        @copy($path, $path . '.bak');
    }
    $url = setting('USQUE_URL', asset_base() . '/usque');
    if (!fetch_asset($url, $path, $want)) {
        if (@is_file($path . '.bak') && @rename($path . '.bak', $path)) {
            @chmod($path, 0755);
            return $path;
        }
        throw new RuntimeException('could not fetch a valid usque binary');
    }
    @chmod($path, 0755);
    zlog('usque binary ready');
    return $path;
}

function tar_extract_single(string $tgz, string $member, string $dest): bool
{
    $gz = @gzopen($tgz, 'rb');
    if ($gz === false) {
        return false;
    }
    $tmp = $dest . '.part';
    @unlink($tmp);
    $read = function (int $n) use ($gz): string {
        $buf = '';
        while ($n > 0) {
            $chunk = gzread($gz, min(65536, $n));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
            $n -= strlen($chunk);
        }
        return $buf;
    };
    $longName = '';
    $ok = false;
    try {
        while (!gzeof($gz)) {
            $header = $read(512);
            if (strlen($header) < 512) {
                break;
            }
            if (trim(str_replace("\0", '', $header)) === '') {
                break;
            }
            $name = rtrim(substr($header, 0, 100), "\0");
            $sizeField = trim(substr($header, 124, 12), " \0");
            $size = $sizeField === '' ? 0 : (int) octdec($sizeField);
            $type = substr($header, 156, 1);
            $prefix = rtrim(substr($header, 345, 155), "\0");
            if ($type === 'L') {
                $longName = rtrim($read($size), "\0");
                $pad = (512 - ($size % 512)) % 512;
                if ($pad > 0) {
                    $read($pad);
                }
                continue;
            }
            if ($longName !== '') {
                $name = $longName;
                $prefix = '';
                $longName = '';
            }
            $full = ($prefix !== '' ? $prefix . '/' : '') . $name;
            $isFile = ($type === '0' || $type === "\0" || $type === '7');
            if ($isFile && ($full === $member || $name === 'opencode2api')) {
                $fp = @fopen($tmp, 'wb');
                if ($fp === false) {
                    break;
                }
                $left = $size;
                $written = 0;
                while ($left > 0) {
                    $chunk = $read(min(65536, $left));
                    if ($chunk === '') {
                        break;
                    }
                    $n = fwrite($fp, $chunk);
                    $written += $n === false ? 0 : $n;
                    $left -= strlen($chunk);
                }
                fclose($fp);
                $pad = (512 - ($size % 512)) % 512;
                if ($pad > 0) {
                    $read($pad);
                }
                $ok = ($left === 0 && $written === $size);
                break;
            }
            $skip = $size + ((512 - ($size % 512)) % 512);
            if ($skip > 0 && strlen($read($skip)) !== $skip) {
                break;
            }
        }
    } finally {
        @gzclose($gz);
    }
    if ($ok && @rename($tmp, $dest)) {
        return true;
    }
    @unlink($tmp);
    return false;
}

function ensure_opencode2api(): string
{
    $dir = state_dir();
    $bin = $dir . '/opencode2api';
    $rawSha = o2a_raw_sha();
    $wantSize = o2a_expected_size();

    $verify = function (string $p) use ($rawSha, $wantSize): bool {
        clearstatcache(true, $p);
        if (!@is_file($p)) {
            return false;
        }
        if ((int) @filesize($p) !== $wantSize) {
            return false;
        }
        return strtolower((string) @hash_file('sha256', $p)) === $rawSha;
    };
    if ($verify($bin)) {
        @chmod($bin, 0755);
        return $bin;
    }

    $tmp = $bin . '.new';
    @unlink($tmp);
    $rawUrl = o2a_raw_url();
    if ($rawUrl !== '') {
        if (!fetch_asset($rawUrl, $tmp, $rawSha)) {
            @unlink($tmp);
            throw new RuntimeException('could not fetch opencode2api from ' . $rawUrl);
        }
    } else {
        $tar = $dir . '/.opencode2api-' . getmypid() . '.tar.gz';
        $tarSha = strtolower(setting('OPENCODE2API_TAR_SHA256', O2A_TAR_SHA256));
        try {
            if (!fetch_asset(o2a_tar_url(), $tar, $tarSha)) {
                throw new RuntimeException('could not fetch valid opencode2api tarball');
            }
            if (!tar_extract_single($tar, O2A_TAR_MEMBER, $tmp)) {
                throw new RuntimeException('opencode2api binary not found in tarball');
            }
        } finally {
            @unlink($tar);
        }
    }
    if (!$verify($tmp)) {
        @unlink($tmp);
        throw new RuntimeException('opencode2api binary failed sha256/size verification');
    }
    if (@is_file($bin)) {
        @copy($bin, $bin . '.bak');
    }
    if (!@rename($tmp, $bin)) {
        @unlink($tmp);
        throw new RuntimeException('could not install opencode2api');
    }
    @chmod($bin, 0755);
    zlog('opencode2api ' . O2A_VERSION . ' installed (' . $wantSize . ' bytes)');
    return $bin;
}

function binaries_state(): array
{
    $out = [];
    foreach (['usque', 'opencode2api'] as $name) {
        $p = state_dir() . '/' . $name;
        $out[$name] = [
            'exists' => @is_file($p),
            'size' => @is_file($p) ? (int) @filesize($p) : 0,
            'sha256' => @is_file($p) ? (string) @hash_file('sha256', $p) : '',
            'expectedSize' => $name === 'opencode2api' ? o2a_expected_size() : 0,
            'expectedSha256' => $name === 'opencode2api' ? o2a_raw_sha() : expected_sha256($name),
        ];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// IPv6 /64 + IPv4 Prefix Deduplication & Circuit Breaker
// ---------------------------------------------------------------------------

function ipv6_prefix64(string $ip6): string
{
    $ip6 = trim($ip6);
    if ($ip6 === '' || strpos($ip6, ':') === false) {
        return '';
    }
    $bin = @inet_pton($ip6);
    if ($bin === false || strlen($bin) !== 16) {
        return '';
    }
    $masked = substr($bin, 0, 8) . str_repeat("\0", 8);
    $norm = @inet_ntop($masked);
    return is_string($norm) ? ($norm . '/64') : '';
}

function ipv4_key(string $ip4): string
{
    $ip4 = trim($ip4);
    if ($ip4 === '' || strpos($ip4, '.') === false) {
        return '';
    }
    $bin = @inet_pton($ip4);
    if ($bin === false || strlen($bin) !== 4) {
        return '';
    }
    $norm = @inet_ntop($bin);
    return is_string($norm) ? $norm : '';
}

function burned_prefixes_file(): string
{
    return state_dir() . '/burned-prefixes.json';
}

function read_burned_prefixes(): array
{
    $d = read_json_file(burned_prefixes_file(), [
        'prefixes' => [],
        'consecutiveDup' => 0,
        'pausedUntil' => 0,
    ]);
    $now = time();
    $clean = [];
    foreach (($d['prefixes'] ?? []) as $pfx => $exp) {
        if ((int) $exp > $now) {
            $clean[$pfx] = (int) $exp;
        }
    }
    $d['prefixes'] = $clean;
    if (!isset($d['consecutiveDup'])) {
        $d['consecutiveDup'] = 0;
    }
    if (!isset($d['pausedUntil'])) {
        $d['pausedUntil'] = 0;
    }
    return $d;
}

function write_burned_prefixes(array $d): void
{
    write_json_file(burned_prefixes_file(), $d);
}

function mark_prefix_burned(string $ip4, string $ip6): void
{
    $d = read_burned_prefixes();
    $exp = time() + BURNED_PREFIX_TTL_SEC;
    if ($ip6 !== '') {
        $p6 = ipv6_prefix64($ip6);
        if ($p6 !== '') {
            $d['prefixes'][$p6] = $exp;
        }
    }
    if ($ip4 !== '') {
        $p4 = ipv4_key($ip4);
        if ($p4 !== '') {
            $d['prefixes'][$p4] = $exp;
        }
    }
    write_burned_prefixes($d);
}

function is_prefix_dup_or_burned(string $ip4, string $ip6, array $activePrefixes): bool
{
    $d = read_burned_prefixes();
    $p6 = $ip6 !== '' ? ipv6_prefix64($ip6) : '';
    $p4 = $ip4 !== '' ? ipv4_key($ip4) : '';
    if ($p6 !== '' && (isset($d['prefixes'][$p6]) || isset($activePrefixes[$p6]))) {
        return true;
    }
    if ($p4 !== '' && (isset($d['prefixes'][$p4]) || isset($activePrefixes[$p4]))) {
        return true;
    }
    return false;
}

function record_dup_check(bool $isDup): bool
{
    $d = read_burned_prefixes();
    if ($isDup) {
        $d['consecutiveDup'] = (int) $d['consecutiveDup'] + 1;
        if ($d['consecutiveDup'] >= 2) {
            $pause = dup_prefix_pause_sec();
            if ($pause > 0) {
                $d['pausedUntil'] = time() + $pause;
                zlog("dup-prefix circuit breaker tripped: pausing reg/rotate for {$pause}s");
            }
        }
    } else {
        $d['consecutiveDup'] = 0;
    }
    write_burned_prefixes($d);
    return time() < (int) $d['pausedUntil'];
}

function dup_breaker_paused(): bool
{
    $d = read_burned_prefixes();
    return time() < (int) ($d['pausedUntil'] ?? 0);
}

// ---------------------------------------------------------------------------
// Network Probes
// ---------------------------------------------------------------------------

function socks_fetch(int $port, string $url, float $timeout = 12.0): array
{
    $res = ['ok' => false, 'body' => '', 'error' => ''];
    if (!function_exists('curl_init')) {
        $res['error'] = 'curl unavailable';
        return $res;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY => 'socks5h://127.0.0.1:' . $port,
        CURLOPT_TIMEOUT => (int) $timeout,
        CURLOPT_CONNECTTIMEOUT => (int) $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_NOPROXY => '',
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        $res['error'] = $err !== '' ? $err : ('http ' . $code);
        return $res;
    }
    $res['ok'] = true;
    $res['body'] = trim((string) $body);
    return $res;
}

function socks_probe_egress(int $port, float $timeout = 12.0): array
{
    $v4 = socks_fetch($port, 'https://api.ipify.org', $timeout);
    $v6 = socks_fetch($port, 'https://api6.ipify.org', min(6.0, $timeout));
    $ip = $v4['ok'] ? trim($v4['body']) : '';
    $ip6 = $v6['ok'] ? trim($v6['body']) : '';
    return [
        'ok' => $ip !== '' || $ip6 !== '',
        'ip' => $ip,
        'ip6' => $ip6,
        'error' => $v4['ok'] ? '' : $v4['error'],
    ];
}

function cached_egress(): array
{
    return read_json_file(state_dir() . '/egress.json', ['ip' => '', 'ip6' => '', 'at' => 0]);
}

function update_cached_egress(string $ip, string $ip6): void
{
    if ($ip !== '' || $ip6 !== '') {
        write_json_file(state_dir() . '/egress.json', [
            'ip' => $ip,
            'ip6' => $ip6,
            'at' => time(),
        ]);
    }
}

// ---------------------------------------------------------------------------
// usque Pool Management (Live + Standby)
// ---------------------------------------------------------------------------

function live_config_path(int $slot): string
{
    return state_dir() . '/usque-pool/live-' . $slot . '.json';
}

function live_pid_path(int $slot): string
{
    return state_dir() . '/pids/usque-' . $slot . '.pid';
}

function live_log_path(int $slot): string
{
    return state_dir() . '/usque-' . $slot . '.log';
}

function pool_state_path(): string
{
    return state_dir() . '/usque-pool/state.json';
}

function read_pool_state(): array
{
    return read_json_file(pool_state_path(), ['slots' => [], 'standbyLastAt' => 0, 'standbyBackoff' => 0, 'standbyFails' => 0]);
}

function write_pool_state(array $st): void
{
    write_json_file(pool_state_path(), $st);
}

function standby_files(): array
{
    $files = @glob(state_dir() . '/usque-pool/standby/slot-*.json') ?: [];
    sort($files);
    return $files;
}

function active_prefixes_map(int $excludeSlot = -1): array
{
    $ps = read_pool_state();
    $map = [];
    foreach (($ps['slots'] ?? []) as $idx => $info) {
        if ((int) $idx === $excludeSlot) {
            continue;
        }
        $p6 = (string) ($info['prefix64'] ?? '');
        $p4 = (string) ($info['prefix24'] ?? '');
        if ($p6 !== '') {
            $map[$p6] = true;
        }
        if ($p4 !== '') {
            $map[$p4] = true;
        }
    }
    return $map;
}

function usque_env_prefix(): string
{
    $dir = state_dir();
    return 'HOME=' . escapeshellarg($dir . '/home')
        . ' TMPDIR=' . escapeshellarg($dir . '/tmp')
        . ' GOMEMLIMIT=10MiB GOGC=60 GOMAXPROCS=1 GODEBUG=madvdontneed=1';
}

function register_usque_config(string $destCfg): array
{
    $bin = ensure_usque();
    $tmp = $destCfg . '.reg.' . getmypid();
    @unlink($tmp);
    $out = [];
    $rc = 0;
    @exec(
        'env ' . usque_env_prefix() . ' ' . escapeshellarg($bin)
            . ' register --accept-tos -c ' . escapeshellarg($tmp) . ' 2>&1',
        $out,
        $rc
    );
    if ($rc !== 0 || !@is_file($tmp)) {
        @unlink($tmp);
        return ['ok' => false, 'reason' => 'usque register exit ' . $rc . ': ' . substr(implode(' ', $out), 0, 200)];
    }
    $parsed = json_decode((string) @file_get_contents($tmp), true);
    if (!is_array($parsed) || empty($parsed['private_key'])) {
        @unlink($tmp);
        return ['ok' => false, 'reason' => 'invalid registered config'];
    }
    if (!@rename($tmp, $destCfg)) {
        @unlink($tmp);
        return ['ok' => false, 'reason' => 'rename failed'];
    }
    @chmod($destCfg, 0600);
    return ['ok' => true, 'config' => $parsed];
}

function acquire_config_for_slot(int $slot): array
{
    $cfg = live_config_path($slot);
    if (@is_file($cfg)) {
        $d = json_decode((string) @file_get_contents($cfg), true);
        if (is_array($d) && !empty($d['private_key'])) {
            return ['ok' => true, 'source' => 'existing'];
        }
    }
    $standbys = standby_files();
    while (!empty($standbys)) {
        $sb = array_shift($standbys);
        $d = json_decode((string) @file_get_contents($sb), true);
        if (is_array($d) && !empty($d['private_key'])) {
            if (@rename($sb, $cfg)) {
                @chmod($cfg, 0600);
                zlog("slot {$slot}: promoted standby " . basename($sb));
                return ['ok' => true, 'source' => 'standby'];
            }
        } else {
            @unlink($sb);
        }
    }
    $r = register_usque_config($cfg);
    if ($r['ok']) {
        zlog("slot {$slot}: registered fresh usque config");
    }
    return $r;
}

function stop_usque_slot(int $slot): void
{
    $ports = live_ports();
    $port = $ports[$slot] ?? 0;
    $pidFile = live_pid_path($slot);
    kill_pid_file($pidFile, 3.0);
    manifest_remove('usque-' . $slot);
    if ($port > 0) {
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline && port_open($port)) {
            usleep(100000);
        }
    }
    $ps = read_pool_state();
    if (isset($ps['slots'][$slot])) {
        $ps['slots'][$slot]['alive'] = false;
        $ps['slots'][$slot]['pid'] = 0;
        write_pool_state($ps);
    }
}

function start_usque_slot(int $slot, bool $forceRotate = false): array
{
    ensure_dirs();
    $ports = live_ports();
    if (!isset($ports[$slot])) {
        return ['ok' => false, 'reason' => 'invalid slot ' . $slot];
    }
    $port = $ports[$slot];
    $cfg = live_config_path($slot);
    $pidFile = live_pid_path($slot);
    $logFile = live_log_path($slot);

    if (!$forceRotate && port_open($port)) {
        $pid = (int) trim((string) @file_get_contents($pidFile));
        if ($pid > 0 && pid_alive($pid)) {
            return ['ok' => true, 'reason' => 'already running', 'port' => $port, 'pid' => $pid];
        }
    }

    if ($forceRotate) {
        $ps = read_pool_state();
        $oldInfo = $ps['slots'][$slot] ?? [];
        if (!empty($oldInfo['ip']) || !empty($oldInfo['ip6'])) {
            mark_prefix_burned((string) ($oldInfo['ip'] ?? ''), (string) ($oldInfo['ip6'] ?? ''));
        }
        stop_usque_slot($slot);
        if (@is_file($cfg)) {
            @rename($cfg, state_dir() . '/usque-pool/live-' . $slot . '.rotated.' . date('YmdHis') . '.bak');
        }
    } else {
        stop_usque_slot($slot);
    }

    $bin = ensure_usque();
    $acq = acquire_config_for_slot($slot);
    if (!$acq['ok']) {
        return ['ok' => false, 'reason' => $acq['reason'] ?? 'config error'];
    }

    // usque defaults to MASQUE over QUIC (UDP). On TCP-only egress networks use
    // HTTP/2 over TCP+TLS instead; USQUE_HTTP2=0 forces QUIC.
    $h2 = setting('USQUE_HTTP2', '1') !== '0' ? ' --http2' : '';
    $attempts = [$h2 . ' -d 1.1.1.1', $h2 . ' --local-dns', $h2 . ' -l --system-dns'];
    $lastErr = '';
    foreach ($attempts as $idx => $extra) {
        if ($idx > 0) {
            stop_usque_slot($slot);
            usleep(300000);
        }
        $cmd = usque_env_prefix()
            . ' ' . escapeshellarg($bin)
            . ' socks -c ' . escapeshellarg($cfg)
            . ' -b 127.0.0.1 -p ' . $port
            . $extra . ' 2>&1';
        $pid = spawn_cmd($cmd, $logFile);
        if ($pid === null) {
            $lastErr = 'spawn failed';
            continue;
        }
        @file_put_contents($pidFile, $pid . "\n");
        manifest_set('usque-' . $slot, $pid);

        if (!wait_port($port, 60, 250000)) {
            $lastErr = "usque-{$slot} (pid {$pid}) never opened port {$port}";
            continue;
        }

        $probe = socks_probe_egress($port, 12.0);
        if ($probe['ok']) {
            $ip4 = $probe['ip'];
            $ip6 = $probe['ip6'];
            $p6 = ipv6_prefix64($ip6);
            $p4 = ipv4_key($ip4);

            $active = active_prefixes_map($slot);
            $isDup = is_prefix_dup_or_burned($ip4, $ip6, $active);
            $paused = record_dup_check($isDup);
            if ($isDup) {
                zlog("slot {$slot}: duplicate/burned prefix detected (ip={$ip4}, ip6={$ip6}, p64={$p6})");
            }

            $ps = read_pool_state();
            $ps['slots'][$slot] = [
                'slot' => $slot,
                'port' => $port,
                'pid' => $pid,
                'alive' => true,
                'ip' => $ip4,
                'ip6' => $ip6,
                'prefix64' => $p6,
                'prefix24' => $p4,
                'dns' => trim($extra),
                'startedAt' => time(),
            ];
            write_pool_state($ps);
            update_cached_egress($ip4, $ip6);
            zlog("usque-{$slot} ready on 127.0.0.1:{$port} pid={$pid} ip={$ip4} ip6={$ip6}");
            return ['ok' => true, 'port' => $port, 'pid' => $pid, 'ip' => $ip4, 'ip6' => $ip6, 'dupPaused' => $paused];
        }
        $lastErr = "usque-{$slot} port {$port} carries no traffic: " . $probe['error'];
    }

    stop_usque_slot($slot);
    return ['ok' => false, 'reason' => $lastErr];
}

function replenish_standby_one(): array
{
    $target = standby_pool_size();
    $files = standby_files();
    if (count($files) >= $target) {
        return ['ok' => true, 'skipped' => 'pool-full', 'count' => count($files)];
    }
    if (dup_breaker_paused()) {
        return ['ok' => false, 'skipped' => 'dup-breaker-paused'];
    }
    $ps = read_pool_state();
    $now = time();
    $interval = reg_interval_sec();
    $backoff = (int) ($ps['standbyBackoff'] ?? 0);
    $wait = max($interval, $backoff);
    if (!empty($ps['standbyLastAt']) && ($now - (int) $ps['standbyLastAt']) < $wait) {
        return ['ok' => true, 'skipped' => 'interval-wait'];
    }

    $ps['standbyLastAt'] = $now;
    write_pool_state($ps);

    $slotFile = state_dir() . '/usque-pool/standby/slot-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.json';
    $r = register_usque_config($slotFile);
    $ps = read_pool_state();
    if ($r['ok']) {
        $ps['standbyFails'] = 0;
        $ps['standbyBackoff'] = 0;
        write_pool_state($ps);
        zlog('standby pool replenished: ' . basename($slotFile) . ' (total=' . count(standby_files()) . ')');
        return ['ok' => true, 'file' => basename($slotFile)];
    }
    $fails = (int) ($ps['standbyFails'] ?? 0) + 1;
    $ps['standbyFails'] = $fails;
    $ps['standbyBackoff'] = min(300, $interval * (1 << min(4, $fails)));
    write_pool_state($ps);
    zlog('standby register failed (backoff=' . $ps['standbyBackoff'] . 's): ' . ($r['reason'] ?? ''));
    return ['ok' => false, 'reason' => $r['reason'] ?? 'failed'];
}

function pool_summary(): array
{
    $ports = live_ports();
    $ps = read_pool_state();
    $live = [];
    $upCount = 0;
    foreach ($ports as $idx => $port) {
        $open = port_open($port);
        if ($open) {
            $upCount++;
        }
        $info = $ps['slots'][$idx] ?? [];
        $live[] = [
            'slot' => $idx,
            'port' => $port,
            'up' => $open,
            'pid' => (int) ($info['pid'] ?? 0),
            'ip' => (string) ($info['ip'] ?? ''),
            'ip6' => (string) ($info['ip6'] ?? ''),
            'prefix64' => (string) ($info['prefix64'] ?? ''),
        ];
    }
    $bp = read_burned_prefixes();
    return [
        'liveTarget' => count($ports),
        'liveUp' => $upCount,
        'standbyTarget' => standby_pool_size(),
        'standbyCount' => count(standby_files()),
        'burnedPrefixCount' => count($bp['prefixes']),
        'dupBreakerPaused' => time() < (int) ($bp['pausedUntil'] ?? 0),
        'slots' => $live,
    ];
}

// ---------------------------------------------------------------------------
// opencode2api Gateway
// ---------------------------------------------------------------------------

function local_key(): string
{
    static $key = '';
    if ($key !== '') {
        return $key;
    }
    $file = state_dir() . '/opencode2api.key';
    if (@is_file($file)) {
        $saved = trim((string) @file_get_contents($file));
        if (preg_match('/^[A-Za-z0-9._-]{16,256}$/', $saved)) {
            $key = $saved;
            return $key;
        }
    }
    $key = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    @file_put_contents($file, $key . "\n");
    @chmod($file, 0600);
    return $key;
}

function gateway_config(): array
{
    $dir = state_dir();
    $zen = zen_port();
    $proxies = array_map(
        static fn(int $p): string => 'socks5h://127.0.0.1:' . $p,
        live_ports()
    );
    return [
        'listen' => '127.0.0.1:' . $zen,
        'server_keys' => [local_key()],
        'zen_keys' => [],
        'go_keys' => [],
        'anonymous' => true,
        'keys_direct' => false,
        'warp' => [
            'enabled' => false,
            'proxy_fallback' => false,
            'pool_size' => 2,
            'stack' => 'ipv6',
            'source_ipv6' => '',
        ],
        'proxies' => $proxies,
        'proxyfile' => '',
        'upstream' => [
            'zen' => 'https://opencode.ai/zen',
            'go' => 'https://opencode.ai/zen/go',
            'anonymous' => setting('OPENCODE2API_ANON_UPSTREAM', 'https://opencode.ai/zen'),
            'prompt_environment' => new stdClass(),
        ],
        'retry' => [
            'max_attempts' => 3,
            'timeout_seconds' => 300,
            'stream_resume_enabled' => false,
            'stream_resume_max_attempts' => 1,
            'stream_resume_timeout' => 60,
        ],
        'models' => [
            'refresh_seconds' => 300,
            'protocols' => new stdClass(),
            'aliases' => new stdClass(),
            'strip_free_suffix' => false,
            'free_only' => true,
            'active_probes' => false,
        ],
        'performance' => [
            'max_idle_conns' => 64,
            'max_idle_conns_per_host' => 16,
            'max_conns_per_host' => 0,
            'idle_conn_timeout_seconds' => 120,
            'connect_timeout_seconds' => 15,
            'failure_cooldown_seconds' => 5,
            'attempt_timeout_seconds' => 0,
            'first_event_timeout_seconds' => 25,
            'max_anonymous_exits' => 8,
            'free_tier_block_seconds' => 60,
        ],
        'logging' => [
            'level' => 'info',
            'ring_size' => 400,
            'file_path' => $dir . '/opencode2api.log',
            'dump_request_bodies' => false,
        ],
        'webui' => [
            'enabled' => false,
            'listen' => '127.0.0.1:' . ($zen + 1),
            'username' => 'admin',
            'password' => '',
            'session_ttl_minutes' => 60,
        ],
        'prefer' => 'zen',
        'reasoning' => [
            'effort' => 'high',
            'effort_by_model' => new stdClass(),
        ],
        'rotation' => [
            'sota' => [
                'alias' => 'sota',
                'order' => ['deepseek-v4.1-flash', 'glm-5.3', 'grok-4.6', 'kimi-k3', 'qwen3.8-max'],
            ],
            'sweet' => ['alias' => 'sweet', 'order' => []],
            'first_output_seconds' => 30,
        ],
    ];
}

function prepare_gateway_config(): string
{
    $body = json_encode(
        gateway_config(),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ) . "\n";
    $cfg = state_dir() . '/opencode2api.json';
    @file_put_contents($cfg, $body);
    @chmod($cfg, 0600);
    return $cfg;
}

function gateway_http(
    int $port,
    string $path,
    string $method = 'GET',
    ?string $body = null,
    array $headers = [],
    float $timeout = 6.0
): array {
    $res = ['status' => 0, 'json' => null, 'body' => '', 'error' => ''];
    $fp = @fsockopen('127.0.0.1', $port, $e, $s, $timeout);
    if ($fp === false) {
        $res['error'] = 'connect failed';
        return $res;
    }
    stream_set_timeout($fp, (int) $timeout);
    $hdrs = ["{$method} {$path} HTTP/1.0", 'Host: 127.0.0.1'];
    foreach ($headers as $h) {
        $hdrs[] = $h;
    }
    if ($body !== null) {
        $hdrs[] = 'Content-Length: ' . strlen($body);
    }
    $hdrs[] = 'Connection: close';
    @fwrite($fp, implode("\r\n", $hdrs) . "\r\n\r\n");
    if ($body !== null && $body !== '') {
        @fwrite($fp, $body);
    }
    $raw = '';
    $deadline = microtime(true) + $timeout;
    while (!feof($fp)) {
        $c = @fread($fp, 8192);
        if ($c === false || $c === '') {
            break;
        }
        $raw .= $c;
        if (microtime(true) >= $deadline) {
            break;
        }
        $meta = stream_get_meta_data($fp);
        if (!empty($meta['timed_out'])) {
            break;
        }
    }
    fclose($fp);
    $split = strpos($raw, "\r\n\r\n");
    if ($split === false) {
        $res['error'] = 'no response headers';
        return $res;
    }
    if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', substr($raw, 0, $split), $m)) {
        $res['status'] = (int) $m[1];
    }
    $text = substr($raw, $split + 4);
    $res['body'] = $text;
    $json = json_decode($text, true);
    $res['json'] = is_array($json) ? $json : null;
    return $res;
}

function stop_gateway(): void
{
    $dir = state_dir();
    kill_pid_file($dir . '/pids/opencode2api.pid', 4.0);
    manifest_remove('opencode2api');
    $port = zen_port();
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline && port_open($port)) {
        usleep(100000);
    }
}

function start_gateway(): array
{
    ensure_dirs();
    $dir = state_dir();
    $port = zen_port();
    $pidFile = $dir . '/pids/opencode2api.pid';

    if (port_open($port)) {
        $pid = (int) trim((string) @file_get_contents($pidFile));
        if ($pid > 0 && pid_alive($pid)) {
            return ['ok' => true, 'reason' => 'already listening', 'pid' => $pid];
        }
    }

    $bin = ensure_opencode2api();
    $cfg = prepare_gateway_config();

    $env = 'HOME=' . escapeshellarg($dir . '/home')
        . ' TMPDIR=' . escapeshellarg($dir . '/tmp')
        . ' GOMEMLIMIT=32MiB GOGC=60 GOMAXPROCS=1 GODEBUG=madvdontneed=1'
        . ' HTTPS_PROXY= HTTP_PROXY= ALL_PROXY='
        . ' https_proxy= http_proxy= all_proxy='
        . ' NO_PROXY=127.0.0.1,localhost no_proxy=127.0.0.1,localhost';

    $pid = spawn_cmd(
        $env . ' ' . escapeshellarg($bin) . ' -config ' . escapeshellarg($cfg),
        $dir . '/opencode2api.stdout.log'
    );
    if ($pid === null) {
        return ['ok' => false, 'reason' => 'could not spawn opencode2api'];
    }
    @file_put_contents($pidFile, $pid . "\n");
    manifest_set('opencode2api', $pid);
    zlog('opencode2api pid=' . $pid . ' proxies=' . count(live_ports()));

    if (!wait_port($port, 120, 250000)) {
        return ['ok' => false, 'reason' => "opencode2api (pid {$pid}) never listened on {$port}"];
    }

    $deadline = microtime(true) + 45.0;
    $last = 'no /healthz reply';
    while (microtime(true) < $deadline) {
        $h = gateway_http($port, '/healthz', 'GET', null, [], 3.0);
        $last = 'http ' . $h['status'];
        if ($h['status'] === 200 && is_array($h['json'])) {
            $ready = !isset($h['json']['ready']) || $h['json']['ready'] !== false;
            if ($ready) {
                @file_put_contents($dir . '/run-id', bin2hex(random_bytes(8)) . "\n");
                zlog('opencode2api /healthz ready');
                return ['ok' => true, 'pid' => $pid];
            }
        }
        usleep(500000);
    }
    return ['ok' => false, 'reason' => "opencode2api never became ready: {$last}"];
}

// ---------------------------------------------------------------------------
// Probe State & Chat Probe
// ---------------------------------------------------------------------------

function read_probe_state(): array
{
    return read_json_file(state_dir() . '/probe.json', [
        'ok' => false,
        'state' => 'unknown',
        'lastAt' => 0,
        'lastStatus' => 0,
        'consecutiveLimited' => 0,
        'consecutive429' => 0,
        'up429' => 0,
    ]);
}

function write_probe_state(array $state): void
{
    write_json_file(state_dir() . '/probe.json', $state);
}

function mark_probe_limited(int $status, string $reason = ''): void
{
    $lock = @fopen(state_dir() . '/probe.lock', 'c');
    if ($lock !== false) {
        @flock($lock, LOCK_EX);
    }
    try {
        $s = read_probe_state();
        $s['ok'] = false;
        $s['state'] = 'limited';
        $s['lastStatus'] = $status;
        $s['lastServedAt'] = time();
        $s['lastServedStatus'] = $status;
        if ($reason !== '') {
            $s['lastError'] = substr($reason, 0, 200);
        }
        $s['consecutive429'] = (int) ($s['consecutive429'] ?? 0) + 1;
        $s['consecutiveLimited'] = $s['consecutive429'];
        $s['up429'] = (int) ($s['up429'] ?? 0) + 1;
        write_probe_state($s);
    } finally {
        if ($lock !== false) {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function mark_probe_ok(int $status = 200): void
{
    $lock = @fopen(state_dir() . '/probe.lock', 'c');
    if ($lock !== false) {
        @flock($lock, LOCK_EX | LOCK_NB);
    }
    try {
        $s = read_probe_state();
        $s['ok'] = true;
        $s['state'] = 'ok';
        $s['lastStatus'] = $status;
        $s['lastOkAt'] = time();
        $s['consecutiveLimited'] = 0;
        $s['consecutive429'] = 0;
        write_probe_state($s);
    } finally {
        if ($lock !== false) {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function probe_chat(float $timeout = 30.0): array
{
    if (!port_open(zen_port())) {
        return ['ok' => false, 'status' => 0, 'error' => 'gateway not listening', 'body' => ''];
    }
    $body = json_encode([
        'model' => setting('PROBE_MODEL', 'deepseek-v4.1-flash-free'),
        'messages' => [['role' => 'user', 'content' => 'reply ok']],
        'max_tokens' => 8,
        'stream' => false,
    ], JSON_UNESCAPED_UNICODE);
    $r = gateway_http(
        zen_port(),
        '/v1/chat/completions',
        'POST',
        (string) $body,
        ['Content-Type: application/json', 'Authorization: Bearer ' . local_key()],
        $timeout
    );
    $hasChoices = $r['status'] === 200 && strpos((string) $r['body'], '"choices"') !== false;
    return [
        'ok' => $hasChoices,
        'status' => $r['status'],
        'error' => $r['error'],
        'body' => substr((string) $r['body'], 0, 300),
    ];
}

// ---------------------------------------------------------------------------
// Maintenance Worker Actions (--maint-worker --action=...)
// ---------------------------------------------------------------------------

function maint_worker_spawn(string $action, array $extraArgs = []): bool
{
    if (!can_spawn()) {
        return false;
    }
    ensure_dirs();
    $php = find_php_cli();
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg(__FILE__)
        . ' --maint-worker --action=' . escapeshellarg($action);
    foreach ($extraArgs as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $cmd .= ' >> ' . escapeshellarg(state_dir() . '/maint-worker.log') . ' 2>&1 &';
    @exec($cmd);
    return true;
}

function boot_fast(): array
{
    ensure_dirs();
    $dir = state_dir();
    reap_orphans();
    gc_disk();
    ensure_usque();
    ensure_opencode2api();

    $w0 = start_usque_slot(0, false);
    if (!$w0['ok']) {
        return ['ok' => false, 'stage' => 'usque-0', 'reason' => $w0['reason'] ?? 'usque-0 failed'];
    }
    $gw = start_gateway();
    if (!$gw['ok']) {
        return ['ok' => false, 'stage' => 'gateway', 'reason' => $gw['reason'] ?? 'gateway failed'];
    }

    @file_put_contents($dir . '/boot.done', date('c') . "\n");
    zlog('boot_fast complete: usque-0 + opencode2api ready');
    maint_worker_spawn('warmup');
    return ['ok' => true, 'stage' => 'ready', 'slot0' => $w0, 'gateway' => $gw];
}

function maint_warmup(float $deadline): array
{
    $n = live_tunnel_count();
    $interval = reg_interval_sec();
    $results = [];

    for ($i = 0; $i < $n; $i++) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $ports = live_ports();
        if (isset($ports[$i]) && port_open($ports[$i])) {
            continue;
        }
        if (dup_breaker_paused() && !@is_file(live_config_path($i)) && count(standby_files()) === 0) {
            $results['live-' . $i] = ['ok' => false, 'reason' => 'dup-breaker-paused'];
            continue;
        }
        $results['live-' . $i] = start_usque_slot($i, false);
        if ($i < $n - 1 && microtime(true) + $interval < $deadline) {
            sleep($interval);
        }
    }

    // Replenish standby pool up to USQUE_POOL_SIZE
    $target = standby_pool_size();
    for ($k = 0; $k < $target; $k++) {
        if (microtime(true) >= $deadline || count(standby_files()) >= $target || dup_breaker_paused()) {
            break;
        }
        $r = replenish_standby_one();
        $results['standby-' . $k] = $r;
        if (!empty($r['skipped']) && $r['skipped'] === 'interval-wait') {
            $rem = min(reg_interval_sec(), (int) max(1, $deadline - microtime(true)));
            if ($rem > 0) {
                sleep($rem);
                $results['standby-' . $k] = replenish_standby_one();
            }
        }
    }
    return ['ok' => true, 'action' => 'warmup', 'results' => $results];
}

function maint_recover(float $deadline, int $targetSlot = -1): array
{
    if (dup_breaker_paused()) {
        zlog('recover skipped: dup-prefix circuit breaker active');
        return ['ok' => false, 'action' => 'recover', 'reason' => 'dup-breaker-paused'];
    }
    $n = live_tunnel_count();
    if ($targetSlot < 0 || $targetSlot >= $n) {
        // Pick oldest live slot so we rotate round-robin without touching healthy ones.
        $ps = read_pool_state();
        $oldestSlot = 0;
        $oldestTs = PHP_INT_MAX;
        for ($i = 0; $i < $n; $i++) {
            $ts = (int) ($ps['slots'][$i]['startedAt'] ?? 0);
            if ($ts < $oldestTs) {
                $oldestTs = $ts;
                $oldestSlot = $i;
            }
        }
        $targetSlot = $oldestSlot;
    }

    zlog("recover: swapping burned usque-{$targetSlot} (keeping opencode2api alive)");
    $swap = start_usque_slot($targetSlot, true);

    if (!port_open(zen_port())) {
        start_gateway();
    }

    // Progressive-backoff chat probe: 5s -> 15s -> 30s until real 200 with "choices"
    $delays = [5, 15, 30];
    $lastProbe = ['ok' => false, 'status' => 0];
    foreach ($delays as $d) {
        if (microtime(true) >= $deadline) {
            break;
        }
        sleep(min($d, max(1, (int) ($deadline - microtime(true)))));
        $lastProbe = probe_chat(25.0);
        if ($lastProbe['ok']) {
            mark_probe_ok(200);
            zlog("recover: chat probe succeeded (200 with choices) after swapping usque-{$targetSlot}");
            return ['ok' => true, 'action' => 'recover', 'slot' => $targetSlot, 'swap' => $swap, 'probe' => $lastProbe];
        }
        zlog('recover: probe status=' . $lastProbe['status'] . ' retrying...');
    }

    $s = read_probe_state();
    $s['ok'] = false;
    $s['state'] = $lastProbe['status'] === 429 || $lastProbe['status'] === 503 ? 'limited' : 'error';
    $s['lastAt'] = time();
    $s['lastStatus'] = $lastProbe['status'];
    $s['lastError'] = $lastProbe['error'];
    $s['lastBody'] = $lastProbe['body'];
    write_probe_state($s);
    return ['ok' => false, 'action' => 'recover', 'slot' => $targetSlot, 'swap' => $swap, 'probe' => $lastProbe];
}

function maint_probe(): array
{
    $s = read_probe_state();
    $s['lastAt'] = time();
    $s['state'] = 'probing';
    write_probe_state($s);

    $r = probe_chat(30.0);
    if ($r['ok']) {
        mark_probe_ok(200);
        return ['ok' => true, 'status' => 200];
    }
    mark_probe_limited((int) ($r['status'] ?: 503), (string) ($r['error'] ?: $r['body']));
    return ['ok' => false, 'status' => $r['status']];
}

function run_maint_worker(string $action, array $argv): int
{
    @set_time_limit(MAINT_MAX_SEC + 15);
    if (function_exists('pcntl_alarm')) {
        @pcntl_alarm(MAINT_MAX_SEC);
    }
    ensure_dirs();
    $dir = state_dir();
    $lock = @fopen($dir . '/maint.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        echo json_encode(['ok' => false, 'reason' => 'maint-worker already running']) . "\n";
        return 0;
    }

    @file_put_contents($dir . '/pids/maint.pid', getmypid() . "\n");
    manifest_set('maint', getmypid());
    $deadline = microtime(true) + (MAINT_MAX_SEC - 10);

    try {
        reap_orphans();
        gc_disk();

        $slotArg = -1;
        foreach ($argv as $a) {
            if (strpos($a, '--slot=') === 0) {
                $slotArg = (int) substr($a, 7);
            }
        }

        if ($action === 'boot') {
            $res = boot_fast();
        } elseif ($action === 'warmup') {
            $res = maint_warmup($deadline);
        } elseif ($action === 'recover') {
            $res = maint_recover($deadline, $slotArg);
        } elseif ($action === 'rotate') {
            $res = maint_recover($deadline, $slotArg);
        } elseif ($action === 'probe') {
            $res = maint_probe();
        } elseif ($action === 'gc') {
            $res = ['ok' => true, 'action' => 'gc', 'mem' => collect_memory_summary()];
        } else {
            $res = ['ok' => false, 'reason' => 'unknown action: ' . $action];
        }
        echo json_encode($res, JSON_UNESCAPED_SLASHES) . "\n";
        return !empty($res['ok']) ? 0 : 1;
    } finally {
        manifest_remove('maint');
        @unlink($dir . '/pids/maint.pid');
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && in_array('--maint-worker', $argv, true)) {
    $action = 'boot';
    foreach ($argv as $a) {
        if (strpos($a, '--action=') === 0) {
            $action = substr($a, 9);
        }
    }
    exit(run_maint_worker($action, $argv));
}

// ---------------------------------------------------------------------------
// HTTP Helpers & Auth
// ---------------------------------------------------------------------------

function boot_async(): void
{
    $dir = state_dir();
    $marker = $dir . '/boot.attempt';
    if (@is_file($marker) && (time() - (int) @filemtime($marker)) < 30) {
        return;
    }
    @touch($marker);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    if (!maint_worker_spawn('boot')) {
        boot_fast();
    }
}

function probe_heartbeat(): void
{
    $interval = (int) setting('PROBE_CHAT_INTERVAL_SEC', '900');
    if ($interval <= 0) {
        return;
    }
    $s = read_probe_state();
    $stale = ($s['state'] ?? '') === 'probing' && (time() - (int) ($s['lastAt'] ?? 0)) > 120;
    if (!$stale && !empty($s['lastAt']) && (time() - (int) $s['lastAt']) < max(60, $interval)) {
        return;
    }
    maint_worker_spawn('probe');
}

function node_run_id(): string
{
    $f = state_dir() . '/run-id';
    $id = @is_file($f) ? trim((string) @file_get_contents($f)) : '';
    if ($id === '') {
        $id = bin2hex(random_bytes(8));
        @file_put_contents($f, $id . "\n");
    }
    return $id;
}

function uptime_sec(): int
{
    $f = state_dir() . '/boot.done';
    $t = @is_file($f) ? (int) @filemtime($f) : 0;
    return $t > 0 ? max(0, time() - $t) : 0;
}

function public_url(): string
{
    $pinned = setting('PUBLIC_URL', '');
    if ($pinned !== '') {
        return rtrim($pinned, '/');
    }
    $host = (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        return '';
    }
    $proto = (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? 'https');
    return $proto . '://' . $host;
}

function mgmt_token(): string
{
    $envToken = setting('NODE_TOKEN', '');
    if ($envToken !== '') {
        return $envToken;
    }
    $file = state_dir() . '/node-token';
    if (@is_file($file)) {
        $saved = trim((string) @file_get_contents($file));
        if ($saved !== '') {
            return $saved;
        }
    }
    $generated = bin2hex(random_bytes(24));
    @file_put_contents($file, $generated . "\n");
    @chmod($file, 0600);
    return $generated;
}

function mgmt_authorized(): bool
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $alt = (string) ($_SERVER['HTTP_X_ZEN_NODE_TOKEN'] ?? '');
    $got = stripos($header, 'bearer ') === 0 ? trim(substr($header, 7)) : trim($alt);
    if ($got === '') {
        return false;
    }
    $candidates = [mgmt_token()];
    $file = state_dir() . '/node-token';
    if (@is_file($file)) {
        $saved = trim((string) @file_get_contents($file));
        if ($saved !== '') {
            $candidates[] = $saved;
        }
    }
    foreach ($candidates as $want) {
        if (hash_equals($want, $got)) {
            return true;
        }
    }
    return false;
}

function mgmt_json(int $code, array $payload): void
{
    http_response_code($code);
    header('content-type: application/json; charset=utf-8');
    header('cache-control: no-store');
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
}

function tail_file(string $path, int $lines): array
{
    if (!@is_file($path)) {
        return [];
    }
    $size = @filesize($path) ?: 0;
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return [];
    }
    fseek($fp, max(0, $size - 32768));
    $data = (string) fread($fp, 32768);
    fclose($fp);
    $all = preg_split('/\R/', $data);
    return array_slice($all, -max(1, $lines));
}

// ---------------------------------------------------------------------------
// HTTP Router
// ---------------------------------------------------------------------------

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$qpos = strpos($uri, '?');
$path = $qpos === false ? $uri : substr($uri, 0, $qpos);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$zenPort = zen_port();
$ports = live_ports();

if ($path === '/health') {
    header('content-type: application/json; charset=utf-8');
    header('cache-control: no-store');

    $gwUp = port_open($zenPort);
    $pool = pool_summary();
    $h = $gwUp ? gateway_http($zenPort, '/healthz', 'GET', null, [], 3.0) : null;
    $gwJson = is_array($h) && is_array($h['json']) ? $h['json'] : null;
    $gwReady = $gwJson !== null && $h['status'] === 200
        && (!isset($gwJson['ready']) || $gwJson['ready'] !== false);
    $probe = read_probe_state();
    $mem = collect_memory_summary();

    if (!$gwReady || $pool['liveUp'] < 1) {
        http_response_code(503);
        echo json_encode([
            'ok' => false,
            'build' => RELAY_BUILD,
            'status' => !$gwReady ? 'down' : 'tunnel-down',
            'ready' => false,
            'run_id' => node_run_id(),
            'egress_ip' => null,
            'egress_ip6' => null,
            'gateway' => [
                'name' => 'opencode2api',
                'version' => $gwJson['version'] ?? O2A_VERSION,
                'ready' => $gwReady,
                'warp' => false,
            ],
            'pool' => $pool,
            'mem' => $mem,
            'probe' => $probe,
            'templateType' => setting('PANEL_TEMPLATE_TYPE', 'warp'),
            'version' => setting('PANEL_TEMPLATE_VERSION', '2026.12.15.1-usque-pool'),
            'stats' => ['up429' => (int) ($probe['up429'] ?? 0)],
        ], JSON_UNESCAPED_SLASHES);
        boot_async();
        return;
    }

    $eg = cached_egress();
    $keys = is_array($gwJson['keys'] ?? null) ? $gwJson['keys'] : [];
    echo json_encode([
        'ok' => true,
        'build' => RELAY_BUILD,
        'status' => 'running',
        'ready' => true,
        'run_id' => node_run_id(),
        'egress_ip' => ($eg['ip'] ?? '') !== '' ? $eg['ip'] : null,
        'egress_ip6' => ($eg['ip6'] ?? '') !== '' ? $eg['ip6'] : null,
        'gateway' => [
            'name' => 'opencode2api',
            'version' => $gwJson['version'] ?? O2A_VERSION,
            'ready' => true,
            'warp' => false,
            'anonymous' => (bool) ($keys['anonymous'] ?? true),
            'zen_keys' => (int) ($keys['zen'] ?? 0),
            'go_keys' => (int) ($keys['go'] ?? 0),
            'models' => $gwJson['models'] ?? null,
        ],
        'pool' => $pool,
        'mem' => $mem,
        'probe' => $probe,
        'templateType' => setting('PANEL_TEMPLATE_TYPE', 'warp'),
        'version' => setting('PANEL_TEMPLATE_VERSION', '2026.12.15.1-usque-pool'),
        'uptime_sec' => uptime_sec(),
        'stats' => ['up429' => (int) ($probe['up429'] ?? 0)],
    ], JSON_UNESCAPED_SLASHES);
    probe_heartbeat();
    return;
}

if (strncmp($path, '/_zen/node/v1/', 14) === 0) {
    $action = substr($path, 14);
    if (!mgmt_authorized()) {
        mgmt_json(401, [
            'error' => 'unauthorized',
            'hint' => 'Authorization: Bearer <NODE_TOKEN>',
        ]);
        return;
    }

    if ($action === 'manifest') {
        mgmt_json(200, [
            'apiVersion' => '1',
            'kind' => 'zen-node',
            'nodeId' => setting('NODE_ID', 'php-usque-pool-1'),
            'templateType' => setting('PANEL_TEMPLATE_TYPE', 'warp'),
            'version' => setting('PANEL_TEMPLATE_VERSION', '2026.12.15.1-usque-pool'),
            'publicUrl' => public_url(),
            'capabilities' => ['start', 'stop', 'restart', 'rotate', 'reload', 'logs'],
            'healthPath' => '/health',
            'dataPath' => '/v1',
            'engine' => 'opencode2api',
        ]);
        return;
    }

    if ($action === 'status') {
        $gwUp = port_open($zenPort);
        $h = $gwUp ? gateway_http($zenPort, '/healthz', 'GET', null, [], 3.0) : null;
        $gwJson = is_array($h) && is_array($h['json']) ? $h['json'] : null;
        $eg = cached_egress();
        $pool = pool_summary();
        mgmt_json(200, [
            'nodeId' => setting('NODE_ID', 'php-usque-pool-1'),
            'templateType' => setting('PANEL_TEMPLATE_TYPE', 'warp'),
            'version' => setting('PANEL_TEMPLATE_VERSION', '2026.12.15.1-usque-pool'),
            'build' => RELAY_BUILD,
            'phase' => ($gwUp && $pool['liveUp'] > 0) ? 'running' : 'down',
            'alive' => [
                'gateway' => $gwUp,
                'warp' => $pool['liveUp'] > 0,
            ],
            'egress' => [
                'ip' => $eg['ip'] ?? '',
                'ip6' => $eg['ip6'] ?? '',
                'hostIp' => '',
            ],
            'gateway' => $gwJson ? [
                'version' => $gwJson['version'] ?? O2A_VERSION,
                'ready' => $gwJson['ready'] ?? null,
                'keys' => $gwJson['keys'] ?? null,
            ] : null,
            'pool' => $pool,
            'mem' => collect_memory_summary(),
            'probe' => read_probe_state(),
        ]);
        return;
    }

    if ($action === 'logs') {
        $lines = max(1, min(2000, (int) ($_GET['tail'] ?? 200)));
        $dir = state_dir();
        $files = ['php-node.log', 'maint-worker.log', 'opencode2api.log', 'opencode2api.stdout.log'];
        for ($i = 0; $i < live_tunnel_count(); $i++) {
            $files[] = "usque-{$i}.log";
        }
        $out = '';
        foreach ($files as $f) {
            $out .= "===== {$f} =====\n";
            $tail = tail_file($dir . '/' . $f, $lines);
            $out .= ($tail ? implode("\n", $tail) : '(missing)') . "\n\n";
        }
        header('content-type: text/plain; charset=utf-8');
        header('cache-control: no-store');
        echo $out;
        return;
    }

    if ($method === 'POST' && $action === 'stop') {
        stop_gateway();
        for ($i = 0; $i < live_tunnel_count(); $i++) {
            stop_usque_slot($i);
        }
        @unlink(state_dir() . '/boot.done');
        mgmt_json(200, ['ok' => true, 'phase' => 'stopped']);
        return;
    }

    if ($method === 'POST' && $action === 'restart') {
        stop_gateway();
        for ($i = 0; $i < live_tunnel_count(); $i++) {
            stop_usque_slot($i);
        }
        @unlink(state_dir() . '/boot.done');
        @touch(state_dir() . '/boot.attempt');
        $spawned = maint_worker_spawn('boot');
        mgmt_json(200, ['ok' => true, 'boot' => 'worker:' . ($spawned ? 'spawned' : 'inline')]);
        return;
    }

    if ($method === 'POST' && ($action === 'start' || $action === 'reload')) {
        @touch(state_dir() . '/boot.attempt');
        $spawned = maint_worker_spawn('boot');
        mgmt_json(200, ['ok' => true, 'boot' => 'worker:' . ($spawned ? 'spawned' : 'inline')]);
        return;
    }

    if ($method === 'POST' && $action === 'rotate') {
        $extra = [];
        if (isset($_GET['slot']) && is_numeric($_GET['slot'])) {
            $extra[] = '--slot=' . (int) $_GET['slot'];
        }
        $spawned = maint_worker_spawn('rotate', $extra);
        mgmt_json(200, ['ok' => true, 'rotate' => 'worker:' . ($spawned ? 'spawned' : 'inline')]);
        return;
    }

    mgmt_json(404, ['error' => 'unknown action', 'action' => $action]);
    return;
}

if ($path === '/healthz') {
    header('content-type: application/json; charset=utf-8');
    header('cache-control: no-store');
    $gwUp = port_open($zenPort);
    $pool = pool_summary();
    $ok = $gwUp && $pool['liveUp'] > 0;
    echo json_encode([
        'ok' => $ok,
        'build' => RELAY_BUILD,
        'role' => 'php-node',
        'engine' => 'opencode2api',
        'gateway' => $gwUp ? 'up' : 'down',
        'warp' => $pool['liveUp'] > 0 ? 'up' : 'down',
        'pool' => $pool,
    ], JSON_UNESCAPED_SLASHES);
    if (!$ok) {
        boot_async();
    } else {
        probe_heartbeat();
    }
    return;
}

if ($path === '/status') {
    header('content-type: application/json; charset=utf-8');
    header('cache-control: no-store');
    $dir = state_dir();
    $gwUp = port_open($zenPort);
    $h = $gwUp ? gateway_http($zenPort, '/healthz', 'GET', null, [], 3.0) : null;
    $health = is_array($h) ? ($h['json'] ?? null) : null;
    $eg = cached_egress();
    $pool = pool_summary();

    echo json_encode([
        'php' => PHP_VERSION,
        'build' => RELAY_BUILD,
        'can_spawn' => can_spawn(),
        'ports' => ['zen' => $zenPort, 'warp' => $ports],
        'alive' => [
            'gateway' => $gwUp,
            'warp' => $pool['liveUp'] > 0,
        ],
        'pool' => $pool,
        'mem' => collect_memory_summary(),
        'gateway' => [
            'name' => 'opencode2api',
            'version' => is_array($health) ? ($health['version'] ?? O2A_VERSION) : O2A_VERSION,
            'ready' => is_array($health) ? ($health['ready'] ?? null) : null,
            'proxies' => is_array($health) ? ($health['proxies'] ?? null) : null,
        ],
        'egress' => [
            'ip' => $eg['ip'] ?? '',
            'ip6' => $eg['ip6'] ?? '',
        ],
        'probe' => read_probe_state(),
        'binaries' => binaries_state(),
        'mgmt' => [
            'manifest' => '/_zen/node/v1/manifest',
            'templateType' => setting('PANEL_TEMPLATE_TYPE', 'warp'),
            'version' => setting('PANEL_TEMPLATE_VERSION', '2026.12.15.1-usque-pool'),
            'nodeId' => setting('NODE_ID', 'php-usque-pool-1'),
            'token' => setting('HIDE_MGMT_TOKEN', '0') === '1' ? '(hidden)' : mgmt_token(),
        ],
        'stateDir' => $dir,
        'booted' => @is_file($dir . '/boot.done'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    probe_heartbeat();
    return;
}

if ($path === '/log') {
    header('content-type: text/plain; charset=utf-8');
    $dir = state_dir();
    $files = ['php-node.log', 'maint-worker.log', 'opencode2api.log', 'opencode2api.stdout.log'];
    for ($i = 0; $i < live_tunnel_count(); $i++) {
        $files[] = "usque-{$i}.log";
    }
    foreach ($files as $f) {
        echo "===== {$f} =====\n";
        $tail = tail_file($dir . '/' . $f, 120);
        echo ($tail ? implode("\n", $tail) : '(missing)') . "\n\n";
    }
    return;
}

if ($path === '/v1' || strncmp($path, '/v1/', 4) === 0) {
    $anyTunnelUp = false;
    foreach ($ports as $p) {
        if (port_open($p)) {
            $anyTunnelUp = true;
            break;
        }
    }
    if (!port_open($zenPort) || !$anyTunnelUp) {
        boot_async();
        $deadline = time() + 20;
        while (time() < $deadline) {
            $anyUp = false;
            foreach ($ports as $p) {
                if (port_open($p)) {
                    $anyUp = true;
                    break;
                }
            }
            if (port_open($zenPort) && $anyUp) {
                $anyTunnelUp = true;
                break;
            }
            sleep(1);
        }
        if (!port_open($zenPort) || !$anyTunnelUp) {
            http_response_code(503);
            header('content-type: application/json; charset=utf-8');
            header('X-Zen-Template: php-usque-pool');
            header('X-Zen-Quota-Exhausted: 0');
            header('X-Zen-Lane-Paused: 1');
            echo json_encode([
                'error' => 'node is not up',
                'hint' => 'boot running in detached maint-worker; GET /health',
            ], JSON_UNESCAPED_SLASHES);
            return;
        }
    }

    $body = file_get_contents('php://input');
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    $target = $path . ($qs !== '' ? '?' . $qs : '');

    $fp = @fsockopen('127.0.0.1', $zenPort, $errno, $errstr, 10);
    if ($fp === false) {
        http_response_code(502);
        header('content-type: application/json; charset=utf-8');
        header('X-Zen-Template: php-usque-pool');
        header('X-Zen-Quota-Exhausted: 0');
        header('X-Zen-Lane-Paused: 1');
        echo json_encode(['error' => 'connect failed', 'detail' => $errstr]);
        return;
    }
    stream_set_timeout($fp, 600);

    $hdrs = ["{$method} {$target} HTTP/1.0", 'Host: 127.0.0.1'];
    if (($ct = $_SERVER['CONTENT_TYPE'] ?? '') !== '') {
        $hdrs[] = 'Content-Type: ' . $ct;
    }
    if (($accept = $_SERVER['HTTP_ACCEPT'] ?? '') !== '') {
        $hdrs[] = 'Accept: ' . $accept;
    }
    // Forward session correlation headers; never forward client Authorization.
    foreach ([
        'HTTP_X_OPENCODE_SESSION' => 'X-Opencode-Session',
        'HTTP_X_OPENCODE_SESSION_ID' => 'X-Opencode-Session-Id',
        'HTTP_SESSION_ID' => 'Session_id',
        'HTTP_CONVERSATION_ID' => 'Conversation-Id',
    ] as $srvKey => $hdrName) {
        $val = trim((string) ($_SERVER[$srvKey] ?? ''));
        if ($val !== '') {
            $hdrs[] = $hdrName . ': ' . $val;
        }
    }
    $hdrs[] = 'Authorization: Bearer ' . local_key();
    if (is_string($body) && $body !== '') {
        $hdrs[] = 'Content-Length: ' . strlen($body);
    }
    $hdrs[] = 'Connection: close';
    fwrite($fp, implode("\r\n", $hdrs) . "\r\n\r\n");
    if (is_string($body) && $body !== '') {
        fwrite($fp, $body);
    }

    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @ob_implicit_flush(true);

    $sentHead = false;
    $upstreamStatus = 0;
    $buf = '';
    $tail = '';
    $detectedLimit = false;
    $detectedLanePause = false;
    $sseRegex = '/(?:FreeUsageLimitError|upstream stream failed|"status"\s*:\s*429|rate[_\s-]?limit|usage\s+limit|free_tier_lane_paused|free_tier_ip_blocked)/i';
    $errRegex = '/(?:proxy_error|free_tier_lane_paused|free_tier_ip_blocked|all proxies are unavailable|all upstream attempts failed)/i';

    while (!feof($fp)) {
        $chunk = fread($fp, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf .= $chunk;
        if (!$sentHead) {
            $split = strpos($buf, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $head = substr($buf, 0, $split);
            $buf = substr($buf, $split + 4);
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', $head, $m)) {
                $upstreamStatus = (int) $m[1];
                http_response_code($upstreamStatus);
            }
            if (preg_match_all('#^([A-Za-z-]+):\s*(.+)$#m', $head, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $h) {
                    $n = strtolower($h[1]);
                    if (in_array($n, ['connection', 'transfer-encoding', 'content-length', 'keep-alive'], true)) {
                        continue;
                    }
                    header($h[1] . ': ' . $h[2]);
                }
            }
            header('X-Zen-Template: php-usque-pool');
            if ($upstreamStatus >= 200 && $upstreamStatus < 300) {
                header('X-Zen-Quota-Exhausted: 0');
                header('X-Zen-Lane-Paused: 0');
            } elseif ($upstreamStatus === 429) {
                header('X-Zen-Quota-Exhausted: 1');
                header('X-Zen-Lane-Paused: 0');
                $detectedLimit = true;
            } else {
                header('X-Zen-Quota-Exhausted: 0');
                header('X-Zen-Lane-Paused: ' . (($upstreamStatus === 502 || $upstreamStatus === 503) ? '1' : '0'));
            }
            $sentHead = true;
        }
        if ($buf !== '') {
            // Zero-delay 256-byte rolling-tail scan
            $scan = $tail . $buf;
            if ($upstreamStatus >= 200 && $upstreamStatus < 300) {
                if (!$detectedLimit && preg_match($sseRegex, $scan)) {
                    $detectedLimit = true;
                }
            } elseif ($upstreamStatus === 502 || $upstreamStatus === 503 || $upstreamStatus === 429) {
                if (!$detectedLanePause && preg_match($errRegex, $scan)) {
                    $detectedLanePause = true;
                }
            }
            $tail = strlen($scan) > 256 ? substr($scan, -256) : $scan;

            echo $buf;
            @flush();
            $buf = '';
        }
    }
    fclose($fp);

    if ($upstreamStatus === 429 || $detectedLimit || ($upstreamStatus === 503 && $detectedLanePause) || ($upstreamStatus === 502 && $detectedLanePause)) {
        $markCode = $upstreamStatus === 503 || $upstreamStatus === 502 ? $upstreamStatus : 429;
        zlog("upstream {$markCode} detected (status={$upstreamStatus}, sseMatch=" . ($detectedLimit ? '1' : '0') . ")");
        mark_probe_limited($markCode, $tail);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        maint_worker_spawn('recover');
    } elseif ($upstreamStatus >= 200 && $upstreamStatus < 300 && !$detectedLimit) {
        mark_probe_ok($upstreamStatus);
    }
    return;
}

if ($path === '/' || $path === '/index.php') {
    header('content-type: text/html; charset=utf-8');
    $gw = port_open($zenPort) ? 'running' : 'not started';
    $pool = pool_summary();
    echo "<!doctype html><meta charset=utf-8><title>zen-node (php-usque-pool)</title>"
        . "<style>body{font:14px/1.6 system-ui,sans-serif;margin:2rem;max-width:44rem}"
        . "code{background:#eee;padding:.1rem .3rem;border-radius:3px}"
        . "table{border-collapse:collapse}td{padding:.2rem 1rem .2rem 0}</style>"
        . "<h1>zen-node (php-usque-pool)</h1><table>"
        . "<tr><td>build</td><td><code>" . RELAY_BUILD . "</code></td></tr>"
        . "<tr><td>live tunnels</td><td><code>{$pool['liveUp']} / {$pool['liveTarget']}</code></td></tr>"
        . "<tr><td>standby pool</td><td><code>{$pool['standbyCount']} / {$pool['standbyTarget']}</code></td></tr>"
        . "<tr><td>gateway</td><td><code>{$gw}</code> 127.0.0.1:{$zenPort}</td></tr>"
        . "</table><p><a href=/health>/health</a> &middot; <a href=/status>/status</a>"
        . " &middot; <a href=/healthz>/healthz</a> &middot; <a href=/log>/log</a></p>";
    return;
}

http_response_code(404);
header('content-type: application/json; charset=utf-8');
echo json_encode(['error' => 'not found', 'path' => $path]);
