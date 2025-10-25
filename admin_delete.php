<?php
// admin_delete.php — удаление метки БЕЗ БД (работа с JSON-файлом).
// Версия: tolerant — ищет по XY с допуском и имеет fallback "ближайшая точка".

/* ===================== НАСТРОЙКА ===================== */
const FILE_PATH = __DIR__ . '/points.json';        // путь к JSON с метками
const ADMIN_PASSWORD_PLAIN = 'CHANGE_ME_ADMIN_PASSWORD'; // пароль админа (как в Lua)
const SECRET_KEY = 'SuperSecretKeyForMapKladScript123';  // тот же ключ, что и в Lua

// имена полей
const COL_X = 'X';
const COL_Y = 'Y';
const COL_Z = 'Z';

// чувствительность сравнения
const EPS_XY  = 1.50;   // радиус по XY для "прямого" совпадения (в метрах)
const EPS_Z   = 9999.0; // игнорируем Z (ставим очень большой допуск), можешь уменьшить при желании
const FALLBACK_NEAR_RADIUS = 5.00; // fallback: если прямого совпадения нет — берём ближайшую внутри этого радиуса
/* ===================================================== */

/* ===================== Утилиты ======================= */
function xor_cipher($key, $data) {
    $out = '';
    $keyLen = strlen($key);
    $dataLen = strlen($data);
    for ($i = 0; $i < $dataLen; $i++) {
        $out .= chr(ord($data[$i]) ^ ord($key[$i % $keyLen]));
    }
    return $out;
}
function b64d($s){ return base64_decode($s); }
function respond($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}
/* ===================================================== */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['status'=>'error','message'=>'method not allowed'], 405);
}
if (!isset($_POST['data'])) {
    respond(['status'=>'error','message'=>'no data'], 400);
}

// расшифровка
$dec = xor_cipher(SECRET_KEY, b64d($_POST['data']));
$payload = json_decode($dec, true);
if (!is_array($payload)) {
    respond(['status'=>'error','message'=>'bad payload'], 400);
}
if (!isset($payload['admin_password']) || $payload['admin_password'] !== ADMIN_PASSWORD_PLAIN) {
    respond(['status'=>'error','message'=>'forbidden'], 403);
}
if (!isset($payload['point']) || !is_array($payload['point'])) {
    respond(['status'=>'error','message'=>'missing point'], 400);
}

$pt = $payload['point'];
foreach ([COL_X, COL_Y, COL_Z] as $k) {
    if (!isset($pt[$k]) || !is_numeric($pt[$k])) {
        respond(['status'=>'error','message'=>'bad point (need numeric X,Y,Z)'], 400);
    }
}
$X = (float)$pt[COL_X];
$Y = (float)$pt[COL_Y];
$Z = (float)$pt[COL_Z];

/* ===== файл ===== */
if (!file_exists(FILE_PATH)) {
    $dir = dirname(FILE_PATH);
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    @file_put_contents(FILE_PATH, json_encode(['coords'=>[]], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
}

$fp = @fopen(FILE_PATH, 'c+');
if (!$fp) respond(['status'=>'error','message'=>'cannot open file'], 500);
if (!flock($fp, LOCK_EX)) { fclose($fp); respond(['status'=>'error','message'=>'cannot lock file'], 500); }

rewind($fp);
$raw = stream_get_contents($fp);
if ($raw === false) $raw = '';
$data = json_decode($raw, true);
if (!is_array($data)) $data = [];
if (isset($data['coords']) && is_array($data['coords'])) {
    $coords = $data['coords'];
} else {
    $coords = is_array($data) ? $data : [];
    $data   = ['coords' => $coords];
}

/* ===== поиск: прямое совпадение по XY (радиус), Z игнорим ===== */
$foundIndex = -1;
$bestDist2  = INF;
foreach ($data['coords'] as $i => $p) {
    if (!isset($p[COL_X], $p[COL_Y])) continue;
    $dx = ((float)$p[COL_X]) - $X;
    $dy = ((float)$p[COL_Y]) - $Y;
    $dist2 = $dx*$dx + $dy*$dy;
    if ($dist2 <= (EPS_XY*EPS_XY)) {
        // если несколько подходят — берём ближайшую
        if ($dist2 < $bestDist2) {
            $bestDist2  = $dist2;
            $foundIndex = $i;
        }
    }
}

/* ===== fallback: ближайшая точка в радиусе FALLBACK_NEAR_RADIUS ===== */
if ($foundIndex === -1) {
    $bestDist2 = INF;
    foreach ($data['coords'] as $i => $p) {
        if (!isset($p[COL_X], $p[COL_Y])) continue;
        $dx = ((float)$p[COL_X]) - $X;
        $dy = ((float)$p[COL_Y]) - $Y;
        $dist2 = $dx*$dx + $dy*$dy;
        if ($dist2 <= (FALLBACK_NEAR_RADIUS*FALLBACK_NEAR_RADIUS)) {
            if ($dist2 < $bestDist2) {
                $bestDist2  = $dist2;
                $foundIndex = $i;
            }
        }
    }
}

if ($foundIndex === -1) {
    flock($fp, LOCK_UN);
    fclose($fp);
    respond(['status'=>'error','message'=>'not found'], 404);
}

/* ===== удаляем и сохраняем ===== */
array_splice($data['coords'], $foundIndex, 1);
rewind($fp);
ftruncate($fp, 0);
$ok = fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
fflush($fp);
flock($fp, LOCK_UN);
fclose($fp);

if ($ok === false) respond(['status'=>'error','message'=>'write failed'], 500);
respond(['status'=>'success','message'=>'deleted']);
