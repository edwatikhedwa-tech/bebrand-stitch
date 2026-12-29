<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 1. Определение закрытой директории вне публичной папки сайта
function resolvePrivateDir(): ?string {
    $candidates = [
        dirname(__DIR__, 2) . '/private_leads',
        dirname(__DIR__) . '/private_leads',
    ];
    foreach ($candidates as $dir) {
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
    }
    // Локальная среда разработки (если вне public не существует)
    $localFallback = getenv('BEBRAND_PRIVATE_DIR');
    if ($localFallback && is_dir($localFallback) && is_writable($localFallback)) {
        return $localFallback;
    }
    return null;
}

$privateDir = resolvePrivateDir();

// Загрузка конфигурации (приоритет — вне публичной директории)
$config = null;
$configCandidates = array_filter([
    $privateDir ? $privateDir . '/lead-config.php' : null,
    __DIR__ . '/lead-config.php',
]);
foreach ($configCandidates as $cfgFile) {
    if (is_file($cfgFile) && is_readable($cfgFile)) {
        $loaded = require $cfgFile;
        if (is_array($loaded)) {
            $config = $loaded;
            break;
        }
    }
}
if (!$config) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server config missing'], JSON_UNESCAPED_UNICODE);
    exit;
}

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
$requestId = trim((string)($data['request_id'] ?? ''));

if ($contact === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Укажите телефон или Telegram'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Уникальный ID обращения и защита от дублей (окно 120 секунд)
$dedupRaw = $requestId !== '' ? ('req:' . $requestId) : ('hash:' . mb_strtolower($contact . '|' . $brand . '|' . $message, 'UTF-8'));
$dedupKey = hash('sha256', $dedupRaw);
$nowTs = time();
$leadId = 'bb-' . gmdate('Ymd-His', $nowTs + 3 * 3600) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

$storageAvailable = ($privateDir !== null);
$dedupFile = $privateDir ? ($privateDir . '/dedup.json') : null;
$journalFile = $privateDir ? ($privateDir . '/leads.jsonl') : null;

if ($storageAvailable && $dedupFile) {
    $fp = fopen($dedupFile, 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        $content = stream_get_contents($fp);
        $dedupMap = json_decode($content ?: '{}', true);
        if (!is_array($dedupMap)) $dedupMap = [];
        // Очистка устаревших ключей (> 120 сек)
        foreach ($dedupMap as $k => $entry) {
            if (($nowTs - (int)($entry['ts'] ?? 0)) > 120) {
                unset($dedupMap[$k]);
            }
        }
        if (isset($dedupMap[$dedupKey])) {
            $existingId = $dedupMap[$dedupKey]['lead_id'] ?? $leadId;
            flock($fp, LOCK_UN);
            fclose($fp);
            echo json_encode(['ok' => true, 'duplicate' => true, 'lead_id' => $existingId], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // Перезаписываем только после очистки просроченных, сам ключ фиксируем только при успешной доставке
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($dedupMap, JSON_UNESCAPED_UNICODE));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    } else {
        $storageAvailable = false;
        if ($fp) fclose($fp);
    }
}

$attr = is_array($data['attribution'] ?? null) ? $data['attribution'] : [];
$utmParts = [];
foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid'] as $k) {
    $v = trim((string)($attr[$k] ?? ''));
    if ($v !== '') $utmParts[] = $k . '=' . $v;
}
$ymCid = trim((string)($attr['ym_client_id'] ?? ''));
$firstPage = trim((string)($attr['first_landing_page'] ?? ''));
$submitPage = trim((string)($attr['submit_page'] ?? ''));
$firstRef = trim((string)($attr['first_referrer'] ?? ''));

$lines = [
    "📩 Новая заявка #{$leadId} с сайта be-brand-spb.ru",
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
$lines[] = 'Время (МСК): ' . gmdate('d.m.Y H:i', $nowTs + 3 * 3600);
$text = implode("\n", $lines);

// 3. Отправка в MAX Bot API со строгой проверкой контракта (message.body.mid) и контролируемым retry
$chatId = $config['max_chat_id'] ?? '';
$token = $config['max_bot_token'] ?? '';
$apiBase = rtrim((string)($config['max_api_base'] ?? 'https://platform-api.max.ru'), '/');
$url = $apiBase . '/messages?chat_id=' . urlencode((string)$chatId);
$payload = json_encode(['text' => $text], JSON_UNESCAPED_UNICODE);

function sendToMax(string $url, string $token, string $payload): array {
    $httpCode = 0;
    $respBody = '';
    $errMsg = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $token,
                'Content-Type: application/json; charset=utf-8',
            ],
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $errMsg = curl_error($ch);
        curl_close($ch);
        $respBody = is_string($resp) ? $resp : '';
        if ($errno !== 0) {
            return ['ok' => false, 'http' => $httpCode, 'reason' => 'transport_error', 'detail' => $errMsg, 'retryable' => true];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Authorization: {$token}\r\nContent-Type: application/json; charset=utf-8\r\n",
                'content' => $payload,
                'timeout' => 10,
                'ignore_errors' => true,
            ],
        ]);
        $resp = file_get_contents($url, false, $ctx);
        $respBody = is_string($resp) ? $resp : '';
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }
        if ($httpCode === 0) {
            return ['ok' => false, 'http' => 0, 'reason' => 'transport_error', 'detail' => 'No HTTP response', 'retryable' => true];
        }
    }

    if ($httpCode === 401 || $httpCode === 403) {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'auth_error', 'detail' => $respBody, 'retryable' => false];
    }
    if ($httpCode === 429) {
        return ['ok' => false, 'http' => 429, 'reason' => 'rate_limited', 'detail' => $respBody, 'retryable' => true];
    }
    if ($httpCode >= 500 || $httpCode === 0) {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'server_error', 'detail' => $respBody, 'retryable' => true];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'client_error', 'detail' => $respBody, 'retryable' => false];
    }
    if (trim($respBody) === '') {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'empty_body', 'detail' => 'Empty 2xx body', 'retryable' => true];
    }

    $json = json_decode($respBody, true);
    if (!is_array($json)) {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'invalid_json', 'detail' => substr($respBody, 0, 200), 'retryable' => false];
    }

    // Официальный контракт MAX Bot API (POST /messages): должен присутствовать message.body.mid
    $mid = $json['message']['body']['mid'] ?? null;
    if (!is_string($mid) || trim($mid) === '') {
        return ['ok' => false, 'http' => $httpCode, 'reason' => 'missing_mid', 'detail' => substr($respBody, 0, 200), 'retryable' => false];
    }

    return ['ok' => true, 'http' => $httpCode, 'mid' => $mid];
}

$attempt = sendToMax($url, $token, $payload);
if (!$attempt['ok'] && !empty($attempt['retryable'])) {
    usleep(350000); // контролируемый повтор через 350 мс
    $attempt = sendToMax($url, $token, $payload);
}

$delivered = $attempt['ok'];

if ($delivered && $storageAvailable && $dedupFile) {
    $fp = fopen($dedupFile, 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        $content = stream_get_contents($fp);
        $dedupMap = json_decode($content ?: '{}', true);
        if (!is_array($dedupMap)) $dedupMap = [];
        $dedupMap[$dedupKey] = ['ts' => $nowTs, 'lead_id' => $leadId];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($dedupMap, JSON_UNESCAPED_UNICODE));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    } elseif ($fp) {
        fclose($fp);
    }
}

// 4. Гарантированное сохранение в закрытый журнал + очистка записей старше 30 дней
$savedToJournal = false;
if ($storageAvailable && $journalFile) {
    $record = json_encode([
        'lead_id' => $leadId,
        'ts' => $nowTs,
        'status' => $delivered ? 'delivered' : 'pending_retry',
        'mid' => $attempt['mid'] ?? null,
        'reason' => $delivered ? null : ($attempt['reason'] ?? 'unknown'),
        'http' => $attempt['http'] ?? 0,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE) . "\n";

    $written = file_put_contents($journalFile, $record, FILE_APPEND | LOCK_EX);
    $savedToJournal = ($written !== false);

    // Ограничение срока хранения ПДн: ротация/удаление записей старше 30 дней
    if ($savedToJournal && is_file($journalFile) && filesize($journalFile) > 0) {
        $cutoff = $nowTs - (30 * 86400);
        $linesArr = file($journalFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($linesArr)) {
            $firstEntry = json_decode($linesArr[0] ?? '{}', true);
            if (is_array($firstEntry) && isset($firstEntry['ts']) && (int)$firstEntry['ts'] < $cutoff) {
                $kept = [];
                foreach ($linesArr as $ln) {
                    $row = json_decode($ln, true);
                    if (is_array($row) && (int)($row['ts'] ?? $nowTs) >= $cutoff) {
                        $kept[] = $ln;
                    }
                }
                file_put_contents($journalFile, empty($kept) ? '' : implode("\n", $kept) . "\n", LOCK_EX);
            }
        }
    }
}

// 5. Резервное уведомление владельца на почту при сбое доставки в MAX
if (!$delivered) {
    $notifyEmail = $config['owner_email'] ?? 's.tihomirova@be-brand.ru';
    if ($notifyEmail && function_exists('mail')) {
        $subj = '=?UTF-8?B?' . base64_encode("Резерв: заявка #{$leadId} с сайта be-brand-spb.ru") . '?=';
        $headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: no-reply@be-brand-spb.ru\r\n";
        mail($notifyEmail, $subj, $text . "\n\nПричина сбоя MAX: " . ($attempt['reason'] ?? 'unknown'), $headers);
    }
}

if ($delivered) {
    echo json_encode(['ok' => true, 'lead_id' => $leadId, 'mid' => $attempt['mid']], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$savedToJournal) {
    error_log("BeBrand lead {$leadId} failed MAX ({$attempt['reason']}) and failed private storage");
    http_response_code(503);
    echo json_encode([
        'ok' => false,
        'error' => 'Delivery and backup storage unavailable',
        'reason' => $attempt['reason'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(502);
echo json_encode([
    'ok' => false,
    'error' => 'MAX API delivery failed (saved to backup)',
    'reason' => $attempt['reason'],
    'lead_id' => $leadId,
], JSON_UNESCAPED_UNICODE);
