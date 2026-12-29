/**
 * BeBrand Analytics, Attribution & Event Tracking (Яндекс Метрика 116275409)
 * Без передачи персональных данных (имя, телефон, текст задачи не передаются).
 * Успешная заявка фиксируется только после подтверждения сервера.
 */
(function () {
  var METRIKA_ID = 116275409;
  var STORAGE_KEY = 'bebrand_attr_v1';

  window.BEBRAND_ANALYTICS_CONFIG = {
    yandexMetrikaId: METRIKA_ID
  };

  // Официальный код установки Яндекс Метрики (один раз, без дублей, Вебвизор выключен)
  if (!window.ym) {
    (function (m, e, t, r, i, k, a) {
      m[i] = m[i] || function () { (m[i].a = m[i].a || []).push(arguments); };
      m[i].l = 1 * new Date();
      for (var j = 0; j < document.scripts.length; j++) {
        if (document.scripts[j].src === r) { return; }
      }
      k = e.createElement(t);
      a = e.getElementsByTagName(t)[0];
      k.async = 1;
      k.src = r;
      a.parentNode.insertBefore(k, a);
    })(window, document, 'script', 'https://mc.yandex.ru/metrika/tag.js?id=' + METRIKA_ID, 'ym');

    try {
      window.ym(METRIKA_ID, 'init', {
        ssr: true,
        clickmap: true,
        ecommerce: 'dataLayer',
        referrer: document.referrer,
        url: location.href,
        accurateTrackBounce: true,
        trackLinks: true
      });
    } catch (e) {}
  }

  // Безопасное сохранение атрибуции (UTM, yclid, точка входа, первый/последний источник)
  function safeGetStorage(key) {
    try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { return null; }
  }
  function safeSetStorage(key, val) {
    try { localStorage.setItem(key, JSON.stringify(val)); } catch (e) {}
  }

  function captureAttribution() {
    var params = {};
    try {
      var sp = new URLSearchParams(window.location.search);
      ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid'].forEach(function (k) {
        var v = sp.get(k);
        if (v) params[k] = v.slice(0, 200);
      });
    } catch (e) {}

    var stored = safeGetStorage(STORAGE_KEY) || {};
    var nowUrl = window.location.pathname + window.location.search;
    var ref = document.referrer || '';
    var isExternalRef = ref && ref.indexOf(window.location.hostname) === -1;

    if (!stored.first_landing_page) {
      stored.first_landing_page = nowUrl;
      stored.first_referrer = isExternalRef ? ref : (ref ? 'direct_internal' : 'direct');
      stored.first_utm = Object.keys(params).length ? params : null;
    }

    stored.last_landing_page = nowUrl;
    if (isExternalRef) {
      stored.last_referrer = ref;
    } else if (!stored.last_referrer) {
      stored.last_referrer = 'direct';
    }
    if (Object.keys(params).length) {
      stored.last_utm = params;
      Object.keys(params).forEach(function (k) { stored[k] = params[k]; });
    }

    safeSetStorage(STORAGE_KEY, stored);
    return stored;
  }

  var currentAttr = captureAttribution();

  function getYmClientId() {
    try {
      var m = document.cookie.match(/(?:^|;\s*)_ym_uid=([^;]+)/);
      if (m && m[1]) return decodeURIComponent(m[1]);
    } catch (e) {}
    return '';
  }

  window.bebrandGetAttribution = function (extra) {
    var attr = safeGetStorage(STORAGE_KEY) || currentAttr || {};
    var out = {
      utm_source: attr.utm_source || '',
      utm_medium: attr.utm_medium || '',
      utm_campaign: attr.utm_campaign || '',
      utm_content: attr.utm_content || '',
      utm_term: attr.utm_term || '',
      yclid: attr.yclid || '',
      ym_client_id: getYmClientId(),
      first_landing_page: attr.first_landing_page || (window.location.pathname + window.location.search),
      submit_page: window.location.pathname + window.location.search,
      first_referrer: attr.first_referrer || 'direct',
      last_referrer: attr.last_referrer || 'direct'
    };
    if (extra && typeof extra === 'object') {
      Object.keys(extra).forEach(function (k) { out[k] = extra[k]; });
    }
    return out;
  };

  function track(goalName, params) {
    try {
      if (typeof window.ym === 'function') {
        window.ym(METRIKA_ID, 'reachGoal', goalName, params || {});
      }
    } catch (e) {}
  }

  window.bebrandTrack = track;

  document.addEventListener('DOMContentLoaded', function () {
    // 1. Начало заполнения формы (1 раз на каждую форму)
    ['hero-check-form', 'contact-request-form'].forEach(function (formId) {
      var form = document.getElementById(formId);
      if (!form) return;
      var started = false;
      function onStart() {
        if (started) return;
        started = true;
        window.bebrandTrack('form_start', { form_id: formId });
      }
      form.addEventListener('focusin', onStart);
      form.addEventListener('input', onStart);
    });

    // 2. Нажатие на телефон (без передачи номера как ПДн)
    document.querySelectorAll('a[href^="tel:"]').forEach(function (a) {
      a.addEventListener('click', function () {
        window.bebrandTrack('phone_click', { location: a.closest('header') ? 'header' : (a.closest('footer') ? 'footer' : 'page') });
      });
    });

    // 3. Переход в мессенджеры / соцсети
    document.querySelectorAll('a[href*="t.me"], a[href*="max.ru"], a[href*="vk.ru"], a[href*="wa.me"]').forEach(function (a) {
      a.addEventListener('click', function () {
        var href = a.getAttribute('href') || '';
        var channel = href.indexOf('t.me') !== -1 ? 'telegram' :
                      href.indexOf('max.ru') !== -1 ? 'max' :
                      href.indexOf('vk.ru') !== -1 ? 'vk' : 'messenger';
        window.bebrandTrack('messenger_click', { channel: channel });
      });
    });

    // 4. Заказ обратного звонка / открытие формы проверки
    var openFormBtn = document.getElementById('hero-open-form-btn');
    if (openFormBtn) {
      openFormBtn.addEventListener('click', function () {
        window.bebrandTrack('callback_click', { source: 'hero_card' });
      });
    }
    document.querySelectorAll('a[href$="#hero-check"]').forEach(function (a) {
      a.addEventListener('click', function () {
        window.bebrandTrack('callback_click', { source: a.closest('header') ? 'header' : 'page' });
      });
    });
  });
})();
