<?php
/**
 * Фоновая обработка недоставленных заявок (pending_retry) из private_leads/leads.jsonl.
 * Запускается по Cron (например, каждые 5 минут) вне публичной директории www/.
 */
if (php_sapi_name() !== 'cli' && !defined('ALLOW_RETRY_INCLUDE')) {
    http_response_code(403);
    exit('CLI only');
}

$privateDir = __DIR__;
$configFile = $privateDir . '/lead-config.php';
$journalFile = $privateDir . '/leads.jsonl';

if (!is_file($configFile) || !is_file($journalFile)) {
    exit(0);
}
$config = require $configFile;
if (!is_array($config)) {
    exit(1);
}

$jfp = fopen($journalFile, 'c+');
if (!$jfp || !flock($jfp, LOCK_EX)) {
    if ($jfp) fclose($jfp);
    exit(1);
}

$raw = stream_get_contents($jfp);
$lines = $raw !== '' ? explode("\n", trim($raw)) : [];
$updatedLines = [];
$processed = 0;

foreach ($lines as $ln) {
    if ($ln === '') continue;
    $row = json_decode($ln, true);
    if (!is_array($row)) {
        $updatedLines[] = $ln;
        continue;
    }

    $data = $row['data'] ?? [];
    $attr = is_array($data['attribution'] ?? null) ? $data['attribution'] : [];
    $leadId = $row['lead_id'] ?? ('bb-' . date('Ymd-His'));

    $maxStatus = $row['max']['status'] ?? 'delivered';
    $maxAttempts = (int)($row['max']['attempts'] ?? 1);
    $b24Status = $row['b24']['status'] ?? 'delivered';
    $b24Attempts = (int)($row['b24']['attempts'] ?? 1);

    // Повтор только для тех каналов, где статус pending_retry и попыток < 5
    if ($b24Status === 'pending_retry' && $b24Attempts < 5 && !empty($config['b24_webhook_url'])) {
        $b24Attempts++;
        $wh = rtrim((string)$config['b24_webhook_url'], '/') . '/crm.lead.add.json';
        $brand = trim((string)($data['brand'] ?? ''));
        $service = trim((string)($data['service_type'] ?? ($data['topic'] ?? 'Заявка с сайта')));
        $name = trim((string)($data['name'] ?? ''));
        $contact = trim((string)($data['contact'] ?? ''));
        $fields = [
            'TITLE' => 'be-brand-spb.ru | ' . $service . ($brand !== '' ? ' | ' . $brand : '') . ' | #' . $leadId,
            'NAME' => $name !== '' ? $name : 'Клиент с сайта be-brand-spb.ru',
            'SOURCE_ID' => 'WEB',
            'SOURCE_DESCRIPTION' => 'https://be-brand-spb.ru (retry) | lead_id=' . $leadId,
            'ASSIGNED_BY_ID' => (int)($config['b24_assigned_by_id'] ?? 18849),
            'COMMENTS' => 'Повторная доставка заявки #' . $leadId . "\nКонтакт: " . $contact,
        ];
        if ($brand !== '') $fields['UF_CRM_1429188568'] = $brand;
        if (preg_match('/\d{7,}/', preg_replace('/\D+/', '', $contact))) {
            $fields['PHONE'] = [['VALUE' => $contact, 'VALUE_TYPE' => 'WORK']];
        }
        $ch = curl_init($wh);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_POSTFIELDS => json_encode(['fields' => $fields], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = (string)curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode($resp, true);
        if ($http >= 200 && $http < 300 && is_array($json) && !empty($json['result'])) {
            $row['b24'] = ['status' => 'delivered', 'lead_id' => (int)$json['result'], 'reason' => null, 'http' => $http, 'attempts' => $b24Attempts];
        } else {
            $row['b24']['attempts'] = $b24Attempts;
            $row['b24']['http'] = $http;
        }
        $processed++;
    }

    if ($maxStatus === 'pending_retry' && $maxAttempts < 5 && !empty($config['max_bot_token'])) {
        $maxAttempts++;
        $apiBase = rtrim((string)($config['max_api_base'] ?? 'https://platform-api.max.ru'), '/');
        $url = $apiBase . '/messages?chat_id=' . urlencode((string)$config['max_chat_id']);
        $text = "🔁 Повторная доставка заявки #{$leadId}\nКонтакт: " . ($data['contact'] ?? '') . "\nИмя: " . ($data['name'] ?? '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $config['max_bot_token'], 'Content-Type: application/json; charset=utf-8'],
            CURLOPT_POSTFIELDS => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = (string)curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode($resp, true);
        $mid = $json['message']['body']['mid'] ?? null;
        if ($http >= 200 && $http < 300 && is_string($mid) && $mid !== '') {
            $row['max'] = ['status' => 'delivered', 'mid' => $mid, 'reason' => null, 'http' => $http, 'attempts' => $maxAttempts];
        } else {
            $row['max']['attempts'] = $maxAttempts;
            $row['max']['http'] = $http;
        }
        $processed++;
    }

    $updatedLines[] = json_encode($row, JSON_UNESCAPED_UNICODE);
}

if ($processed > 0) {
    ftruncate($jfp, 0);
    rewind($jfp);
    fwrite($jfp, empty($updatedLines) ? '' : implode("\n", $updatedLines) . "\n");
    fflush($jfp);
}
flock($jfp, LOCK_UN);
fclose($jfp);
echo "Retry processed: {$processed}\n";
