<?php
// Отключаем вывод ошибок для безопасности
error_reporting(0);
ini_set('display_errors', 0);

// --- НАСТРОЙКИ ---
// Этот ключ ДОЛЖЕН СОВПАДАТЬ с ключом в вашем lic.php и Lua-скрипте!
$secret_key = "SuperSecretKeyForMapKladScript123"; 
$users_file = __DIR__ . '/users.json';
$coords_file = __DIR__ . '/coords.json';

// --- ФУНКЦИИ ---
function xor_cipher($key, $data) {
    $result = '';
    $key_len = strlen($key);
    for ($i = 0; $i < strlen($data); $i++) {
        $result .= $data[$i] ^ $key[$i % $key_len];
    }
    return $result;
}

// --- ОСНОВНАЯ ЛОГИКА ---

// 1. Получаем и расшифровываем данные от клиента
// <<< НАЧАЛО ИСПРАВЛЕНИЯ 'Bad base64' >>>
// Читаем "сырой" POST-запрос, чтобы сервер не заменил '+' на пробелы
$raw_post_body = file_get_contents('php://input');
if ($raw_post_body === false || strpos($raw_post_body, 'data=') !== 0) {
    http_response_code(403);
    echo json_encode(['error' => 'Access Denied: No data provided.']);
    exit();
}

// Вручную отрезаем "data="
$raw_b64 = substr($raw_post_body, 5);

// Защищаем '+' и декодируем
$raw_b64_partially_decoded = str_replace('+', '%2B', $raw_b64);
$raw_b64_decoded = urldecode($raw_b64_partially_decoded);

$encrypted_data = base64_decode($raw_b64_decoded, true);
if ($encrypted_data === false) {
     http_response_code(403);
     echo json_encode(['error' => 'Access Denied: Bad base64.']);
     exit();
}
// <<< КОНЕЦ ИСПРАВЛЕНИЯ >>>

$json_data = xor_cipher($secret_key, $encrypted_data);
$request = json_decode($json_data, true);

if (!$request || !isset($request['key'], $request['salt'], $request['signature'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Access Denied: Invalid request format.']);
    exit();
}

// 2. Проверяем подпись, чтобы убедиться, что запрос не подделан
$expected_signature = xor_cipher($secret_key, $request['key'] . $request['salt']);
if ($request['signature'] !== $expected_signature) {
    http_response_code(403);
    echo json_encode(['error' => 'Access Denied: Signature mismatch.']);
    exit();
}

// 3. Проверяем лицензию пользователя
// <<< НАЧАЛО ИЗМЕНЕНИЙ: ВШИТЫЙ HWID + ОЧИСТКА >>>
$client_key = strtolower(trim(preg_replace('/[\x00-\x1F\x7F-\xFF]/', '', $request['key'])));
$is_licensed = false;

// <<< ХАРДКОД ДЛЯ c699bdf3 >>>
if ($client_key === 'c699bdf3') {
    $is_licensed = true;
}

// Проверяем файл, *только* если хардкод не прошел
if (!$is_licensed && file_exists($users_file)) {
    $licensed_users = json_decode(file_get_contents($users_file), true);
    if (is_array($licensed_users) && isset($licensed_users[$client_key])) {
        $user_data = $licensed_users[$client_key];
        $expires = $user_data['expires'];
        // Лицензия считается активной, если она "вечная" или срок еще не истек
        if ($expires === "never" || $expires > time()) {
            $is_licensed = true;
        }
    }
}
// <<< КОНЕЦ ИЗМЕНЕНИЙ >>>

// 4. Если лицензия недействительна, блокируем доступ
if (!$is_licensed) {
    http_response_code(403);
    // Это та ошибка 403, которую видел твой скрипт
    echo json_encode(['error' => 'Access Denied: Invalid or expired license.']); 
    exit();
}

// 5. ПОЛЬЗОВАТЕЛЬ АВТОРИЗОВАН! Отдаем ему координаты.
if (file_exists($coords_file)) {
    header('Content-Type: application/json; charset=utf-8');
    echo file_get_contents($coords_file);
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Data file (coords.json) not found on the server.']);
}
?>