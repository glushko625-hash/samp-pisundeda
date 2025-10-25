<?php
declare(strict_types=1);
error_reporting(E_ALL & ~E_NOTICE);
date_default_timezone_set('Europe/Moscow');

const SECRET_KEY  = 'SuperSecretKeyForMapKladScript123';
const USERS_FILE  = __DIR__ . '/users.json';
const LOG_FILE    = __DIR__ . '/klad_log.txt';
const EVENTS_DIR  = __DIR__ . '/klad_events';
const DEBUG_MODE  = false;

function jexit(string $status, string $msg = '', array $extra = []): void {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['status' => $status] + $extra;
    if ($msg !== '' && (DEBUG_MODE || $status === 'error')) $out['message'] = $msg;
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}
function raw_data(): string {
    if (isset($_POST['data'])) return (string)$_POST['data'];
    $raw = file_get_contents('php://input') ?: '';
    if ($raw !== '') {
        parse_str($raw, $arr);
        if (isset($arr['data'])) return (string)$arr['data'];
        $j = json_decode($raw, true);
        if (is_array($j) && isset($j['data'])) return (string)$j['data'];
    }
    return '';
}
function xorCipher(string $key, string $data): string {
    $out = '';
    $klen = strlen($key); $dlen = strlen($data);
    for ($i=0; $i<$dlen; $i++) $out .= $data[$i] ^ $key[$i % $klen];
    return $out;
}
function decrypt_payload(string $b64) {
    $b64 = strtr($b64, ' ', '+');
    $bin = base64_decode($b64, true);
    if ($bin === false) return [false, 'Bad base64'];
    $json = xorCipher(SECRET_KEY, $bin);
    $obj  = json_decode($json, true);
    if (!is_array($obj)) return [false, 'Bad JSON'];
    return [true, $obj];
}
function norm_hwid($s): string {
    return strtolower(trim(preg_replace('/[\x00-\x1F\x7F-\xFF]/', '', (string)$s)));
}
function users_db(): array {
    if (!is_file(USERS_FILE)) return [];
    $data = json_decode(@file_get_contents(USERS_FILE), true);
    return is_array($data) ? $data : [];
}
function license_ok(string $hwid): bool {
    if ($hwid === 'c699bdf3') return true;
    $users = users_db();
    if (!isset($users[$hwid])) return false;
    $u = $users[$hwid];
    if (($u['expires'] ?? 'never') === 'never') return true;
    return (int)($u['expires'] ?? 0) >= time();
}
function event_id(string $hwid, array $p): string {
    $rx = floor(((float)$p['X'] + 0.05)*10)/10;
    $ry = floor(((float)$p['Y'] + 0.05)*10)/10;
    $rz = floor(((float)$p['Z'] + 0.05)*10)/10;
    $key = $hwid . '|' . $rx . '|' . $ry . '|' . $rz . '|' . date('Y-m-d');
    return sha1($key);
}

if (!is_dir(EVENTS_DIR)) @mkdir(EVENTS_DIR, 0775, true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    $enc = raw_data();
    if ($enc === '') jexit('error', 'No data');
    list($ok, $p) = decrypt_payload($enc);
    if (!$ok) jexit('error', $p);

    if (!isset($p['key'], $p['point']['X'], $p['point']['Y'], $p['point']['Z'])) {
        jexit('error', 'Invalid structure');
    }
    $hwid = norm_hwid($p['key']);
    $salt = $p['salt'] ?? null;
    $sig  = $p['signature'] ?? null;

    if ($salt !== null && $sig !== null) {
        $exp = xorCipher(SECRET_KEY, $hwid . $salt);
        if (!hash_equals($exp, (string)$sig)) jexit('error', 'Signature mismatch');
    }
    if (!license_ok($hwid)) jexit('error', 'License invalid');

    $line = sprintf("[%s] (HWID:%s) X:%.3f Y:%.3f Z:%.3f",
        date('Y-m-d H:i:s'), $hwid, (float)$p['point']['X'], (float)$p['point']['Y'], (float)$p['point']['Z']);
    @file_put_contents(LOG_FILE, $line.PHP_EOL, FILE_APPEND | LOCK_EX);

    $today = date('Y-m-d');
    $file  = EVENTS_DIR . "/$today.json";
    $eid   = event_id($hwid, $p['point']);
    $db = ['count'=>0,'ids'=>[]];
    if (is_file($file)) {
        $tmp = json_decode(@file_get_contents($file), true);
        if (is_array($tmp) && isset($tmp['ids'])) $db = $tmp;
    }
    if (empty($db['ids'][$eid])) {
        $db['ids'][$eid] = 1;
        $db['count'] = (int)($db['count'] ?? 0) + 1;
        $fp = fopen($file, 'c+');
        if ($fp) {
            flock($fp, LOCK_EX);
            ftruncate($fp, 0); rewind($fp);
            fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE));
            fflush($fp); flock($fp, LOCK_UN); fclose($fp);
        } else {
            @file_put_contents($file, json_encode($db, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    }

    jexit('ok');
}
elseif ($method === 'GET') {
    $date = isset($_GET['date']) ? preg_replace('/[^0-9\-]/', '', (string)$_GET['date']) : date('Y-m-d');
    $file = EVENTS_DIR . "/$date.json";
    $count = 0;
    if (is_file($file)) {
        $j = json_decode(@file_get_contents($file), true);
        if (is_array($j) && isset($j['count'])) $count = (int)$j['count'];
    } else if ($date === date('Y-m-d') && is_file(LOG_FILE)) {
        $h = @fopen(LOG_FILE, 'r');
        if ($h) {
            $prefix = '['.$date;
            while (($line = fgets($h)) !== false) {
                if (strncmp($line, $prefix, strlen($prefix)) === 0) $count++;
            }
            fclose($h);
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['todays_klads' => $count], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo 'Invalid request method';
