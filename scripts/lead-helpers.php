<?php
/**
 * Общие функции формирования полей Битрикс24 и текста MAX,
 * а также безопасной работы с журналом и дедупликацией.
 */

function buildB24LeadFields(array $config, array $data, string $leadId, string $text, array $attr): array {
    $assignedId = (int)($config['b24_assigned_by_id'] ?? 18849);
    $brand = trim((string)($data['brand'] ?? ''));
    $service = trim((string)($data['service_type'] ?? ($data['topic'] ?? 'Заявка с сайта')));
    $name = trim((string)($data['name'] ?? ''));
    $contact = trim((string)($data['contact'] ?? ''));
    $submitPage = trim((string)($attr['submit_page'] ?? '/'));
    $yclid = trim((string)($attr['yclid'] ?? ''));
    $ymCid = trim((string)($attr['ym_client_id'] ?? ''));

    $titleParts = ['be-brand-spb.ru', $service];
    if ($brand !== '') $titleParts[] = $brand;
    $titleParts[] = '#' . $leadId;

    $fields = [
        'TITLE' => implode(' | ', $titleParts),
        'NAME' => $name !== '' ? $name : 'Клиент с сайта be-brand-spb.ru',
        'SOURCE_ID' => 'WEB',
        'SOURCE_DESCRIPTION' => 'https://be-brand-spb.ru' . $submitPage . ' | lead_id=' . $leadId . ($yclid !== '' ? ' | yclid=' . $yclid : '') . ($ymCid !== '' ? ' | ym_cid=' . $ymCid : ''),
        'ASSIGNED_BY_ID' => $assignedId,
        'COMMENTS' => $text,
    ];
    if ($brand !== '') {
        $fields['UF_CRM_1429188568'] = $brand;
    }
    if (preg_match('/\d{7,}/', preg_replace('/\D+/', '', $contact))) {
        $fields['PHONE'] = [['VALUE' => $contact, 'VALUE_TYPE' => 'WORK']];
    }
    foreach (['utm_source' => 'UTM_SOURCE', 'utm_medium' => 'UTM_MEDIUM', 'utm_campaign' => 'UTM_CAMPAIGN', 'utm_content' => 'UTM_CONTENT', 'utm_term' => 'UTM_TERM'] as $ak => $bk) {
        $v = trim((string)($attr[$ak] ?? ''));
        if ($v !== '') $fields[$bk] = $v;
    }
    return $fields;
}

function buildMaxLeadText(array $data, string $leadId, int $nowTs): string {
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
    return implode("\n", $lines);
}

function httpRequestJson(string $method, string $url, array $headers = [], ?string $payload = null): array {
    $httpCode = 0;
    $respBody = '';
    $errMsg = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $payload ?? '';
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $errMsg = curl_error($ch);
        curl_close($ch);
        $respBody = is_string($resp) ? $resp : '';
        if ($errno !== 0) {
            return ['transport_ok' => false, 'http' => $httpCode, 'body' => $respBody, 'err' => $errMsg];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $payload ?? '',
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
            return ['transport_ok' => false, 'http' => 0, 'body' => '', 'err' => 'No HTTP response'];
        }
    }
    return ['transport_ok' => true, 'http' => $httpCode, 'body' => $respBody, 'err' => ''];
}

/**
 * Проверяет наличие уже созданного лида в Битрикс24 по уникальному lead_id.
 * Возвращает: ['checked' => true, 'found_id' => int|null] или ['checked' => false, 'reason' => string].
 */
function findExistingB24Lead(array $config, string $leadId): array {
    $wh = trim((string)($config['b24_webhook_url'] ?? ''));
    if ($wh === '') return ['checked' => false, 'reason' => 'not_configured'];
    $assignedId = (int)($config['b24_assigned_by_id'] ?? 18849);
    $query = http_build_query([
        'filter' => [
            'ASSIGNED_BY_ID' => $assignedId,
            '%SOURCE_DESCRIPTION' => 'lead_id=' . $leadId,
        ],
        'select' => ['ID', 'SOURCE_DESCRIPTION'],
    ]);
    $url = rtrim($wh, '/') . '/crm.lead.list.json?' . $query;
    $res = httpRequestJson('GET', $url, ['Accept: application/json']);
    if (!$res['transport_ok'] || $res['http'] < 200 || $res['http'] >= 300) {
        return ['checked' => false, 'reason' => 'http_' . $res['http']];
    }
    $json = json_decode($res['body'], true);
    if (!is_array($json) || !isset($json['result']) || !is_array($json['result'])) {
        return ['checked' => false, 'reason' => 'invalid_json'];
    }
    foreach ($json['result'] as $item) {
        $sd = (string)($item['SOURCE_DESCRIPTION'] ?? '');
        if (strpos($sd, 'lead_id=' . $leadId) !== false && !empty($item['ID'])) {
            return ['checked' => true, 'found_id' => (int)$item['ID']];
        }
    }
    return ['checked' => true, 'found_id' => null];
}

/**
 * Атомарная перезапись файла журнала через временный файл + rename.
 */
function atomicWriteLines(string $journalFile, array $lines): bool {
    $tmpFile = $journalFile . '.tmp.' . getmypid();
    $payload = empty($lines) ? '' : (implode("\n", $lines) . "\n");
    $fp = fopen($tmpFile, 'wb');
    if (!$fp) return false;
    $written = fwrite($fp, $payload);
    $flushed = fflush($fp);
    fclose($fp);
    if ($written === false || !$flushed) {
        @unlink($tmpFile);
        return false;
    }
    if (!rename($tmpFile, $journalFile)) {
        @unlink($tmpFile);
        return false;
    }
    return true;
}
