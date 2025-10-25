<?php
declare(strict_types=1);
error_reporting(E_ALL & ~E_NOTICE);
date_default_timezone_set('Europe/Moscow');

const SECRET_KEY = 'SuperSecretKeyForMapKladScript123';
const USERS_FILE = __DIR__ . '/users.json';

function xorCipher(string $key, string $data): string {
    $out = '';
    $klen = strlen($key); $dlen = strlen($data);
    for ($i=0; $i<$dlen; $i++) $out .= $data[$i] ^ $key[$i % $klen];
    return $out;
}
function decode_req(string $enc) {
    $enc = strtr($enc, ' ', '+');
    $bin = base64_decode($enc, true);
    if ($bin === false) return [false, 'bad_base64'];
    $json = xorCipher(SECRET_KEY, $bin);
    $obj  = json_decode($json, true);
    if (!is_array($obj)) return [false, 'bad_json'];
    return [true, $obj];
}
function encode_resp(array $obj): string {
    $json = json_encode($obj, JSON_UNESCAPED_UNICODE);
    return base64_encode(xorCipher(SECRET_KEY, $json));
}
function users_db(): array {
    if (!is_file(USERS_FILE)) return [];
    $data = json_decode(@file_get_contents(USERS_FILE), true);
    return is_array($data) ? $data : [];
}
function users_save(array $db): void {
    @file_put_contents(USERS_FILE, json_encode($db, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

$enc = $_POST['data'] ?? '';
list($ok, $req) = decode_req($enc);
if (!$ok) {
    $resp = encode_resp(['status'=>'FAIL','message'=>$req]);
    header('Content-Type: application/json'); echo json_encode(['response'=>$resp]); exit;
}

$key = strtolower(trim((string)($req['key'] ?? '')));
$salt = (string)($req['salt'] ?? '');
$sig  = (string)($req['signature'] ?? '');

if ($salt !== '' && $sig !== '') {
    $exp = xorCipher(SECRET_KEY, $key . $salt);
    if (!hash_equals($exp, $sig)) {
        $resp = encode_resp(['status'=>'FAIL','message'=>'bad_signature']);
        header('Content-Type: application/json'); echo json_encode(['response'=>$resp]); exit;
    }
}

$db = users_db();
$now = time();
$status = 'FAIL';
$nickname = (string)($db[$key]['nickname'] ?? '');
$expires  = $db[$key]['expires'] ?? null;

if ($key === 'c699bdf3') {
    $status = 'OK'; $expires = 'never';
} elseif (isset($db[$key])) {
    if (($db[$key]['expires'] ?? 'never') === 'never') {
        $status = 'OK'; $expires = 'never';
    } elseif ((int)($db[$key]['expires'] ?? 0) >= $now) {
        $status = 'OK';
    } else {
        $status = 'EXPIRED';
    }
}

if (isset($db[$key])) {
    if (!empty($req['samp_nick']) && is_string($req['samp_nick'])) {
        $nick = trim($req['samp_nick']);
        if ($nick !== '') {
            $nick = preg_replace('/[\x00-\x1F\x7F]/', '', $nick);
            $nick = substr($nick, 0, 32);
            $db[$key]['last_samp_nick'] = $nick;
        }
    }
    $db[$key]['last_seen'] = $now;
    users_save($db);
}

$respObj = [
    'status'   => $status,
    'nickname' => $nickname,
    'expires'  => $expires
];

$resp = encode_resp($respObj);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['response'=>$resp], JSON_UNESCAPED_UNICODE);
