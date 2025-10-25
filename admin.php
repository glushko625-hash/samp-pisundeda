<?php
session_start();

// --- CONFIG & SECURITY (как в оригинале) ---
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php-errors.log');

define('PASSWORD_HASH', '$2y$10$z7n3Ho2Ud/us9LggJvh5yuDeFDYm6EkuP5KMdPlYTfOlk6EEOPCdG'); 
define('SECRET_ANSWER_1', 'андрей');
define('SECRET_ANSWER_2', 'глушко');

define('USERS_FILE', __DIR__ . '/users.json');
define('TRIAL_DURATION_HOURS', 30);

// === НОВОЕ: Хранилище ключей для FunPay ===
define('KEYS_FILE', __DIR__ . '/keys.json');
define('DEFAULT_EXPORT_LINK', 'https://drive.google.com/drive/folders/1Ilb4hTLoJ_QP--YaTZ1As6VXnjBAtzJr?usp=sharing');

if (!file_exists(KEYS_FILE)) file_put_contents(KEYS_FILE, "[]", LOCK_EX);

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// --- USERS helpers (без изменений) ---
function getUsers() {
    if (!file_exists(USERS_FILE)) { return []; }
    $users = json_decode(file_get_contents(USERS_FILE), true);
    if (is_array($users)) {
        uasort($users, fn($a, $b) => strcasecmp($a['nickname'], $b['nickname']));
    }
    return $users ?: [];
}
function saveUsers($users) {
    file_put_contents(USERS_FILE, json_encode($users, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// --- НОВОЕ: KEYS helpers ---
function getKeys() {
    if (!file_exists(KEYS_FILE)) return [];
    $keys = json_decode(file_get_contents(KEYS_FILE), true);
    return is_array($keys) ? $keys : [];
}
function saveKeys($keys) {
    file_put_contents(KEYS_FILE, json_encode($keys, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT), LOCK_EX);
}
function gen_code($len = 16) {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // без 0O1I
    $raw = '';
    for ($i=0; $i<$len; $i++) $raw .= $alphabet[random_int(0, strlen($alphabet)-1)];
    return strtoupper(implode('-', str_split($raw, 4)));
}

// === НОВОЕ: Экспорт ключей (до вывода HTML), только для авторизованных ===
if (isset($_GET['export_plan']) && isset($_SESSION['loggedin']) && $_SESSION['loggedin']) {
    $plan = $_GET['export_plan'];
    $limit = isset($_GET['limit']) ? max(1, (int)$_GET['limit']) : null;
    $keys = getKeys();
    header('Content-Type: text/plain; charset=utf-8');
    $out = [];
    foreach ($keys as $k) {
        if (!$k['used'] && $k['plan_id'] === $plan) {
            // ЛИТЕРАЛЬНОЕ "\n" между строками для FunPay
            $line = 'Ключ : ' . $k['code'] . '\n' . ($k['link'] ?: DEFAULT_EXPORT_LINK);
            $out[] = $line;
            if ($limit && count($out) >= $limit) break;
        }
    }
    echo implode("\n\n", $out);
    exit;
}

// --- POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die('Ошибка CSRF: Неверный токен. Обновите страницу и попробуйте снова.');
    }

    if (isset($_POST['login'])) {
        $password_ok = password_verify($_POST['password'], PASSWORD_HASH);
        $q1_ok = (mb_strtolower(trim($_POST['q1_answer']), 'UTF-8') === SECRET_ANSWER_1);
        $q2_ok = (mb_strtolower(trim($_POST['q2_answer']), 'UTF-8') === SECRET_ANSWER_2);
        if ($password_ok && $q1_ok && $q2_ok) {
            session_regenerate_id(true);
            $_SESSION['loggedin'] = true;
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'Авторизация прошла успешно!'];
        } else {
            $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'Неверные данные для входа.'];
        }
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_POST['logout'])) {
        session_destroy();
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_SESSION['loggedin']) && $_SESSION['loggedin']) {
        $action = $_POST['action'] ?? null;
        $users = getUsers();
        $message = ['type' => 'error', 'text' => 'Произошла неизвестная ошибка.'];

        switch ($action) {
            case 'add':
                $nickname = trim($_POST['nickname'] ?? '');
                $hwid = strtolower(trim($_POST['hwid'] ?? ''));
                $duration_hours = filter_var($_POST['duration_hours'], FILTER_VALIDATE_INT);
                $is_permanent = isset($_POST['permanent']);
                $is_trial = isset($_POST['is_trial']);

                if (!empty($nickname) && !empty($hwid)) {
                    if ($is_trial) {
                        $users[$hwid] = ['nickname' => $nickname, 'expires' => time() + (TRIAL_DURATION_HOURS * 3600), 'type' => 'trial'];
                        $message = ['type' => 'success', 'text' => "Пробный доступ для {$nickname} выдан."];
                    } elseif ($is_permanent) {
                        $users[$hwid] = ['nickname' => $nickname, 'expires' => 'never', 'type' => 'full'];
                        $message = ['type' => 'success', 'text' => "Вечная подписка для {$nickname} выдана."];
                    } elseif ($duration_hours > 0) {
                        $users[$hwid] = ['nickname' => $nickname, 'expires' => time() + ($duration_hours * 3600), 'type' => 'full'];
                        $message = ['type' => 'success', 'text' => "Подписка для {$nickname} выдана на {$duration_hours} ч."];
                    } else {
                        $message = ['type' => 'error', 'text' => 'Не указан срок действия подписки.'];
                    }
                } else {
                    $message = ['type' => 'error', 'text' => 'Никнейм и HWID не могут быть пустыми.'];
                }
                break;

            case 'renew':
                $hwid_to_renew = strtolower(trim($_POST['hwid_to_renew'] ?? ''));
                $duration_hours_renew = filter_var($_POST['duration_hours_renew'], FILTER_VALIDATE_INT);
                if (isset($users[$hwid_to_renew]) && $duration_hours_renew > 0) {
                    $current_expires = $users[$hwid_to_renew]['expires'];
                    $start_time = ($current_expires === "never" || $current_expires < time()) ? time() : $current_expires;
                    $users[$hwid_to_renew]['expires'] = $start_time + ($duration_hours_renew * 3600);
                    $users[$hwid_to_renew]['type'] = 'full';
                    $message = ['type' => 'success', 'text' => "Подписка для {$users[$hwid_to_renew]['nickname']} продлена."];
                }
                break;

            case 'update_hwid':
                $old_hwid = strtolower(trim($_POST['old_hwid'] ?? ''));
                $new_hwid = strtolower(trim($_POST['new_hwid'] ?? ''));
                if (isset($users[$old_hwid]) && !empty($new_hwid)) {
                    $user_data = $users[$old_hwid];
                    unset($users[$old_hwid]);
                    $users[$new_hwid] = $user_data;
                    $message = ['type' => 'success', 'text' => "HWID для {$user_data['nickname']} успешно изменен."];
                }
                break;

            case 'delete':
                $hwid_to_delete = strtolower(trim($_POST['hwid_to_delete'] ?? ''));
                if (isset($users[$hwid_to_delete])) {
                    $nickname = $users[$hwid_to_delete]['nickname'];
                    unset($users[$hwid_to_delete]);
                    $message = ['type' => 'success', 'text' => "Пользователь {$nickname} удален."];
                }
                break;

            // === НОВОЕ: генерация ключей FunPay ===
            case 'generate_keys':
                $count = max(1, (int)($_POST['count'] ?? 10));
                $plan_id = $_POST['plan_id'] ?? 'full'; // days_7 / month_1 / year_1 / full
                $forever = ($plan_id === 'full');
                $days = $forever ? null : max(1, (int)($_POST['days'] ?? 30));
                $link = trim($_POST['link'] ?? DEFAULT_EXPORT_LINK);

                $keys = getKeys();
                for ($i=0; $i<$count; $i++) {
                    $keys[] = [
                        'code' => gen_code(),
                        'plan_id' => $plan_id,
                        'duration_days' => $days,
                        'forever' => $forever,
                        'used' => false,
                        'used_by_hwid' => null,
                        'used_at' => null,
                        'created_at' => time(),
                        'link' => $link
                    ];
                }
                saveKeys($keys);
                $message = ['type' => 'success', 'text' => "Сгенерировано ключей: {$count}"];
                break;
        }
        saveUsers($users);
        $_SESSION['flash_message'] = $message;
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$flash_message_json = "null";
if (isset($_SESSION['flash_message'])) {
    $flash_message_json = json_encode($_SESSION['flash_message']);
    unset($_SESSION['flash_message']);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Панель управления</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <style>
        /* Стили сохранены как в вашем шаблоне + вкладки */
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;700&display=swap');
        :root {
            --bg-color: #121212;
            --surface-color: #1e1e1e;
            --primary-color: #bb86fc;
            --primary-variant: #3700b3;
            --secondary-color: #03dac6;
            --error-color: #cf6679;
            --text-color: #e0e0e0;
            --border-color: #333;
        }
        body { font-family: 'Inter', sans-serif; background-color: var(--bg-color); color: var(--text-color); margin: 0; padding: 20px; font-size: 14px; }
        .container { margin: auto; background-color: var(--surface-color); border-radius: 12px; padding: 30px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); width: 100%; max-width: 1100px; border: 1px solid var(--border-color); position: relative; }
        h1, h2 { text-align: center; color: var(--primary-color); font-weight: 500; }
        h1 { font-size: 2em; margin-bottom: 5px;}
        h2 { font-size: 1.5em; margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; table-layout: fixed; }
        th, td { padding: 15px; text-align: left; border-bottom: 1px solid var(--border-color); word-wrap: break-word; vertical-align: middle; transition: background-color 0.3s; }
        th { background-color: #2c2c2c; color: var(--primary-color); font-weight: 700; font-size: 1em; text-transform: uppercase; }
        tr:hover td { background-color: #2a2a2a; }
        tr.expired td { background-color: rgba(207, 102, 121, 0.1); }
        .hwid-cell { font-family: monospace; cursor: pointer; transition: color 0.3s; }
        .hwid-cell:hover { color: var(--secondary-color); }
        input[type="text"], input[type="password"], input[type="number"], select { width: calc(100% - 24px); padding: 12px; background-color: var(--bg-color); border: 1px solid #444; border-radius: 6px; color: var(--text-color); font-size: 1em; transition: all 0.3s; }
        input:focus, select:focus { border-color: var(--primary-color); box-shadow: 0 0 10px rgba(187, 134, 252, 0.2); outline: none; }
        .btn { background-color: var(--primary-color); color: #000; padding: 12px 18px; border: none; border-radius: 6px; cursor: pointer; font-size: 1em; font-weight: 700; transition: all 0.3s; display: inline-flex; align-items: center; justify-content: center; gap: 8px; }
        .btn:hover { background-color: var(--secondary-color); box-shadow: 0 4px 15px rgba(3, 218, 198, 0.2); }
        .btn-logout { background-color: var(--error-color); color: #000; position: absolute; top: 35px; right: 35px; }
        .btn-logout:hover { background-color: #fff; }
        .action-buttons { display: flex; gap: 10px; }
        .action-btn { background: none; border: 1px solid var(--border-color); color: var(--text-color); padding: 8px 10px; }
        .action-btn:hover { border-color: var(--secondary-color); color: var(--secondary-color); }
        .action-btn.delete:hover { border-color: var(--error-color); color: var(--error-color); }
        .login-form { text-align: center; max-width: 320px; margin: 50px auto; }
        .login-form input { margin-bottom: 15px; }
        .badge { font-size: 0.85em; padding: 4px 10px; border-radius: 15px; color: #000; font-weight: 700; }
        .badge-trial { background-color: #ffab40; }
        .badge-full { background-color: var(--secondary-color); }
        .expired .badge-full, .expired .badge-trial { background-color: #6c757d; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.7); animation: fadeIn 0.3s; }
        .modal-content { background-color: var(--surface-color); margin: 15% auto; padding: 30px; border: 1px solid var(--border-color); width: 80%; max-width: 500px; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.7); animation: slideIn 0.3s; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); margin-bottom: 20px; }
        .modal-header h2 { margin: 0; text-align: left; }
        .close-btn { color: #aaa; font-size: 28px; font-weight: bold; cursor: pointer; transition: color 0.3s; }
        .close-btn:hover, .close-btn:focus { color: var(--text-color); text-decoration: none; }
        .modal-body form { display: flex; flex-direction: column; gap: 15px; }
        .form-checkbox-group { display: flex; gap: 20px; align-items: center; }

        /* Вкладки */
        .tabs { display: flex; gap: 8px; border-bottom: 1px solid var(--border-color); margin-top: 20px; }
        .tab-btn { background: none; border: 1px solid var(--border-color); border-bottom: none; border-radius: 8px 8px 0 0; padding: 10px 14px; color: var(--text-color); cursor: pointer; font-weight: 700; }
        .tab-btn.active { background-color: #2c2c2c; color: var(--primary-color); }
        .tab-content { display: none; padding: 20px 0; }
        .tab-content.active { display: block; }

        #toast-container { position: fixed; top: 20px; right: 20px; z-index: 2000; }
        .toast { padding: 15px 20px; margin-bottom: 10px; border-radius: 8px; color: #000; font-weight: 700; box-shadow: 0 5px 15px rgba(0,0,0,0.3); opacity: 0; transform: translateX(100%); animation: slideInToast 0.5s forwards; }
        .toast.success { background-color: var(--secondary-color); }
        .toast.error { background-color: var(--error-color); }
        @keyframes slideInToast { to { opacity: 1; transform: translateX(0); } }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes slideIn { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
    </style>
</head>
<body>
    <div id="toast-container"></div>

    <div class="container">
        <?php if (!isset($_SESSION['loggedin']) || !$_SESSION['loggedin']): ?>
            <form method="post" class="login-form">
                <h1>Авторизация</h1>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="password" name="password" placeholder="Пароль" required>
                <input type="text" name="q1_answer" placeholder="Мой ник в игре?" required>
                <input type="text" name="q2_answer" placeholder="Моя фамилия?" required>
                <button type="submit" name="login" class="btn"><i class="fa-solid fa-right-to-bracket"></i>Войти</button>
            </form>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <button type="submit" name="logout" class="btn btn-logout" title="Выйти"><i class="fa-solid fa-right-from-bracket"></i></button>
            </form>
            <h1>Панель управления</h1>

            <!-- Вкладки -->
            <div class="tabs">
                <button class="tab-btn active" data-tab="users">Пользователи</button>
                <button class="tab-btn" data-tab="keys">Ключи</button>
            </div>

            <!-- TAB: Пользователи -->
            <div id="tab-users" class="tab-content active">
                <table>
                    <thead>
                        <tr>
                            <th style="width: 20%;">Пользователь</th>
                            <th style="width: 25%;">HWID</th>
                            <th style="width: 20%;">Подписка до</th>
                            <th style="width: 20%;">Ник в игре</th>
                            <th style="width: 15%;">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $users = getUsers(); ?>
                        <?php if (empty($users)): ?>
                            <tr><td colspan="5" style="text-align: center;">Пользователи не найдены.</td></tr>
                        <?php else: ?>
                            <?php foreach ($users as $hwid => $data):
                                $is_expired = ($data['expires'] !== "never" && $data['expires'] < time());
                                $expires_text = $data['expires'] === "never" ? "Навсегда" : date('d.m.Y H:i', $data['expires']);
                                $type = $data['type'] ?? 'full';
                                $last_samp_nick = trim((string)($data['last_samp_nick'] ?? ''));
                                $last_seen_at = isset($data['last_seen']) && is_numeric($data['last_seen'])
                                    ? date('d.m.Y H:i', (int)$data['last_seen'])
                                    : null;
                            ?>
                                <tr class="<?= $is_expired ? 'expired' : '' ?>">
                                    <td>
                                        <?= htmlspecialchars($data['nickname']) ?><br>
                                        <span class="badge <?= $type === 'trial' ? 'badge-trial' : 'badge-full' ?>"><?= $type === 'trial' ? 'Пробная' : 'Полная' ?></span>
                                    </td>
                                    <td class="hwid-cell" onclick="copyToClipboard('<?= htmlspecialchars($hwid) ?>')" title="Нажмите, чтобы скопировать"><?= htmlspecialchars($hwid) ?></td>
                                    <td><?= $expires_text ?></td>
                                    <td>
                                        <?= $last_samp_nick !== '' ? htmlspecialchars($last_samp_nick) : '—' ?>
                                        <?php if ($last_seen_at): ?>
                                            <br><small style="opacity:0.7;">Последний вход: <?= $last_seen_at ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn action-btn" onclick="openRenewModal('<?= htmlspecialchars($hwid) ?>', '<?= htmlspecialchars($data['nickname']) ?>')" title="Продлить"><i class="fa-solid fa-clock-rotate-left"></i></button>
                                            <button class="btn action-btn" onclick="openHwidModal('<?= htmlspecialchars($hwid) ?>', '<?= htmlspecialchars($data['nickname']) ?>')" title="Перепривязать"><i class="fa-solid fa-key"></i></button>
                                            <form method="post" onsubmit="return confirm('Вы уверены, что хотите удалить пользователя <?= htmlspecialchars($data['nickname']) ?>?')">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="hwid_to_delete" value="<?= htmlspecialchars($hwid) ?>">
                                                <button type="submit" class="btn action-btn delete" title="Удалить"><i class="fa-solid fa-trash-can"></i></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <h2>Управление пользователями</h2>
                <button class="btn" onclick="document.getElementById('add-user-modal').style.display='block'"><i class="fa-solid fa-user-plus"></i>Добавить пользователя</button>
            </div>

            <!-- TAB: Ключи -->
            <div id="tab-keys" class="tab-content">
                <h2>Ключи (FunPay)</h2>
                <?php 
                    $keys = getKeys(); 
                    $stat = ['days_7'=>0,'month_1'=>0,'year_1'=>0,'full'=>0];
                    foreach ($keys as $k) if (empty($k['used'])) $stat[$k['plan_id']]++;
                ?>
                <div style="margin: 4px 0 16px 0;">Неиспользовано: 7д — <b><?= $stat['days_7'] ?></b>, 30д — <b><?= $stat['month_1'] ?></b>, 365д — <b><?= $stat['year_1'] ?></b>, навсегда — <b><?= $stat['full'] ?></b></div>

                <form method="post" style="margin-top:10px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="generate_keys">
                    <div style="display:grid; grid-template-columns: repeat(4,1fr); gap:12px; align-items:end;">
                        <label>План
                            <select name="plan_id">
                                <option value="full">Навсегда</option>
                                <option value="days_7">7 дней</option>
                                <option value="month_1">30 дней</option>
                                <option value="year_1">365 дней</option>
                            </select>
                        </label>
                        <label>Дней
                            <input type="number" name="days" value="30" min="1">
                        </label>
                        <label>Количество
                            <input type="number" name="count" value="100" min="1">
                        </label>
                        <label>Ссылка
                            <input type="text" name="link" value="<?= htmlspecialchars(DEFAULT_EXPORT_LINK, ENT_QUOTES) ?>">
                        </label>
                    </div>
                    <div style="margin-top:12px;">
                        <button class="btn"><i class="fa-solid fa-gears"></i>Сгенерировать</button>
                    </div>
                </form>

                <div style="margin-top:16px;">
                    <div>Экспорт (формат: <code>Ключ : XXXX-XXXX-XXXX-XXXX\nСсылка</code>)</div>
                    <div class="action-buttons" style="margin-top:10px;">
                        <a class="btn action-btn" href="?export_plan=full" target="_blank">Экспорт — Навсегда</a>
                        <a class="btn action-btn" href="?export_plan=days_7" target="_blank">Экспорт — 7 дней</a>
                        <a class="btn action-btn" href="?export_plan=month_1" target="_blank">Экспорт — 30 дней</a>
                        <a class="btn action-btn" href="?export_plan=year_1" target="_blank">Экспорт — 365 дней</a>
                    </div>
                    <div style="margin-top:6px; font-size:12px; opacity:0.8;">Можно добавить <code>&limit=50</code> для выгрузки первых 50 ключей.</div>
                </div>

                <h2>Последние неиспользованные ключи</h2>
                <table>
                    <thead><tr><th>Код</th><th>План</th><th>Ссылка</th><th>Создан</th></tr></thead>
                    <tbody>
                        <?php 
                        $shown = 0;
                        for ($i = count($keys)-1; $i >= 0; $i--) {
                            $k = $keys[$i];
                            if (!empty($k['used'])) continue;
                            echo '<tr><td>'.htmlspecialchars($k['code']).'</td><td>'.htmlspecialchars($k['plan_id']).'</td><td>'.htmlspecialchars($k['link']).'</td><td>'.date('d.m.Y H:i', $k['created_at']).'</td></tr>';
                            if (++$shown >= 20) break;
                        }
                        if ($shown===0) echo '<tr><td colspan="4" style="text-align:center;">Нет ключей</td></tr>';
                        ?>
                    </tbody>
                </table>
            </div>

        <?php endif; ?>
    </div>

    <!-- Модалка: Добавить пользователя -->
    <div id="add-user-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Добавить пользователя</h2>
                <span class="close-btn" onclick="document.getElementById('add-user-modal').style.display='none'">×</span>
            </div>
            <div class="modal-body">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="add">
                    <input type="text" name="nickname" placeholder="Никнейм" required>
                    <input type="text" name="hwid" placeholder="HWID" required>
                    <input type="number" id="add_duration_hours" name="duration_hours" placeholder="Срок подписки (в часах)" min="1">
                    <div class="form-checkbox-group">
                        <label><input type="checkbox" id="add_is_trial" name="is_trial"> Выдать пробный</label>
                        <label><input type="checkbox" id="add_is_permanent" name="permanent"> Навсегда</label>
                    </div>
                    <button type="submit" class="btn"><i class="fa-solid fa-check"></i>Добавить</button>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Модалка: Продлить -->
    <div id="renew-modal" class="modal">
        <div class="modal-content">
             <div class="modal-header">
                <h2 id="renew-modal-title">Продлить подписку</h2>
                <span class="close-btn" onclick="document.getElementById('renew-modal').style.display='none'">×</span>
            </div>
            <div class="modal-body">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="renew">
                    <input type="hidden" id="renew-hwid" name="hwid_to_renew">
                    <input type="number" name="duration_hours_renew" placeholder="Часы для продления" required min="1">
                    <button type="submit" class="btn"><i class="fa-solid fa-check"></i>Продлить</button>
                </form>
            </div>
        </div>
    </div>

    <!-- Модалка: Перепривязать HWID -->
    <div id="update-hwid-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="update-hwid-modal-title">Перепривязать HWID</h2>
                 <span class="close-btn" onclick="document.getElementById('update-hwid-modal').style.display='none'">×</span>
            </div>
            <div class="modal-body">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="update_hwid">
                    <input type="hidden" id="update-old-hwid" name="old_hwid">
                    <input type="text" name="new_hwid" placeholder="Новый HWID" required>
                    <button type="submit" class="btn"><i class="fa-solid fa-check"></i>Перепривязать</button>
                </form>
            </div>
        </div>
    </div>

    <script>
        // Тосты (как у вас)
        function showToast(message, type = 'success') {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = `toast ${type}`;
            toast.innerHTML = `<i class="fa-solid ${type === 'success' ? 'fa-check-circle' : 'fa-times-circle'}"></i> ${message}`;
            container.appendChild(toast);
            setTimeout(() => {
                toast.style.animation = 'fadeOut 0.5s forwards';
                setTimeout(() => toast.remove(), 500);
            }, 3000);
        }
        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(() => {
                showToast('HWID скопирован!', 'success');
            }, () => {
                showToast('Не удалось скопировать', 'error');
            });
        }
        function openRenewModal(hwid, nickname) {
            document.getElementById('renew-hwid').value = hwid;
            document.getElementById('renew-modal-title').innerText = `Продлить для: ${nickname}`;
            document.getElementById('renew-modal').style.display = 'block';
        }
        function openHwidModal(hwid, nickname) {
            document.getElementById('update-old-hwid').value = hwid;
            document.getElementById('update-hwid-modal-title').innerText = `Перепривязать для: ${nickname}`;
            document.getElementById('update-hwid-modal').style.display = 'block';
        }
        const trialCheck = document.getElementById('add_is_trial');
        const permCheck = document.getElementById('add_is_permanent');
        const durationInput = document.getElementById('add_duration_hours');
        if (trialCheck) {
            trialCheck.addEventListener('change', () => {
                if (trialCheck.checked) {
                    permCheck.checked = false;
                    durationInput.disabled = true;
                    durationInput.value = '';
                } else {
                    durationInput.disabled = false;
                }
            });
            permCheck.addEventListener('change', () => {
                if (permCheck.checked) {
                    trialCheck.checked = false;
                    durationInput.disabled = true;
                    durationInput.value = '';
                } else {
                    durationInput.disabled = false;
                }
            });
        }
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = "none";
            }
        }
        const flashMessage = JSON.parse('<?= $flash_message_json ?>');
        if (flashMessage) { showToast(flashMessage.text, flashMessage.type); }

        // Скрипт вкладок
        const tabButtons = document.querySelectorAll('.tab-btn');
        const tabUsers = document.getElementById('tab-users');
        const tabKeys = document.getElementById('tab-keys');
        function activateTab(tab) {
            tabButtons.forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
            tabUsers.classList.toggle('active', tab === 'users');
            tabKeys.classList.toggle('active', tab === 'keys');
        }
        tabButtons.forEach(btn => btn.addEventListener('click', () => {
            const tab = btn.dataset.tab;
            activateTab(tab);
            // менять hash для прямой ссылки
            history.replaceState(null, '', tab === 'keys' ? '#keys' : '#users');
        }));
        // Открыть вкладку из hash
        if (location.hash === '#keys') activateTab('keys');
    </script>
</body>
</html>
