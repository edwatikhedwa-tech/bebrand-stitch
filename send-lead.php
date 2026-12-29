<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$configPath = __DIR__ . '/lead-config.php';
if (!file_exists($configPath)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server config missing'], JSON_UNESCAPED_UNICODE);
    exit;
}
$config = require $configPath;

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$source = trim((string)($data['source'] ?? 'Сайт be-brand-spb.ru'));
$formId = trim((string)($data['form_id'] ?? ''));
$serviceType = trim((string)($data['service_type'] ?? ''));
$name = trim((string)($data['name'] ?? ''));
$brand = trim((string)($data['brand'] ?? ''));
$goods = trim((string)($data['goods'] ?? ''));
$topic = trim((string)($data['topic'] ?? ''));
$contact = trim((string)($data['contact'] ?? ''));
$message = trim((string)($data['message'] ?? ''));
$marketing = !empty($data['marketing_consent']) ? 'Да' : 'Нет';

$attr = is_array($data['attribution'] ?? null) ? $data['attribution'] : [];
$utmParts = [];
foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid'] as $k) {
    $v = trim((string)($attr[$k] ?? ''));
    if ($v !== '') {
        $utmParts[] = $k . '=' . $v;
    }
}
$ymCid = trim((string)($attr['ym_client_id'] ?? ''));
$firstPage = trim((string)($attr['first_landing_page'] ?? ''));
$submitPage = trim((string)($attr['submit_page'] ?? ''));
$firstRef = trim((string)($attr['first_referrer'] ?? ''));

if ($contact === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Укажите телефон или Telegram'], JSON_UNESCAPED_UNICODE);
    exit;
}

$lines = [
    '📩 Новая заявка с сайта be-brand-spb.ru',
    'Форма: ' . $source . ($formId !== '' ? " ($formId)" : ''),
];
if ($serviceType !== '') $lines[] = 'Услуга: ' . $serviceType;
if ($topic !== '')       $lines[] = 'Тема: ' . $topic;
if ($name !== '')        $lines[] = 'Имя: ' . $name;
if ($brand !== '')       $lines[] = 'Название/бренд: ' . $brand;
if ($goods !== '')       $lines[] = 'Товары/услуги: ' . $goods;
$lines[] = 'Контакт: ' . $contact;
if ($message !== '')     $lines[] = 'Задача: ' . $message;
$lines[] = 'Согласие на рассылку: ' . $marketing;
if ($submitPage !== '')  $lines[] = 'Страница отправки: ' . $submitPage;
if ($firstPage !== '' && $firstPage !== $submitPage) $lines[] = 'Страница входа: ' . $firstPage;
if ($firstRef !== '' && $firstRef !== 'direct')      $lines[] = 'Источник: ' . $firstRef;
if (!empty($utmParts))   $lines[] = 'Метки: ' . implode(', ', $utmParts);
if ($ymCid !== '')       $lines[] = 'Метрика ClientID: ' . $ymCid;
$lines[] = 'Время (МСК): ' . gmdate('d.m.Y H:i', time() + 3 * 3600);

$text = implode("\n", $lines);

$chatId = $config['max_chat_id'] ?? '';
$token = $config['max_bot_token'] ?? '';
$url = 'https://platform-api.max.ru/messages?chat_id=' . urlencode((string)$chatId);
$payload = json_encode(['text' => $text], JSON_UNESCAPED_UNICODE);

$httpCode = 0;
$respBody = '';
$curlErr = '';

if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $token,
            'Content-Type: application/json; charset=utf-8',
        ],
        CURLOPT_POSTFIELDS => $payload,
    ]);
    $respBody = (string)curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
} else {
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: {$token}\r\nContent-Type: application/json; charset=utf-8\r\n",
            'content' => $payload,
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ]);
    $respBody = (string)@file_get_contents($url, false, $ctx);
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $httpCode = (int)$m[1];
    }
}

$delivered = ($httpCode >= 200 && $httpCode < 300);

// Резервное сохранение при сбое доставки (защищено в .htaccess)
if (!$delivered) {
    $logEntry = json_encode([
        'ts' => gmdate('c'),
        'http' => $httpCode,
        'err' => $curlErr ?: $respBody,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents(__DIR__ . '/leads-fallback.log', $logEntry, FILE_APPEND | LOCK_EX);
}

if ($delivered) {
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(502);
echo json_encode([
    'ok' => false,
    'error' => 'MAX API error',
    'status' => $httpCode,
], JSON_UNESCAPED_UNICODE);
