<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=UTF-8');

// === Constants ===
const SECRET_KEY  = "SuperSecretKeyForMapKladScript123";   // must match Lua & other PHP
const USERS_FILE  = __DIR__ . '/users.json';
const KEYS_FILE   = __DIR__ . '/keys.json';
const RETRIES     = 3;
const RETRY_SLEEP = 50000; // microseconds

// === Helpers ===
function xorCipher(string $key, string $data): string {
    $out = '';
    for ($i = 0, $klen = strlen($key), $dlen = strlen($data); $i < $dlen; ++$i) {
        $out .= $data[$i] ^ $key[$i % $klen];
    }
    return $out;
}
function fail(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function readJsonWithRetry(string $path): array {
    $result = null;
    for ($i = 0; $i < RETRIES && $result === null; ++$i) {
        $json = @file_get_contents($path);
        if ($json === false) {
            if (!file_exists($path)) return [];
            usleep(RETRY_SLEEP);
            continue;
        }
        $data = json_decode($json, true);
        if (is_array($data)) {
            $result = $data;
        } else {
            usleep(RETRY_SLEEP);
        }
    }
    if ($result === null) fail(500, basename($path) . ' corrupted');
    return $result;
}
function saveJson(string $path, array $data): void {
    $tmp = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    file_put_contents($path, $tmp, LOCK_EX);
}

// === 1) Parse & validate client request ===
if (!isset($_POST['data'])) fail(400, 'No data field');

$raw = base64_decode($_POST['data'], true);
if ($raw === false) fail(400, 'Bad base64');

$req = json_decode(xorCipher(SECRET_KEY, $raw), true);
if (!$req) fail(400, 'Bad payload');

foreach (['key','code','salt','signature'] as $f) {
    if (!isset($req[$f]) || !is_string($req[$f])) fail(400, "Missing $f");
}
$hwid = strtolower(trim($req['key']));
$code = strtoupper(trim($req['code']));
$salt = $req['salt'];
$expSig = xorCipher(SECRET_KEY, $hwid . $code . $salt);
if (!hash_equals($expSig, $req['signature'])) fail(403, 'Signature mismatch');

$now = time();

// === 2) Load keys and users ===
$keys  = readJsonWithRetry(KEYS_FILE);          // array of key entries
$users = readJsonWithRetry(USERS_FILE);         // dict: hwid => { nickname, expires, type }

// Find the key entry
$foundIndex = null;
$keyEntry = null;
for ($i = 0, $n = count($keys); $i < $n; $i++) {
    $k = $keys[$i];
    if (isset($k['code']) && strtoupper($k['code']) === $code) {
        $foundIndex = $i;
        $keyEntry = $k;
        break;
    }
}

if ($foundIndex === null) {
    $reply = ['status' => 'INVALID'];
} else {
    if (!empty($keyEntry['used'])) {
        if (!empty($keyEntry['used_by_hwid']) && strtolower($keyEntry['used_by_hwid']) === $hwid) {
            $existing = $users[$hwid] ?? null;
            $expires = 0;
            if ($existing && isset($existing['expires']) && $existing['expires'] !== 'never') {
                $expires = (int)$existing['expires'];
            }
            $reply = [
                'status'   => 'ALREADY',
                'plan_id'  => $keyEntry['plan_id'] ?? 'unknown',
                'expires'  => ($existing && $existing['expires'] === 'never') ? 0 : $expires,
                'nickname' => $existing['nickname'] ?? 'User'
            ];
        } else {
            $reply = ['status' => 'USED'];
        }
    } else {
        $planId   = $keyEntry['plan_id'] ?? 'full';
        $forever  = !empty($keyEntry['forever']);
        $days     = $forever ? 0 : max(1, (int)($keyEntry['duration_days'] ?? 30));

        $currentUser = $users[$hwid] ?? null;
        $nickname    = $currentUser['nickname'] ?? ($req['nickname'] ?? 'User');
        if ($forever) {
            $expiresValue = 'never';
        } else {
            $base = $now;
            if ($currentUser && isset($currentUser['expires']) && $currentUser['expires'] !== 'never') {
                $base = max($base, (int)$currentUser['expires']);
            }
            $expiresValue = $base + $days * 86400;
        }

        $users[$hwid] = [
            'nickname' => $nickname,
            'expires'  => $expiresValue,
            'type'     => 'paid'
        ];

        $keyEntry['used'] = true;
        $keyEntry['used_by_hwid'] = $hwid;
        $keyEntry['used_at'] = $now;
        $keys[$foundIndex] = $keyEntry;

        saveJson(USERS_FILE, $users);
        saveJson(KEYS_FILE, $keys);

        $reply = [
            'status'   => 'OK',
            'plan_id'  => $planId,
            'expires'  => $forever ? 0 : (int)$expiresValue,
            'nickname' => $nickname
        ];
    }
}

// === 3) Encrypt & send response ===
echo json_encode([
    'response' => base64_encode(
        xorCipher(SECRET_KEY, json_encode($reply, JSON_UNESCAPED_UNICODE))
    )
], JSON_UNESCAPED_UNICODE);
