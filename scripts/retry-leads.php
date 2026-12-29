<?php
/**
 * Фоновая обработка недоставленных заявок (pending_retry) из private_leads/leads.jsonl.
 * - Не удерживает LOCK_EX на журнале во время сетевых запросов.
 * - Перед повтором crm.lead.add проверяет наличие лида по lead_id через crm.lead.list.
 * - Сохраняет все UTM, yclid, ClientID и исходные данные через buildB24LeadFields / buildMaxLeadText.
 * - После исчерпания 5 попыток переводит в exhausted_failed и уведомляет владельца.
 * - Возвращает раздельную статистику: delivered, failed, skipped, still_pending, exhausted.
 */
if (php_sapi_name() !== 'cli' && !defined('ALLOW_RETRY_INCLUDE')) {
    http_response_code(403);
    exit('CLI only');
}

$privateDir = __DIR__;
$configFile = $privateDir . '/lead-config.php';
$helpersFile = $privateDir . '/lead-helpers.php';
$journalFile = $privateDir . '/leads.jsonl';

if (!is_file($configFile) || !is_file($helpersFile) || !is_file($journalFile)) {
    echo json_encode(['delivered' => 0, 'failed' => 0, 'skipped' => 0, 'still_pending' => 0, 'exhausted' => 0]) . "\n";
    exit(0);
}

require_once $helpersFile;
$config = require $configFile;
if (!is_array($config)) {
    exit(1);
}

// ШАГ А: Короткое чтение снимка кандидатов под LOCK_EX (не блокирует сеть!)
$candidates = [];
$jfp = fopen($journalFile, 'r');
if (!$jfp || !flock($jfp, LOCK_SH)) {
    if ($jfp) fclose($jfp);
    exit(1);
}
$raw = stream_get_contents($jfp);
flock($jfp, LOCK_UN);
fclose($jfp);

$lines = $raw !== '' ? explode("\n", trim($raw)) : [];
foreach ($lines as $ln) {
    if ($ln === '') continue;
    $row = json_decode($ln, true);
    if (!is_array($row) || empty($row['lead_id'])) continue;
    $mSt = $row['max']['status'] ?? 'delivered';
    $bSt = $row['b24']['status'] ?? 'delivered';
    if ($mSt === 'pending_retry' || $bSt === 'pending_retry') {
        $candidates[] = $row;
    }
}

$stats = [
    'delivered' => 0,
    'failed' => 0,
    'skipped' => 0,
    'still_pending' => 0,
    'exhausted' => 0,
];

if (empty($candidates)) {
    echo json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

// ШАГ Б: Сетевые вызовы БЕЗ удержания блокировки журнала!
$updatesByLeadId = [];
$maxRetriesPerChannel = 5;

foreach ($candidates as $row) {
    $leadId = $row['lead_id'];
    $data = is_array($row['data'] ?? null) ? $row['data'] : [];
    $attr = is_array($data['attribution'] ?? null) ? $data['attribution'] : [];
    $ts = (int)($row['ts'] ?? time());
    $text = buildMaxLeadText($data, $leadId, $ts);

    $b24 = $row['b24'] ?? ['status' => 'delivered', 'attempts' => 1];
    $max = $row['max'] ?? ['status' => 'delivered', 'attempts' => 1];

    // 1. Битрикс24 retry
    if (($b24['status'] ?? '') === 'pending_retry') {
        $att = (int)($b24['attempts'] ?? 1);
        if ($att >= $maxRetriesPerChannel) {
            $b24['status'] = 'exhausted_failed';
            $stats['exhausted']++;
        } elseif (!empty($config['b24_webhook_url'])) {
            $check = findExistingB24Lead($config, $leadId);
            if (!$check['checked']) {
                // Невозможно проверить наличие лида -> НЕ создаём дубль вслепую
                $b24['reason'] = 'dedup_check_unavailable:' . ($check['reason'] ?? '');
                $stats['skipped']++;
                $stats['still_pending']++;
            } elseif (!empty($check['found_id'])) {
                $b24['status'] = 'delivered';
                $b24['lead_id'] = (int)$check['found_id'];
                $b24['reason'] = null;
                $stats['delivered']++;
            } else {
                $b24['attempts'] = $att + 1;
                $wh = rtrim((string)$config['b24_webhook_url'], '/') . '/crm.lead.add.json';
                $fields = buildB24LeadFields($config, $data, $leadId, $text, $attr);
                $payload = json_encode(['fields' => $fields, 'params' => ['REGISTER_SONET_EVENT' => 'Y']], JSON_UNESCAPED_UNICODE);
                $res = httpRequestJson('POST', $wh, ['Content-Type: application/json; charset=utf-8'], $payload);
                $json = json_decode($res['body'], true);
                if ($res['transport_ok'] && $res['http'] >= 200 && $res['http'] < 300 && is_array($json) && !empty($json['result'])) {
                    $b24['status'] = 'delivered';
                    $b24['lead_id'] = (int)$json['result'];
                    $b24['reason'] = null;
                    $b24['http'] = $res['http'];
                    $stats['delivered']++;
                } else {
                    $b24['http'] = $res['http'];
                    $b24['reason'] = is_array($json) && !empty($json['error']) ? (string)$json['error'] : ('http_' . $res['http']);
                    if ($b24['attempts'] >= $maxRetriesPerChannel) {
                        $b24['status'] = 'exhausted_failed';
                        $stats['exhausted']++;
                    } else {
                        $stats['still_pending']++;
                    }
                    $stats['failed']++;
                }
            }
        }
    }

    // 2. MAX retry (со всеми полями и метками)
    if (($max['status'] ?? '') === 'pending_retry') {
        $att = (int)($max['attempts'] ?? 1);
        if ($att >= $maxRetriesPerChannel) {
            $max['status'] = 'exhausted_failed';
            $stats['exhausted']++;
        } elseif (!empty($config['max_bot_token'])) {
            $max['attempts'] = $att + 1;
            $apiBase = rtrim((string)($config['max_api_base'] ?? 'https://platform-api.max.ru'), '/');
            $url = $apiBase . '/messages?chat_id=' . urlencode((string)$config['max_chat_id']);
            $maxBodyText = $text . (!empty($b24['lead_id']) ? ("\nБитрикс24: лид #" . $b24['lead_id']) : '');
            $res = httpRequestJson(
                'POST',
                $url,
                ['Authorization: ' . $config['max_bot_token'], 'Content-Type: application/json; charset=utf-8'],
                json_encode(['text' => $maxBodyText], JSON_UNESCAPED_UNICODE)
            );
            $json = json_decode($res['body'], true);
            $mid = $json['message']['body']['mid'] ?? null;
            if ($res['transport_ok'] && $res['http'] >= 200 && $res['http'] < 300 && is_string($mid) && trim($mid) !== '') {
                $max['status'] = 'delivered';
                $max['mid'] = $mid;
                $max['reason'] = null;
                $max['http'] = $res['http'];
                $stats['delivered']++;
            } else {
                $max['http'] = $res['http'];
                $max['reason'] = 'http_' . $res['http'];
                if ($max['attempts'] >= $maxRetriesPerChannel) {
                    $max['status'] = 'exhausted_failed';
                    $stats['exhausted']++;
                } else {
                    $stats['still_pending']++;
                }
                $stats['failed']++;
            }
        }
    }

    // 3. Уведомление владельца после исчерпания попыток (однократно)
    $b24Exhausted = (($b24['status'] ?? '') === 'exhausted_failed' && empty($b24['owner_notified']));
    $maxExhausted = (($max['status'] ?? '') === 'exhausted_failed' && empty($max['owner_notified']));
    if ($b24Exhausted || $maxExhausted) {
        $notifyEmail = $config['owner_email'] ?? 's.tihomirova@be-brand.ru';
        if ($notifyEmail && function_exists('mail')) {
            $subj = '=?UTF-8?B?' . base64_encode("КРИТИЧНО: заявка #{$leadId} не доставлена после 5 попыток") . '?=';
            $headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: no-reply@be-brand-spb.ru\r\n";
            mail($notifyEmail, $subj, $text . "\n\nB24: " . ($b24['status'] ?? '') . " (" . ($b24['reason'] ?? '') . ")\nMAX: " . ($max['status'] ?? '') . " (" . ($max['reason'] ?? '') . ")", $headers);
        }
        if ($b24Exhausted) $b24['owner_notified'] = true;
        if ($maxExhausted) $max['owner_notified'] = true;
    }

    $row['b24'] = $b24;
    $row['max'] = $max;
    $updatesByLeadId[$leadId] = $row;
}

// ШАГ В: Короткое атомарное слияние результатов под LOCK_EX (не теряет новые заявки, пришедшие во время Шага Б!)
$wfp = fopen($journalFile, 'c+');
if ($wfp && flock($wfp, LOCK_EX)) {
    $curRaw = stream_get_contents($wfp);
    $curLines = $curRaw !== '' ? explode("\n", trim($curRaw)) : [];
    $merged = [];
    foreach ($curLines as $ln) {
        if ($ln === '') continue;
        $r = json_decode($ln, true);
        if (!is_array($r)) continue;
        $lid = $r['lead_id'] ?? '';
        if ($lid !== '' && isset($updatesByLeadId[$lid])) {
            $merged[] = json_encode($updatesByLeadId[$lid], JSON_UNESCAPED_UNICODE);
            unset($updatesByLeadId[$lid]);
        } else {
            $merged[] = $ln;
        }
    }
    atomicWriteLines($journalFile, $merged);
    flock($wfp, LOCK_UN);
    fclose($wfp);
} elseif ($wfp) {
    fclose($wfp);
}

echo json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n";
