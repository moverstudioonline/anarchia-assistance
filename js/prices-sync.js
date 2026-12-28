// Споделени цени за страниците без панел: content/prices.json е
// източникът за телефон + цени на целия сайт, за да не се разминават
// областните, чуждоезичните и лендинг страниците с началната.
// Статичният HTML остава истината при липсващ/счупен файл или
// невалидна стойност — тогава нищо не се пипа и конзолата е чиста.
// AMP страницата няма този скрипт (AMP не позволява собствен JS);
// тя се обновява при запис през PHP на хостинга (виж HOSTING-CHECKLIST.md).
(function () {
  'use strict';
  var base = new URL('..', document.currentScript.src).pathname;
  var lang = (document.documentElement.lang || 'bg').toLowerCase();
  var decimal = lang === 'en' ? '.' : ',';

  function parseNumbers(text) {
    var out = [], re = /-?\d+(?:[.,]\d+)?/g, m, v = String(text || '');
    while ((m = re.exec(v)) !== null) {
      var before = v.slice(Math.max(0, m.index - 8), m.index);
      var after = v.slice(m.index + m[0].length, m.index + m[0].length + 10);
      var kind = 'fixed';
      if (/мин\.?\s*$/i.test(before) || /min\.?\s*€?\s*$/i.test(before)) kind = 'min';
      else if (/^\s*€?\s*\/(км|km)/i.test(after)) kind = 'perKm';
      else if (/^\s*%/.test(after)) kind = 'percent';
      out.push({ value: parseFloat(m[0].replace(',', '.')), kind: kind });
    }
    return out;
  }

  // Същите твърди правила като панела: 0, огромни суми, лева и
  // двусмисленото 1.500 не стигат до посетителя.
  function validPrice(value) {
    var v = String(value || '').trim();
    if (!v || v.length > 40 || /[\r\n]/.test(v)) return false;
    if (/(лв\.?|BGN|лев)/i.test(v)) return false;
    if (/\d\.\d{3}(?!\d)/.test(v)) return false;
    var numbers = parseNumbers(v);
    if (!numbers.length) return false;
    return numbers.every(function (n) {
      if (!(n.value > 0)) return false;
      if (n.kind === 'perKm') return n.value <= 20;
      if (n.kind === 'min') return n.value <= 2000;
      if (n.kind === 'percent') return n.value <= 200;
      return n.value <= 5000;
    });
  }

  function normalizePhone(text) {
    var raw = String(text || '').trim();
    if (/[A-Za-zА-Яа-яЁё]/.test(raw)) return '';
    var d = raw.replace(/[\s\-()]/g, '');
    if (/[^\d+]/.test(d) || d.indexOf('+', 1) !== -1) return '';
    if (d.indexOf('00359') === 0) d = '+359' + d.slice(5);
    else if (d.indexOf('+359') === 0) { /* готово */ }
    else if (d.indexOf('359') === 0 && d.length >= 11) d = '+' + d;
    else if (d.charAt(0) === '0') d = '+359' + d.slice(1);
    else return '';
    return /^\+359\d{8,9}$/.test(d) ? d : '';
  }

  function formatNumber(value, existingToken) {
    var decimals = /[.,]\d/.test(existingToken) ? 2 : (value % 1 ? 2 : 0);
    return value.toFixed(decimals).replace('.', decimal);
  }

  // Заменя числата в съществуващия надпис с новите, по ред, като пази
  // езиковия формат на страницата („€1.50/km“, „1,50 €/км“, „100 €’dan“).
  // Ако броят числа не съвпада, надписът не се пипа.
  function replaceNumbers(text, newValues) {
    var tokens = String(text).match(/-?\d+(?:[.,]\d+)?/g) || [];
    if (!tokens.length || tokens.length !== newValues.length) return null;
    var i = 0;
    return String(text).replace(/-?\d+(?:[.,]\d+)?/g, function (token) {
      return formatNumber(newValues[i++], token);
    });
  }

  function applyPhone(display) {
    var digits = normalizePhone(display);
    if (!digits) return;
    document.querySelectorAll('a[href^="tel:"]').forEach(function (a) { a.href = 'tel:' + digits; });
    document.querySelectorAll('a[href^="sms:"]').forEach(function (a) {
      a.href = a.href.replace(/^sms:[^?&]*/, 'sms:' + digits);
    });
    // Видимият номер в текста (български мобилен формат).
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
      acceptNode: function (node) {
        var tag = node.parentElement && node.parentElement.tagName;
        return (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEXTAREA')
          ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
      }
    });
    var nodes = [];
    while (walker.nextNode()) nodes.push(walker.currentNode);
    nodes.forEach(function (node) {
      if (/\b08\d{2} \d{2} \d{2} \d{2}\b/.test(node.nodeValue)) {
        node.nodeValue = node.nodeValue.replace(/\b08\d{2} \d{2} \d{2} \d{2}\b/g, display.trim());
      }
    });
  }

  function applyPrices(fields) {
    if (!fields || typeof fields !== 'object') return;
    if (typeof fields.phone === 'string') applyPhone(fields.phone);

    var clean = {};
    Object.keys(fields).forEach(function (key) {
      if (/^price_[a-z0-9_]+$/.test(key) && typeof fields[key] === 'string' && validPrice(fields[key])) {
        clean[key] = parseNumbers(fields[key]);
      }
    });

    // Ценови клетки в таблиците (вкл. лендинг, където клетката носи
    // и минимума: тогава числата са [ставка, минимум]).
    document.querySelectorAll('[data-price-key]').forEach(function (el) {
      var numbers = clean[el.dataset.priceKey];
      if (!numbers) return;
      var isOption = el.tagName === 'OPTION';
      var values = numbers.map(function (n) { return n.value; });
      // Клетката само със ставка („1,50 €/км“) не носи минимума — той е
      // в съседната бележка. Ако числата в JSON са [ставка, минимум],
      // а в клетката има едно число, се сменя само ставката.
      var tokenCount = (el.textContent.match(/-?\d+(?:[.,]\d+)?/g) || []).length;
      var nonMin = numbers.filter(function (n) { return n.kind !== 'min'; });
      if (!isOption && tokenCount === nonMin.length && values.length !== tokenCount) {
        values = nonMin.map(function (n) { return n.value; });
      }
      // Опцията винаги носи [ставка, минимум]; ако в JSON няма минимум,
      // пазим статичния минимум от етикета.
      if (isOption && values.length === 1) {
        var existing = parseNumbers(el.textContent);
        if (existing.length === 2) values = [values[0], existing[1].value];
      }
      var next = replaceNumbers(el.textContent, values);
      if (next !== null) el.textContent = next;
      if (isOption) {
        el.dataset.rate = numbers[0].value;
        var min = numbers.filter(function (n) { return n.kind === 'min'; })[0];
        if (min) el.dataset.min = min.value;
      }
    });

    // Бележки „мин. X €“ до ставките: обновяват се само ако минимумът
    // е записан в споделената цена („1,50 €/км мин. 80 €“).
    document.querySelectorAll('[data-price-min-key]').forEach(function (el) {
      if (el.hasAttribute('data-price-key')) return; // лендинг: вече е обработена
      var numbers = clean[el.dataset.priceMinKey];
      if (!numbers) return;
      var min = numbers.filter(function (n) { return n.kind === 'min'; })[0];
      if (!min) return;
      var next = replaceNumbers(el.textContent, [min.value]);
      if (next !== null) el.textContent = next;
    });

    // Калкулаторни добавки (чуждоезични калкулатори без панел).
    var extraToKey = {
      ditch: 'price_ditch', flipditch: 'price_flipditch', fliproad: 'price_fliproad',
      load: 'price_load', crane2: 'price_crane2', craneover: 'price_craneover',
      hook: 'price_hook', dollies: 'price_dollies', night: 'price_night'
    };
    document.querySelectorAll('[data-calc-key]').forEach(function (input) {
      var numbers = clean[extraToKey[input.dataset.calcKey]];
      if (!numbers || !numbers.length) return;
      var value = numbers[0].value;
      if (input.dataset.calcKey === 'night') input.dataset.percent = value;
      else input.dataset.price = value;
      var label = input.closest('label');
      var span = label && label.querySelector('span');
      if (span) {
        var next = replaceNumbers(span.textContent, [value]);
        if (next !== null) span.textContent = next;
      }
      if (input.dataset.label) {
        var nextLabel = replaceNumbers(input.dataset.label, [value]);
        if (nextLabel !== null) input.dataset.label = nextLabel;
      }
      var box = input.closest('[data-calc]');
      if (box && input.dataset.calcKey === 'night' && box.dataset.labelNight) {
        var nextNight = replaceNumbers(box.dataset.labelNight, [value]);
        if (nextNight !== null) box.dataset.labelNight = nextNight;
      }
    });

    // Преизчисляване с новите ставки.
    document.querySelectorAll('[data-calc-weight]').forEach(function (select) {
      select.dispatchEvent(new Event('change', { bubbles: true }));
    });
  }

  function demoShared() {
    // Демо редакциите от панела (само в този браузър) важат и тук,
    // както на страниците с панел.
    try {
      var raw = sessionStorage.getItem('mover_demo_content');
      if (!raw) return null;
      var saved = JSON.parse(raw);
      return saved && saved.shared ? saved.shared : null;
    } catch (e) { return null; }
  }

  fetch(base + 'content/prices.json', { cache: 'no-store' })
    .then(function (res) { return res.ok ? res.json() : null; })
    .then(function (data) {
      if (data && data.fields) applyPrices(data.fields);
      var demo = demoShared();
      if (demo) applyPrices(demo);
    })
    .catch(function () {
      // Липсващ/счупен prices.json: статичните цени остават.
      var demo = demoShared();
      if (demo) applyPrices(demo);
    });
})();
