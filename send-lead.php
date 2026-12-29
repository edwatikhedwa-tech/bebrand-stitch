<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

function resolvePrivateDir(): ?string {
    $envDir = getenv('BEBRAND_PRIVATE_DIR');
    if ($envDir && is_dir($envDir) && is_writable($envDir)) {
        return $envDir;
    }
    $candidates = [
        dirname(__DIR__, 2) . '/private_leads',
        dirname(__DIR__) . '/private_leads',
    ];
    foreach ($candidates as $dir) {
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
    }
    return null;
}

$privateDir = resolvePrivateDir();

$helperCandidates = array_filter([
    $privateDir ? $privateDir . '/lead-helpers.php' : null,
    __DIR__ . '/scripts/lead-helpers.php',
]);
$helpersLoaded = false;
foreach ($helperCandidates as $hf) {
    if (is_file($hf) && is_readable($hf)) {
        require_once $hf;
        $helpersLoaded = true;
        break;
    }
}
if (!$helpersLoaded) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server helpers missing'], JSON_UNESCAPED_UNICODE);
    exit;
}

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

$brand = trim((string)($data['brand'] ?? ''));
$contact = trim((string)($data['contact'] ?? ''));
$message = trim((string)($data['message'] ?? ''));
$requestId = trim((string)($data['request_id'] ?? ''));

if ($contact === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Укажите телефон или Telegram'], JSON_UNESCAPED_UNICODE);
    exit;
}

$nowTs = time();
$leadId = 'bb-' . gmdate('Ymd-His', $nowTs + 3 * 3600) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
$dedupRaw = $requestId !== '' ? ('req:' . $requestId) : ('hash:' . mb_strtolower($contact . '|' . $brand . '|' . $message, 'UTF-8'));
$dedupKey = hash('sha256', $dedupRaw);

$storageAvailable = ($privateDir !== null);
$dedupFile = $privateDir ? ($privateDir . '/dedup.json') : null;
$journalFile = $privateDir ? ($privateDir . '/leads.jsonl') : null;
$journalLockFile = $privateDir ? ($privateDir . '/journal.lock') : null;

// Атомарное резервирование ключа: различаем done (подтверждённый дубль) и in_flight (ещё выполняется -> 409)
function reserveDedupKey(?string $dedupFile, string $dedupKey, string $leadId, int $nowTs, bool &$storageOk): array {
    if (!$dedupFile) return ['state' => 'proceed'];
    $fp = fopen($dedupFile, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) {
        $storageOk = false;
        if ($fp) fclose($fp);
        return ['state' => 'proceed'];
    }
    $content = stream_get_contents($fp);
    $map = json_decode($content ?: '{}', true);
    if (!is_array($map)) $map = [];

    foreach ($map as $k => $entry) {
        $age = $nowTs - (int)($entry['ts'] ?? 0);
        $st = $entry['status'] ?? 'done';
        if (($st === 'in_flight' && $age > 30) || ($st !== 'in_flight' && $age > 120)) {
            unset($map[$k]);
        }
    }

    if (isset($map[$dedupKey])) {
        $existing = $map[$dedupKey];
        $st = $existing['status'] ?? 'done';
        $existingId = $existing['lead_id'] ?? $leadId;
        flock($fp, LOCK_UN);
        fclose($fp);
        if ($st === 'in_flight') {
            return ['state' => 'in_flight', 'lead_id' => $existingId];
        }
        return ['state' => 'duplicate', 'lead_id' => $existingId];
    }

    $map[$dedupKey] = ['ts' => $nowTs, 'lead_id' => $leadId, 'status' => 'in_flight'];
    ftruncate($fp, 0);
    rewind($fp);
    if (fwrite($fp, json_encode($map, JSON_UNESCAPED_UNICODE)) === false) {
        $storageOk = false;
    }
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return ['state' => 'proceed'];
}

function finalizeDedupKey(?string $dedupFile, string $dedupKey, string $leadId, bool $anyDelivered, int $nowTs): void {
    if (!$dedupFile) return;
    $fp = fopen($dedupFile, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) {
        if ($fp) fclose($fp);
        return;
    }
    $content = stream_get_contents($fp);
    $map = json_decode($content ?: '{}', true);
    if (!is_array($map)) $map = [];

    if ($anyDelivered) {
        $map[$dedupKey] = ['ts' => $nowTs, 'lead_id' => $leadId, 'status' => 'done'];
    } else {
        unset($map[$dedupKey]);
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($map, JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

$dedupRes = reserveDedupKey($dedupFile, $dedupKey, $leadId, $nowTs, $storageAvailable);
if ($dedupRes['state'] === 'in_flight') {
    http_response_code(409);
    echo json_encode([
        'ok' => false,
        'in_flight' => true,
        'error' => 'Заявка уже отправляется, дождитесь ответа',
        'lead_id' => $dedupRes['lead_id'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($dedupRes['state'] === 'duplicate') {
    echo json_encode(['ok' => true, 'duplicate' => true, 'lead_id' => $dedupRes['lead_id']], JSON_UNESCAPED_UNICODE);
    exit;
}

$attr = is_array($data['attribution'] ?? null) ? $data['attribution'] : [];
$text = buildMaxLeadText($data, $leadId, $nowTs);

function sendToMax(array $config, string $text): array {
    $chatId = $config['max_chat_id'] ?? '';
    $token = $config['max_bot_token'] ?? '';
    if ($chatId === '' || $token === '') {
        return ['ok' => false, 'http' => 0, 'reason' => 'not_configured', 'retryable' => false];
    }
    $apiBase = rtrim((string)($config['max_api_base'] ?? 'https://platform-api.max.ru'), '/');
    $url = $apiBase . '/messages?chat_id=' . urlencode((string)$chatId);
    $payload = json_encode(['text' => $text], JSON_UNESCAPED_UNICODE);
    $headers = ['Authorization: ' . $token, 'Content-Type: application/json; charset=utf-8'];

    $res = httpRequestJson('POST', $url, $headers, $payload);
    if (!$res['transport_ok']) {
        return ['ok' => false, 'http' => $res['http'], 'reason' => 'transport_error', 'retryable' => true];
    }
    $httpCode = $res['http'];
    $body = $res['body'];
    if ($httpCode === 401 || $httpCode === 403) return ['ok' => false, 'http' => $httpCode, 'reason' => 'auth_error', 'retryable' => false];
    if ($httpCode === 429) return ['ok' => false, 'http' => 429, 'reason' => 'rate_limited', 'retryable' => true];
    if ($httpCode >= 500 || $httpCode === 0) return ['ok' => false, 'http' => $httpCode, 'reason' => 'server_error', 'retryable' => true];
    if ($httpCode < 200 || $httpCode >= 300) return ['ok' => false, 'http' => $httpCode, 'reason' => 'client_error', 'retryable' => false];
    if (trim($body) === '') return ['ok' => false, 'http' => $httpCode, 'reason' => 'empty_body', 'retryable' => true];
    $json = json_decode($body, true);
    if (!is_array($json)) return ['ok' => false, 'http' => $httpCode, 'reason' => 'invalid_json', 'retryable' => false];
    $mid = $json['message']['body']['mid'] ?? null;
    if (!is_string($mid) || trim($mid) === '') return ['ok' => false, 'http' => $httpCode, 'reason' => 'missing_mid', 'retryable' => false];
    return ['ok' => true, 'http' => $httpCode, 'mid' => $mid];
}

function sendToBitrix24(array $config, array $data, string $leadId, string $text, array $attr): array {
    $wh = trim((string)($config['b24_webhook_url'] ?? ''));
    if ($wh === '') {
        return ['ok' => false, 'http' => 0, 'status' => 'disabled', 'reason' => 'not_configured', 'retryable' => false, 'subscription_expired' => false];
    }
    $url = rtrim($wh, '/') . '/crm.lead.add.json';
    $fields = buildB24LeadFields($config, $data, $leadId, $text, $attr);
    $payload = json_encode(['fields' => $fields, 'params' => ['REGISTER_SONET_EVENT' => 'Y']], JSON_UNESCAPED_UNICODE);

    $res = httpRequestJson('POST', $url, ['Content-Type: application/json; charset=utf-8'], $payload);
    if (!$res['transport_ok']) {
        return ['ok' => false, 'http' => $res['http'], 'status' => 'pending_retry', 'reason' => 'transport_error', 'retryable' => true, 'subscription_expired' => false];
    }
    $http = $res['http'];
    $body = $res['body'];
    $json = json_decode($body, true);
    $errCode = is_array($json) ? (string)($json['error'] ?? '') : '';
    $subExpired = ($http === 401 || $http === 403 || stripos($errCode, 'EXPIRED') !== false || stripos($errCode, 'PAYMENT') !== false || stripos($errCode, 'SUBSCRIPTION') !== false || stripos($errCode, 'ACCESS_DENIED') !== false);

    if ($http >= 200 && $http < 300 && is_array($json) && isset($json['result']) && is_numeric($json['result']) && (int)$json['result'] > 0) {
        return ['ok' => true, 'http' => $http, 'status' => 'delivered', 'b24_lead_id' => (int)$json['result'], 'subscription_expired' => false];
    }
    $retryable = (!$subExpired && ($http === 429 || $http >= 500 || $http === 0 || trim($body) === ''));
    return [
        'ok' => false,
        'http' => $http,
        'status' => 'pending_retry',
        'reason' => $errCode !== '' ? $errCode : ('http_' . $http),
        'retryable' => $retryable,
        'subscription_expired' => $subExpired,
    ];
}

// Доставка в Битрикс24: при неопределённом ответе перед повтором проверяем crm.lead.list!
$b24Attempts = 1;
$b24Res = sendToBitrix24($config, $data, $leadId, $text, $attr);
if (!$b24Res['ok'] && !empty($b24Res['retryable'])) {
    usleep(300000);
    $existingCheck = findExistingB24Lead($config, $leadId);
    if (!empty($existingCheck['checked'])) {
        if (!empty($existingCheck['found_id'])) {
            $b24Res = ['ok' => true, 'http' => 200, 'status' => 'delivered', 'b24_lead_id' => (int)$existingCheck['found_id'], 'subscription_expired' => false];
        } else {
            $b24Attempts++;
            $b24Res = sendToBitrix24($config, $data, $leadId, $text, $attr);
        }
    } else {
        // Невозможно проверить наличие лида -> НЕ создаём дубль вслепую
        $b24Res['reason'] = 'dedup_check_unavailable';
    }
}

$maxText = $text;
if (!empty($b24Res['ok'])) {
    $maxText .= "\nБитрикс24: лид #" . $b24Res['b24_lead_id'];
} elseif (!empty($b24Res['subscription_expired'])) {
    $maxText .= "\n⚠️ Битрикс24: проверьте подписку BitrixGPT + Маркетплейс (" . $b24Res['reason'] . ")";
} elseif (($b24Res['status'] ?? '') === 'pending_retry') {
    $maxText .= "\n⚠️ Битрикс24: ошибка передачи (" . $b24Res['reason'] . "), сохранено в очередь";
}

$maxAttempts = 1;
$maxRes = sendToMax($config, $maxText);
if (!$maxRes['ok'] && !empty($maxRes['retryable'])) {
    usleep(300000);
    $maxAttempts++;
    $maxRes = sendToMax($config, $maxText);
}

$anyDelivered = ($maxRes['ok'] || $b24Res['ok']);
finalizeDedupKey($dedupFile, $dedupKey, $leadId, $anyDelivered, $nowTs);

// Атомарная запись в закрытый журнал под коротким LOCK_EX + безопасная 30-дневная очистка
$savedToJournal = false;
if ($storageAvailable && $journalFile) {
    $recordArr = [
        'lead_id' => $leadId,
        'ts' => $nowTs,
        'max' => [
            'status' => $maxRes['ok'] ? 'delivered' : 'pending_retry',
            'mid' => $maxRes['mid'] ?? null,
            'reason' => $maxRes['ok'] ? null : ($maxRes['reason'] ?? 'unknown'),
            'http' => $maxRes['http'] ?? 0,
            'attempts' => $maxAttempts,
            'owner_notified' => false,
        ],
        'b24' => [
            'status' => $b24Res['ok'] ? 'delivered' : ($b24Res['status'] ?? 'pending_retry'),
            'lead_id' => $b24Res['b24_lead_id'] ?? null,
            'reason' => $b24Res['ok'] ? null : ($b24Res['reason'] ?? 'unknown'),
            'http' => $b24Res['http'] ?? 0,
            'subscription_expired' => !empty($b24Res['subscription_expired']),
            'attempts' => $b24Attempts,
            'owner_notified' => false,
        ],
        'data' => $data,
    ];
    $lockFp = $journalLockFile ? fopen($journalLockFile, 'c+') : false;
    if ($lockFp && flock($lockFp, LOCK_EX)) {
        $existing = is_file($journalFile) ? (string)file_get_contents($journalFile) : '';
        $linesArr = $existing !== '' ? explode("\n", trim($existing)) : [];
        $cutoff = $nowTs - (30 * 86400);
        $kept = [];
        foreach ($linesArr as $ln) {
            if ($ln === '') continue;
            $row = json_decode($ln, true);
            if (is_array($row) && (int)($row['ts'] ?? $nowTs) >= $cutoff) {
                $kept[] = $ln;
            }
        }
        $kept[] = json_encode($recordArr, JSON_UNESCAPED_UNICODE);
        $savedToJournal = atomicWriteLines($journalFile, $kept);
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    } else {
        if ($lockFp) fclose($lockFp);
    }
}

if (!$maxRes['ok'] || !empty($b24Res['subscription_expired'])) {
    $notifyEmail = $config['owner_email'] ?? 's.tihomirova@be-brand.ru';
    if ($notifyEmail && function_exists('mail')) {
        $subj = '=?UTF-8?B?' . base64_encode("Резерв: заявка #{$leadId} с сайта be-brand-spb.ru") . '?=';
        $headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: no-reply@be-brand-spb.ru\r\n";
        mail($notifyEmail, $subj, $maxText, $headers);
    }
}

if ($anyDelivered) {
    echo json_encode([
        'ok' => true,
        'lead_id' => $leadId,
        'max_ok' => $maxRes['ok'],
        'b24_ok' => $b24Res['ok'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$savedToJournal) {
    error_log("BeBrand lead {$leadId} failed all channels and failed private storage");
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Delivery and backup storage unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(502);
echo json_encode(['ok' => false, 'error' => 'Delivery failed (saved to backup)', 'lead_id' => $leadId], JSON_UNESCAPED_UNICODE);
