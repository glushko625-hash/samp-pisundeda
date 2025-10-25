<?php
// === НАСТРОЙКИ СКРИПТА ===
define('POINTS_FILE_PATH', __DIR__ . '/coords.json');
define('REFINE_RADIUS', 4.3); // Радиус для слияния кластеров

// === НАСТРОЙКИ СЕРВЕРА И ЛОГИРОВАНИЯ (не трогать) ===
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_upload_errors.log');
ini_set('display_errors', 0);
error_reporting(E_ALL);
header('Content-Type: application/json; charset=windows-1251');

// === ВСПОМОГАТЕЛЬНЫЕ ФУНКЦИИ (без изменений) ===
function send_response($status, $message) {
    $json_payload_utf8 = json_encode(
        ['status' => $status, 'message' => $message],
        JSON_UNESCAPED_UNICODE
    );
    $final_payload_cp1251 = iconv('UTF-8', 'WINDOWS-1251//IGNORE', $json_payload_utf8);
    echo $final_payload_cp1251;
    exit();
}

function recalculate_statistics(array $data) {
    $total_clusters = count($data['coords']);
    $single_point_clusters = 0;
    $multi_point_clusters = 0;
    foreach ($data['coords'] as $point) {
        if (isset($point['count']) && $point['count'] > 1) {
            $multi_point_clusters++;
        } else {
            $single_point_clusters++;
        }
    }
    $single_percent = ($total_clusters > 0) ? ($single_point_clusters / $total_clusters) * 100 : 0;
    $multi_percent = ($total_clusters > 0) ? ($multi_point_clusters / $total_clusters) * 100 : 0;
    return [
        'multi_point_clusters' => ['count' => $multi_point_clusters, 'percent' => $multi_percent],
        'single_point_clusters' => ['count' => $single_point_clusters, 'percent' => $single_percent],
        'total_clusters' => $total_clusters
    ];
}

// === ОСНОВНАЯ ЛОГИКА СКРИПТА ===

// 1. Проверка метода запроса (без изменений)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_response('error', 'Неверный метод запроса. Ожидается POST.');
}

// 2. Получение и валидация данных от клиента (без изменений)
$json_input = file_get_contents('php://input');
$data_from_client = json_decode($json_input, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    send_response('error', 'Ошибка декодирования JSON от клиента.');
}
$point = $data_from_client['point'] ?? null;
if (!is_array($point) || !isset($point['X'], $point['Y'], $point['Z']) || !is_numeric($point['X']) || !is_numeric($point['Y']) || !is_numeric($point['Z'])) {
    send_response('error', 'Отсутствуют или некорректные координаты в запросе.');
}
$new_point = ['X' => (float)$point['X'], 'Y' => (float)$point['Y'], 'Z' => (float)$point['Z']];

// === ИЗМЕНЕННАЯ ЧАСТЬ: ИСПРАВЛЕНИЕ RACE CONDITION ===

// 5. Открытие файла и установка блокировки ПЕРЕД чтением
$file_handle = fopen(POINTS_FILE_PATH, 'c+');
if (!$file_handle) {
    send_response('error', 'Не удалось открыть файл базы данных.');
}
if (!flock($file_handle, LOCK_EX)) {
    fclose($file_handle);
    send_response('error', 'Не удалось заблокировать файл базы данных. Попробуйте снова.');
}

// 3. Загрузка существующей базы данных (ПОСЛЕ блокировки)
$all_points_data = ['coords' => [], 'statistics' => []];
$file_size = fstat($file_handle)['size']; // Получаем размер файла, который уже открыт
if ($file_size > 0) {
    rewind($file_handle); // Переводим указатель в начало для чтения
    $file_content_non_standard = fread($file_handle, $file_size);
    $file_content_standard = preg_replace('/(\d),(\d{1,})/', '$1.$2', $file_content_non_standard);
    $decoded_content = json_decode($file_content_standard, true);
    if ($decoded_content && isset($decoded_content['coords'])) {
        $all_points_data = $decoded_content;
    }
}
// =======================================================


// 4. Поиск ВСЕХ кластеров в радиусе для слияния (без изменений)
$nearby_clusters_indices = [];
if (!empty($all_points_data['coords'])) {
    foreach ($all_points_data['coords'] as $i => $pt) {
        $dx = $new_point['X'] - $pt['X'];
        $dy = $new_point['Y'] - $pt['Y'];
        $dz = $new_point['Z'] - $pt['Z'];
        $dist = sqrt($dx*$dx + $dy*$dy + $dz*$dz);
        if ($dist < REFINE_RADIUS) {
            $nearby_clusters_indices[] = $i;
        }
    }
}

// 5. Добавление, уточнение или слияние (без изменений)
$num_nearby = count($nearby_clusters_indices);

if ($num_nearby === 0) {
    // СЦЕНАРИЙ 1: Нет точек рядом. Просто добавляем новую.
    $all_points_data['coords'][] = [
        'X' => $new_point['X'],
        'Y' => $new_point['Y'],
        'Z' => $new_point['Z'],
        'finded' => time(),
        'count' => 1
    ];
    $message_response = 'Новая точка успешна добавлена!';

} elseif ($num_nearby === 1) {
    // СЦЕНАРИЙ 2: Нашлась ровно одна точка рядом. Уточняем ее.
    $idx_to_refine = $nearby_clusters_indices[0];
    $old_point = &$all_points_data['coords'][$idx_to_refine];
    if (!isset($old_point['count'])) $old_point['count'] = 1;
    $old_count = $old_point['count'];
    $new_count = $old_count + 1;
    $old_point['X'] = ($old_point['X'] * $old_count + $new_point['X']) / $new_count;
    $old_point['Y'] = ($old_point['Y'] * $old_count + $new_point['Y']) / $new_count;
    $old_point['Z'] = $new_point['Z'];
    $old_point['count'] = $new_count;
    $old_point['finded'] = time();
    $message_response = 'Точка была уточнена!';

} else {
    // СЦЕНАРИЙ 3: Нашлось НЕСКОЛЬКО точек рядом. Сливаем их в одну!
    $total_X = $new_point['X'];
    $total_Y = $new_point['Y'];
    $total_count = 1;
    foreach ($nearby_clusters_indices as $idx) {
        $cluster = $all_points_data['coords'][$idx];
        $cluster_count = $cluster['count'] ?? 1;
        $total_X += $cluster['X'] * $cluster_count;
        $total_Y += $cluster['Y'] * $cluster_count;
        $total_count += $cluster_count;
    }
    $merged_cluster = [
        'X' => $total_X / $total_count,
        'Y' => $total_Y / $total_count,
        'Z' => $new_point['Z'],
        'finded' => time(),
        'count' => $total_count
    ];
    rsort($nearby_clusters_indices);
    foreach ($nearby_clusters_indices as $idx) {
        unset($all_points_data['coords'][$idx]);
    }
    $all_points_data['coords'] = array_values($all_points_data['coords']);
    $all_points_data['coords'][] = $merged_cluster;
    $message_response = 'Точки были объединены и уточнены!';
}

// 6. Пересчет статистики и сохранение результата (без изменений)
$all_points_data['statistics'] = recalculate_statistics($all_points_data);
$result_json_standard = json_encode($all_points_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
$result_json_non_standard = preg_replace('/(\d)\.(\d+)/', '$1,$2', $result_json_standard);

ftruncate($file_handle, 0);
rewind($file_handle);
fwrite($file_handle, $result_json_non_standard);
fflush($file_handle);
flock($file_handle, LOCK_UN);
fclose($file_handle);

// 7. Отправляем успешный ответ (без изменений)
send_response('success', $message_response);
?>