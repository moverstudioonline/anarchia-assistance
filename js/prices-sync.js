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
    var out = [], re = /-?(?:\d+(?:[.,]\d+)?|[.,]\d+)/g, m, v = String(text || '');
    while ((m = re.exec(v)) !== null) {
      var before = v.slice(Math.max(0, m.index - 8), m.index);
      var after = v.slice(m.index + m[0].length, m.index + m[0].length + 10);
      var kind = 'fixed';
      if (/мин\.?\s*$/i.test(before) || /min\.?\s*€?\s*$/i.test(before)
          || /^\s*€?\s*(?:мин|min)\.?/i.test(after)) kind = 'min';
      else if (/^\s*€?\s*\/(км|km)/i.test(after)) kind = 'perKm';
      else if (/^\s*%/.test(after) || /%\s*$/.test(before)
          || /^\s*процент/i.test(after)) kind = 'percent';
      out.push({ value: parseFloat(m[0].replace(',', '.')), kind: kind });
    }
    return out;
  }

  // Същите твърди правила като панела, по вид на полето: „80 € мин.“
  // в поле за ставка не е обикновена сума, а голо „80“ там удря тавана
  // 20 €/км. Ставка + минимум се четат по маркерите, не по реда —
  // „мин. 80 € 1,50 €/км“ дава ставка 1,50 и минимум 80.
  // Връща числата в каноничен ред или null при невалидна стойност.
  function parseSharedPrice(key, value) {
    var v = String(value || '').trim();
    if (!v || v.length > 40 || /[\r\n]/.test(v)) return null;
    if (/(лв\.?|BGN|лев)/i.test(v)) return null;
    // Стотинки и долари не се превръщат мълчаливо в евро.
    if (/(стотинк|ст\.)/i.test(v)) return null;
    if (/(\$|USD|долар)/i.test(v)) return null;
    if (/\d\.\d{3}(?!\d)/.test(v) || /(?:^|[^\d])[.,]\d{3}(?!\d)/.test(v)) return null;
    if (/\d\s+\d/.test(v)) return null;
    if (/\d[.,]\d+[.,]/.test(v) || /\d\s*[-–—]\s*\d/.test(v)) return null;
    var numbers = parseNumbers(v);
    if (!numbers.length) return null;
    var isBand = /^(price_p2000|price_p2500|price_p3000|price_pover)$/.test(key);
    var isMixed = /^(price_jump|price_fuel|price_tire)$/.test(key);
    var hasMin = /(?:мин|min)\.?/i.test(v);
    // Единицата не се сменя мълчаливо и през споделените цени:
    // процент в поле за сума и евро/€/км в нощния процент се пропускат.
    var hasPercent = numbers.some(function (n) { return n.kind === 'percent'; })
      || /%|процент/i.test(v);
    var hasPerKm = /\/\s*(?:км|km)/i.test(v);
    if (key === 'price_night' && (/€|\bEUR\b/i.test(v) || hasPerKm)) return null;
    if (key !== 'price_night' && hasPercent) return null;
    if (!isBand && !isMixed && key !== 'price_night' && hasPerKm) return null;
    var canonical = numbers;
    if (isBand) {
      if (numbers.length === 1) {
        if (hasMin) return null; // минимум в поле за ставка
        canonical = [{ value: numbers[0].value, kind: 'perKm' }];
      } else if (numbers.length === 2) {
        if (!hasMin) return null;
        var rate = numbers.filter(function (n) { return n.kind === 'perKm'; })[0]
          || numbers.filter(function (n) { return n.kind !== 'min'; })[0];
        var min = numbers.filter(function (n) { return n.kind === 'min'; })[0]
          || numbers.filter(function (n) { return n !== rate; })[0];
        if (!rate || !min || rate === min) return null;
        canonical = [
          { value: rate.value, kind: 'perKm' },
          { value: min.value, kind: 'min' }
        ];
      } else return null;
    } else if (isMixed) {
      // Точна форма като в панела: ток/гума са сума + ставка (две
      // числа), горивото е само ставка (едно число). Голо „.5“ за
      // ток/гума се пропуска и остава статичният надпис. Видовете се
      // слагат по мястото, за да важи подът 0,50 €/км и за голо
      // второ число („30 + 0,01“); обърнат ред се отказва.
      var expectedMixed = key === 'price_fuel' ? 1 : 2;
      if (hasMin || numbers.length !== expectedMixed) return null;
      if (expectedMixed === 2 && numbers[0].kind === 'perKm') return null;
      canonical = expectedMixed === 2
        ? [{ value: numbers[0].value, kind: 'fixed' },
           { value: numbers[1].value, kind: 'perKm' }]
        : [{ value: numbers[0].value, kind: 'perKm' }];
    } else {
      if (hasMin || numbers.length !== 1) return null;
      if (key === 'price_night') canonical = [{ value: numbers[0].value, kind: 'percent' }];
    }
    var ok = canonical.every(function (n) {
      if (!(n.value > 0)) return false;
      if (n.kind === 'perKm') return n.value >= 0.5 && n.value <= 20; // подът като в панела
      if (n.kind === 'min') return n.value <= 2000;
      if (n.kind === 'percent') return n.value <= 200;
      return n.value <= 5000;
    });
    return ok ? canonical : null;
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

  // Комбинирана клетка „1,50 €/км · мин. 70 €“, а полето в prices.json
  // носи само ставката: сменя се само числото на ставката, минимумът
  // в клетката остава (сменя се само ако полето носи нов минимум).
  function replaceNumbersSkipMin(text, newValues) {
    var existing = parseNumbers(text);
    if (existing.length !== newValues.length + 1) return null;
    var minIdx = -1;
    existing.forEach(function (n, i) { if (n.kind === 'min') minIdx = i; });
    if (minIdx === -1) return null;
    var i = 0, idx = 0;
    return String(text).replace(/-?\d+(?:[.,]\d+)?/g, function (token) {
      if (idx++ === minIdx) return token;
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
    // GPS съобщенията при неуспех носят номера в data атрибути.
    document.querySelectorAll('[data-nogps], [data-fail]').forEach(function (el) {
      ['nogps', 'fail'].forEach(function (attr) {
        if (el.dataset[attr]) {
          el.dataset[attr] = el.dataset[attr].replace(/\b08\d{2} \d{2} \d{2} \d{2}\b/g, display.trim());
        }
      });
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

  // Етикет на калкулаторна добавка: сменя се само цената/процентът,
  // не другите числа в текста („up to 2 t — €150“, „22:00 (+30%)“,
  // турското „(+%30)“).
  function replaceExtraLabel(text, calcKey, value) {
    var formatted = formatNumber(value, value % 1 ? '1.50' : '70');
    var out = String(text);
    if (calcKey === 'night') {
      if (/\+\s*%\s*\d/.test(out)) {
        return out.replace(/(\+\s*%\s*)\d+(?:[.,]\d+)?/, '$1' + formatted);
      }
      return out.replace(/(\+\s*)\d+(?:[.,]\d+)?(\s*%)/, '$1' + formatted + '$2');
    }
    if (/€\s*\d/.test(out)) {
      return out.replace(/(€\s*)\d+(?:[.,]\d+)?/, '$1' + formatted);
    }
    return out.replace(/\d+(?:[.,]\d+)?(?=\s*€)/, formatted);
  }

  function applyPrices(fields) {
    if (!fields || typeof fields !== 'object') return;
    if (typeof fields.phone === 'string') applyPhone(fields.phone);

    var clean = {};
    Object.keys(fields).forEach(function (key) {
      if (/^price_[a-z0-9_]+$/.test(key) && typeof fields[key] === 'string') {
        var parsed = parseSharedPrice(key, fields[key]);
        if (parsed) clean[key] = parsed;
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
      if (isOption) {
        // Етикетът носи и теглото („Up to 2000 kg · €1.50/km (min. €70)“):
        // сменят се само ставката и минимумът, не всички числа по ред.
        var rate = numbers[0].value;
        var minItem = numbers.filter(function (n) { return n.kind === 'min'; })[0];
        var minValue = minItem ? minItem.value : parseFloat(el.dataset.min);
        var label = el.textContent;
        label = label.replace(/(€\s*)\d+(?:[.,]\d+)?(\s*\/(?:км|km))/i,
          '$1' + formatNumber(rate, '1.50') + '$2');
        label = label.replace(/\d+(?:[.,]\d+)?(\s*€\s*\/(?:км|km))/i,
          formatNumber(rate, '1,50') + '$1');
        if (isFinite(minValue)) {
          var minText = formatNumber(minValue, minValue % 1 ? '1.50' : '70');
          label = label.replace(/((?:мин|min)\.?\s*€?\s*)\d+(?:[.,]\d+)?/i, '$1' + minText);
          el.dataset.min = minValue;
        }
        el.textContent = label;
        el.dataset.rate = rate;
      } else {
        var next = replaceNumbers(el.textContent, values);
        if (next === null) {
          // Лендинг клетка ставка+минимум, поле само със ставка.
          next = replaceNumbersSkipMin(el.textContent,
            nonMin.map(function (n) { return n.value; }));
        }
        if (next !== null) el.textContent = next;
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
      if (span) span.textContent = replaceExtraLabel(span.textContent, input.dataset.calcKey, value);
      if (input.dataset.label) {
        input.dataset.label = replaceExtraLabel(input.dataset.label, input.dataset.calcKey, value);
      }
      var box = input.closest('[data-calc]');
      if (box && input.dataset.calcKey === 'night' && box.dataset.labelNight) {
        box.dataset.labelNight = replaceExtraLabel(box.dataset.labelNight, 'night', value);
      }
    });

    // FAQ споменавания на цени: нощна тарифа, примери с изчисление
    // („80 × 2 × 1,50 € = 240 €“), минимум и отделни услуги.
    document.querySelectorAll('[data-faq-price]').forEach(function (el) {
      var nums = clean[el.dataset.faqPrice];
      if (!nums) return;
      var tokens = el.textContent.match(/-?\d+(?:[.,]\d+)?/g) || [];
      var vals = nums.map(function (n) { return n.value; });
      if (tokens.length !== vals.length) {
        vals = nums.filter(function (n) { return n.kind !== 'min'; })
          .map(function (n) { return n.value; });
      }
      var nextFaq = replaceNumbers(el.textContent, vals);
      if (nextFaq === null) nextFaq = replaceNumbersSkipMin(el.textContent, vals);
      if (nextFaq !== null) el.textContent = nextFaq;
    });
    document.querySelectorAll('[data-faq-example]').forEach(function (el) {
      var nums = clean[el.dataset.faqExample];
      if (!nums || !nums.length) return;
      var rateItem = nums.filter(function (n) { return n.kind === 'perKm'; })[0] || nums[0];
      var minItem2 = nums.filter(function (n) { return n.kind === 'min'; })[0];
      var minVal = minItem2 ? minItem2.value : parseFloat(el.dataset.faqMin) || 0;
      var km = parseFloat(el.dataset.faqKm) || 0;
      if (!km || !(rateItem.value > 0)) return;
      var computed = km * 2 * rateItem.value;
      // Минимум над сметката се пише отделно, формулата остава вярна.
      var minWording = {
        bg: ', минимумът е ', en: ', the minimum is ',
        ro: ', minimul este ', tr: ', minimum '
      }[lang] || ', минимумът е ';
      el.textContent = km + ' × 2 × ' + formatNumber(rateItem.value, '1,50') + ' € = '
        + formatNumber(computed, computed % 1 ? '1,50' : '70') + ' €'
        + (minVal > computed
          ? minWording + formatNumber(minVal, minVal % 1 ? '1,50' : '70') + ' €' : '');
    });
    document.querySelectorAll('[data-faq-min]:not([data-faq-example])').forEach(function (el) {
      var nums = clean[el.dataset.faqMin];
      if (!nums) return;
      var minItem3 = nums.filter(function (n) { return n.kind === 'min'; })[0];
      if (!minItem3) return;
      var nextMin = replaceNumbers(el.textContent, [minItem3.value]);
      if (nextMin !== null) el.textContent = nextMin;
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
