<?php
declare(strict_types=1);

// ЗАДАЙТЕ ИМЕНА ПЕРЕМЕННЫХ ОКРУЖЕНИЯ В ВАШЕЙ СИСТЕМЕ
// export TELEGRAM_BOT_TOKEN="ВАШ_ТОКЕН"
// export GEMINI_API_KEY="ВАШ_КЛЮЧ"

// Получаем токены из переменных окружения по ИМЕНИ
$telegramToken = getenv('8327302757:AAH6jYzrjcAQ_8R2gfAO3T_w8NHHY7eRXrM');
$geminiApiKey  = getenv('AIzaSyBYEknbjKC9p1c5UcDC2XeREJdPt2Yg-JU');
$model         = 'gemma-3-27b-it'; // Ваша модель

// Проверка наличия токенов
if (!$telegramToken || !$geminiApiKey) {
    // В реальном приложении здесь нужно логировать ошибку
    error_log("Переменные окружения не установлены!");
    exit;
}

$update = json_decode(file_get_contents('php://input'), true);
if (empty($update['message']['chat']['id']) || empty($update['message']['text'])) {
    http_response_code(200);
    exit;
}

$chatId   = $update['message']['chat']['id'];
$userText = $update['message']['text'];

$systemPrompt = "Ты — чат-бот, который отвечает максимально глупо: коротко, с опечатками, малосвязно и с выдуманными фактами.";
$fullPrompt   = $systemPrompt . "\n\n" . $userText;

// Актуальный эндпоинт API (v1beta)
$genaiUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$geminiApiKey}";

// Новая структура payload для generateContent
$payload = [
    'contents' => [
        [
            'parts' => [
                ['text' => $fullPrompt]
            ]
        ]
    ],
    'generationConfig' => [
        'temperature'     => 1.0,
        'maxOutputTokens' => 150,
    ]
];

$ch = curl_init($genaiUrl);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$botReply = "мда… непонятняк"; // Ответ по умолчанию

if ($response && $http_code === 200) {
    $data = json_decode($response, true);
    // Извлекаем текст из новой структуры ответа
    if (!empty($data['candidates'][0]['content']['parts'][0]['text'])) {
        $botReply = $data['candidates'][0]['content']['parts'][0]['text'];
    }
} else {
    // Логируем ошибку для отладки
    error_log("Ошибка от Gemini API: " . $response . " (HTTP код: " . $http_code . ")");
    $botReply = "ээ… ща не знаю";
}

// Отправка ответа в Telegram
$tgUrl = "https://api.telegram.org/bot{$telegramToken}/sendMessage";
$post = ['chat_id' => $chatId, 'text' => $botReply];

$ch2 = curl_init($tgUrl);
curl_setopt_array($ch2, [
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS     => json_encode($post),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 5,
]);
curl_exec($ch2);
curl_close($ch2);

http_response_code(200);