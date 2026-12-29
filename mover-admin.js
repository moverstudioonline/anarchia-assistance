// Mover Admin — редактор за статичен HTML сайт (MOVER Studio).
// Клиентът редактира текстове, снимки, услуги, отзиви и галерии през
// модали. Съдържанието се пази в content/index.json на сървъра.
// Истината е само JSON файлът; localStorage е само резервно копие
// при неуспешен запис, никога източник за посетители.

window.moverAdminLoaded = true;

// База на сайта според адреса на този скрипт, за да работи и в подпапка.
const MOVER_BASE = (() => {
    const src = document.currentScript?.src || window.location.href;
    return new URL('.', src).pathname;
})();

let currentEditingElement = null;
// Публично демо без парола (#admin-demo) има само сайтът на MOVER Studio:
// включва се изрично с data-demo="on" на script тага. Клиентските сайтове
// нямат демо — #admin-demo при тях не прави нищо. Истинският вход е
// #admin с парола.
const MOVER_DEMO_ENABLED = document.currentScript?.dataset?.demo === 'on';
let isDemoMode = MOVER_DEMO_ENABLED && window.location.hash === '#admin-demo';
let isAdmin = window.location.hash === '#admin' || isDemoMode;
const MOVER_DEMO_KEY = 'mover_demo_content';

// ---------- Зареждане на съдържанието ----------
// Всяка страница пази съдържанието си в свой JSON файл:
// / -> content/index.json, /nadejda.html -> content/nadejda.json
function moverPageName() {
    const file = window.location.pathname.split('/').pop() || 'index.html';
    const name = file.replace(/\.html?$/i, '').toLowerCase();
    return /^[a-z0-9_-]+$/.test(name) ? name : 'index';
}



// Споделени полета между страниците (телефон + цени): ако сайтът има
// content/prices.json, той е източникът за тези полета на всяка страница,
// за да не се разминават началната и калкулаторът. Без файла функцията е
// изключена — други сайтове с различни цени по страници не се засягат.
// Стойностите се валидират една по една; невалидна се пропуска и остава
// статичният HTML / JSON-ът на страницата.
let moverSharedPricesEnabled = false;
const MOVER_SHARED_KEY = /^(phone|price_[a-z0-9_]+)$/;

// ---------- Валидация на телефон и цени ----------
// Едни и същи правила при редакция в панела, при запис и при четене на
// споделените цени: грешна стойност никога не стига до посетителя.
function moverPhoneError(value) {
    const v = String(value || '').trim();
    if (!v) return 'Телефонът не може да е празен.';
    if (/[A-Za-zА-Яа-яЁё]/.test(v)) return 'Телефонът може да съдържа само цифри, интервали, +, тире и скоби.';
    if (/[^\d+\s\-()]/.test(v)) return 'Телефонът може да съдържа само цифри, интервали, +, тире и скоби.';
    const compact = v.replace(/[\s\-()]/g, '');
    if ((compact.startsWith('+') && !compact.startsWith('+359'))
            || (compact.startsWith('00') && !compact.startsWith('00359'))) {
        return 'Въведи български номер, например 0882 59 51 35.';
    }
    // Дължината се казва точно: твърде дълъг номер не е „непълен“.
    let subscriber = null;
    if (compact.startsWith('+359')) subscriber = compact.slice(4);
    else if (compact.startsWith('00359')) subscriber = compact.slice(5);
    else if (compact.startsWith('359') && compact.length >= 11) subscriber = compact.slice(3);
    else if (compact.startsWith('0')) subscriber = compact.slice(1);
    if (subscriber !== null && subscriber.length > 9) {
        return 'Номерът е твърде дълъг. Въведи български номер, например 0882 59 51 35.';
    }
    if (!moverNormalizePhone(v)) return 'Телефонът изглежда непълен. Провери номера.';
    return '';
}

// Връща съобщение за грешка или '' ако цената е наред. oldValue пази
// обратната съвместимост: поле, което и досега е било само текст
// (без число), може да остане текст.
function moverPriceError(key, value, oldValue) {
    const v = String(value || '').trim();
    if (!v) return 'Цената не може да е празна.';
    if (/[\r\n]/.test(v)) return 'Цената се пише на един ред, например „1,50 €/км“.';
    if (v.length > 40) return 'Цената е твърде дълга. Напиши я кратко, например „1,50 €/км“.';
    if (/\p{Extended_Pictographic}/u.test(v)) return 'Цената не може да съдържа емоджи. Напиши я с числа, например „1,50 €/км“.';
    if (/(лв\.?|BGN|лев)/i.test(v)) return 'Цените са в евро. Напиши сумата в евро, например 1,50 €/км.';
    // Стотинки не се превръщат мълчаливо в евро: „150 стотинки“ не е 150 €.
    if (/(стотинк|ст\.)/i.test(v)) return 'Пиши цената в евро, например 1,50 €.';
    if (/(\$|USD|долар)/i.test(v)) return 'Цените са в евро, например 1,50 €/км.';
    // 1.500 в България се чете и като хиляда и петстотин, и като 1,50 —
    // двусмисленото се отказва, десетичният знак е запетая.
    if (/\d\.\d{3}(?!\d)/.test(v) || /(?:^|[^\d])[.,]\d{3}(?!\d)/.test(v)) return 'Използвай запетая за десетичните знаци, например 1,50.';
    // „1 500“ не е цена: интервал вътре в числото се отказва, иначе
    // проверката го цепи на 1 и 500, а калкулаторът го чете като 1500.
    if (/\d\s+\d/.test(v)) return 'Пиши числото без интервал, например 1,50 €/км.';
    // „1,5,0“ и „1,50-2,00“ са грешен формат, не „цена под нула“.
    if (/\d[.,]\d+[.,]/.test(v) || /\d\s*[-–—]\s*\d/.test(v)) {
        return 'Пиши една цена, например 1,50 €/км.';
    }
    const numbers = moverPriceNumbers(v);
    // Очакван брой числа по поле: ставка+минимум или фиксирана+ставка
    // са две, останалите цени са едно число.
    const maxNumbers = /^(price_p2000|price_p2500|price_p3000|price_pover|price_jump|price_fuel|price_tire)$/.test(key) ? 2
        : /^price_[a-z0-9_]+$/.test(key) ? 1 : 0;
    if (maxNumbers && numbers.length > maxNumbers) {
        return 'Пиши една цена, например 1,50 €/км.';
    }
    const oldNum = moverParseNumber(oldValue);
    if (!numbers.length) {
        return Number.isFinite(oldNum) ? 'Цената трябва да съдържа число, например „1,50 €/км“.' : '';
    }
    // Контекстът на полето е част от валидацията: „80 € мин.“ в поле за
    // ставка не е обикновена сума 80 — това е минимум, написан в грешно
    // поле. Без тази проверка нормализацията го слага в шаблона
    // „1,50 €/км“ и става ставка 80 €/км.
    const isBand = /^(price_p2000|price_p2500|price_p3000|price_pover)$/.test(key);
    const hasMinMarker = /(?:мин|min)\.?/i.test(v);
    const hasPerKmMarker = /\/\s*(?:км|km)/i.test(v);
    const oldHasMinMarker = /(?:мин|min)\.?/i.test(String(oldValue || ''));
    const oldHasPerKmMarker = /\/\s*(?:км|km)/i.test(String(oldValue || ''));
    // Единицата не се сменя мълчаливо: процент в поле за сума не става
    // сума, а евро/€/км в полето за нощен процент не става процент.
    const hasPercentMarker = numbers.some(n => n.kind === 'percent')
        || /%|процент/i.test(v);
    const hasEuroMarker = /€|\bEUR\b/i.test(v);
    const isMixed = /^(price_jump|price_fuel|price_tire)$/.test(key);
    if (key === 'price_night' && (hasEuroMarker || hasPerKmMarker)) {
        return 'Това поле е за процент, например +30%.';
    }
    if (key !== 'price_night' && /^price_[a-z0-9_]+$/.test(key) && hasPercentMarker) {
        return isBand
            ? 'Това поле е за цената на километър, например 1,50 €/км.'
            : 'Това поле е за сума в евро, например 25 €.';
    }
    if (!isBand && !isMixed && key !== 'price_night'
            && /^price_[a-z0-9_]+$/.test(key) && hasPerKmMarker) {
        return 'Това поле е за сума в евро, например 25 €.';
    }
    if (isBand && hasMinMarker && numbers.length === 1) {
        return 'Това поле е за цената на километър, например 1,50 €/км.';
    }
    if (oldHasMinMarker && !oldHasPerKmMarker && hasPerKmMarker && !hasMinMarker) {
        return 'Това поле е за минималната сума, например мин. 70 €.';
    }
    if (!isBand && /^price_[a-z0-9_]+$/.test(key) && hasMinMarker) {
        return 'Това поле е за цената на услугата, например 150 €.';
    }
    if (isBand && numbers.length === 2 && !hasMinMarker) {
        return 'Пиши първо цената на километър, после минимума: 1,50 €/км, мин. 70 €.';
    }
    // Смесените полета имат точна форма: ток и гума са фиксирана сума +
    // ставка („30 € + 1,50 €/км“), горивото е само ставка към цената на
    // горивото. Голо число („.5“, „0,5“, „5“) в ток/гума не е нито
    // сумата, нито ставката — без тази проверка то минаваше като
    // обикновена сума и надписът ставаше само „.5“. Обърнатият ред
    // („1,50 €/км + 30 €“) също се отказва, иначе шаблонът слага
    // числата на грешните места.
    if (isMixed) {
        const example = key === 'price_jump' ? '30 € + 1,50 €/км'
            : key === 'price_tire' ? '30 €/бр + 1,50 €/км'
            : 'цената на горивото + 1,50 €/км';
        const expectedNumbers = key === 'price_fuel' ? 1 : 2;
        if (numbers.length !== expectedNumbers
                || (expectedNumbers === 2 && numbers[0].kind === 'perKm')) {
            return 'Пиши цялата цена, например „' + example + '“.';
        }
    }
    const checkCeilings = (items) => {
        for (const item of items) {
            if (!(item.value > 0)) return 'Цената трябва да е по-голяма от нула.';
            if (item.kind === 'perKm' && item.value < 0.5) return 'Цената на километър е твърде ниска. Минимумът е 0,50 €/км.';
            if (item.kind === 'perKm' && item.value > 20) return 'Цената е твърде голяма. Максимумът е 20 €/км.';
            if (item.kind === 'min' && item.value > 2000) return 'Минимумът е твърде голям. Максимумът е 2000 €.';
            if (item.kind === 'percent' && item.value > 200) return 'Надценката е твърде голяма. Максимумът е 200%.';
            if (item.kind === 'fixed' && item.value > 5000) return 'Цената е твърде голяма. Максимумът е 5000 €.';
        }
        return '';
    };
    const directError = checkCeilings(numbers);
    if (directError) return directError;
    // Финалната (нормализирана) стойност се проверява отново по вида на
    // полето: голо „80“ в поле за ставка става „80,00 €/км“ и трябва да
    // удари тавана 20 €/км, а не тавана за обикновена сума.
    if (/^price_[a-z0-9_]+$/.test(key)) {
        const normalized = moverNormalizePrice(key, v, oldValue);
        const finalError = checkCeilings(moverPriceNumbers(normalized));
        if (finalError) return finalError;
    }
    return '';
}

// Числата в цената с вида им според контекста: „1,50 €/км мин. 80 €“
// дава perKm 1,50 и min 80; „30 € + 1,50 €/км“ дава fixed 30 и perKm 1,50.
function moverPriceNumbers(text) {
    const out = [];
    const re = /-?(?:\d+(?:[.,]\d+)?|[.,]\d+)/g; // „.5“/„,5“ = 0,50, не 5
    let m;
    const v = String(text || '');
    while ((m = re.exec(v)) !== null) {
        const before = v.slice(Math.max(0, m.index - 8), m.index);
        const after = v.slice(m.index + m[0].length, m.index + m[0].length + 10);
        let kind = 'fixed';
        if (/мин\.?\s*$/i.test(before) || /^\s*€?\s*(?:мин|min)\.?/i.test(after)) kind = 'min';
        else if (/^\s*€?\s*\/(км|km)/i.test(after)) kind = 'perKm';
        else if (/^\s*%/.test(after) || /%\s*$/.test(before)
            || /^\s*процент/i.test(after)) kind = 'percent';
        out.push({ value: parseFloat(m[0].replace(',', '.')), kind });
    }
    return out;
}

// Канонична форма на цената: „+1,50“, „от 1,50“ и голо „1,80“ в поле
// „1,50 €/км“ стават „1,80 €/км“ — единицата не се губи. Числата се
// слагат в шаблона на старата стойност (или в стандартния шаблон по
// ключ), когато броят им съвпада; иначе стойността остава както е
// написана (напр. добавен минимум „1,80 €/км мин. 80 €“).
const MOVER_PRICE_TEMPLATES = {
    price_p2000: '1,50 €/км', price_p2500: '2,00 €/км',
    price_p3000: '2,00 €/км', price_pover: '3,00 €/км',
    price_ditch: 'от 100 €', price_flipditch: 'от 150 €',
    price_fliproad: 'от 100 €', price_load: 'от 100 €',
    price_crane2: '150 €', price_craneover: '200 €',
    price_hook: '20 €', price_dollies: '30 €/бр',
    price_jump: '30 € + 1,50 €/км',
    price_fuel: 'цената на горивото + 1,50 €/км',
    price_tire: '30 €/бр + 1,50 €/км',
    price_night: '+30%', price_delay: '40 €/час'
};

function moverNormalizePrice(key, value, oldValue) {
    const v = String(value || '').trim().replace(/\s+/g, ' ');
    const numbers = moverPriceNumbers(v);
    if (!numbers.length) return v;
    // Ставка + минимум се четат по маркерите, не по реда: и
    // „мин. 80 € 1,50 €/км“, и „1,50 €/км 80 € мин.“ стават каноничното
    // „1,50 €/км мин. 80 €“. Иначе калкулаторът взима първото число.
    if (/^(price_p2000|price_p2500|price_p3000|price_pover)$/.test(key)
            && numbers.length === 2 && /(?:мин|min)\.?/i.test(v)) {
        const rate = numbers.find(n => n.kind === 'perKm')
            || numbers.find(n => n.kind !== 'min');
        const min = numbers.find(n => n.kind === 'min')
            || numbers.find(n => n !== rate);
        if (rate && min && rate !== min) {
            const fmt = (num, decimals) => num.toFixed(decimals).replace('.', ',');
            return fmt(rate.value, 2) + ' €/км мин. '
                + fmt(min.value, min.value % 1 ? 2 : 0) + ' €';
        }
    }
    const template = (oldValue && moverPriceNumbers(oldValue).length === numbers.length)
        ? String(oldValue).trim() : MOVER_PRICE_TEMPLATES[key];
    if (!template || moverPriceNumbers(template).length !== numbers.length) return v;
    let i = 0;
    return template.replace(/-?\d+(?:[.,]\d+)?/g, (token) => {
        const num = numbers[i++].value;
        const decimals = /[.,]\d/.test(token) || num % 1 ? 2 : 0;
        return num.toFixed(decimals).replace('.', ',');
    });
}

function moverValidSharedFields(fields) {
    const clean = {};
    if (!fields || typeof fields !== 'object') return clean;
    Object.entries(fields).forEach(([key, value]) => {
        if (!MOVER_SHARED_KEY.test(key) || typeof value !== 'string') return;
        const v = value.trim();
        if (!v || v.length > 40) return;
        if (key === 'phone') { if (!moverPhoneError(v)) clean[key] = v; return; }
        if (!moverPriceError(key, v, '1 €')) clean[key] = moverNormalizePrice(key, v, '');
    });
    return clean;
}

async function loadSharedPrices() {
    // Opt-in чрез <meta name="mover-shared-prices" content="1"> в страницата,
    // за да няма 404 шум в конзолата на сайтове без споделени цени.
    if (!document.querySelector('meta[name="mover-shared-prices"]')) return;
    try {
        const res = await fetch(MOVER_BASE + 'content/prices.json', { cache: 'no-store' });
        if (!res.ok) return;
        const data = await res.json();
        const fields = moverValidSharedFields(data && data.fields);
        if (Object.keys(fields).length) {
            moverSharedPricesEnabled = true;
            renderFields(fields);
        }
    } catch (error) {
        // Без prices.json споделените цени са изключени.
    }
}

async function loadContent() {
    try {
        const res = await fetch(MOVER_BASE + 'content/' + moverPageName() + '.json', { cache: 'no-store' });
        if (res.ok) {
            const data = await res.json();
            renderHero(data.hero);
            renderFields(data.fields);
            renderSections(data.sections || []);
            renderFooter(data.footer);
        }
    } catch (error) {
        // Статичният HTML остава видим, ако JSON липсва.
    }
    await loadSharedPrices();
}

// Потребителски текст никога не влиза като суров HTML: полетата се
// прилагат с textContent, а богатият текст (hero, секции) минава през
// този чистач — остават само безопасни тагове без атрибути, линковете
// само с http/https/tel/mailto/котва. img onerror, script и подобни
// се превръщат в обикновен текст или изчезват.
function moverSanitizeHtml(html) {
    const allowed = new Set(['P', 'BR', 'STRONG', 'B', 'EM', 'I', 'SPAN', 'UL', 'OL', 'LI', 'A']);
    const tpl = document.createElement('template');
    tpl.innerHTML = String(html || '');
    const walk = (node) => {
        Array.from(node.childNodes).forEach(child => {
            if (child.nodeType === Node.TEXT_NODE) return;
            if (child.nodeType !== Node.ELEMENT_NODE) { child.remove(); return; }
            if (child.tagName === 'SCRIPT' || child.tagName === 'STYLE'
                    || child.tagName === 'IFRAME' || child.tagName === 'OBJECT'
                    || child.tagName === 'EMBED' || child.tagName === 'FORM') {
                child.remove();
                return;
            }
            walk(child);
            if (!allowed.has(child.tagName)) {
                child.replaceWith(document.createTextNode(child.textContent));
                return;
            }
            Array.from(child.attributes).forEach(attr => {
                if (child.tagName === 'A' && attr.name === 'href'
                        && /^(https?:|tel:|mailto:|#|\/)/i.test(attr.value.trim())) return;
                child.removeAttribute(attr.name);
            });
        });
    };
    walk(tpl.content);
    const holder = document.createElement('div');
    holder.appendChild(tpl.content.cloneNode(true));
    return holder.innerHTML;
}

function moverSafeImageSrc(src) {
    const v = String(src || '').trim();
    return /^(https?:\/\/|data:image\/|\/|\.\/|assets\/|images\/|[a-z0-9_-]+\/)/i.test(v) ? v : '';
}

function renderHero(hero) {
    if (!hero) return;
    const titleEl = document.querySelector('#hero-title') || document.querySelector('.hero h1') || document.querySelector('.hero-section h1');
    const subtitleEl = document.querySelector('#hero-subtitle') || document.querySelector('.hero p') || document.querySelector('.hero-section p');
    if (titleEl && hero.title) titleEl.innerHTML = moverSanitizeHtml(hero.title);
    if (subtitleEl && hero.subtitle) subtitleEl.innerHTML = moverSanitizeHtml(hero.subtitle);
}

// Маркирани полета: елементи с data-mover-field="ключ" в HTML-а.
// Клиентът ги редактира сам, стойността се пази в JSON под същия ключ.
function renderFields(fields) {
    if (!fields) return;
    // ЧЗВ полетата първи: телефонът и цените после синхронизират
    // споменаванията вътре в отговорите (номер, нощна тарифа), вместо
    // запазеният отговор да върне старата стойност върху тях.
    const elements = Array.from(document.querySelectorAll('[data-mover-field]'))
        .sort((a, b) => (/^faq\d+[QA]$/.test(a.dataset.moverField) ? 0 : 1)
            - (/^faq\d+[QA]$/.test(b.dataset.moverField) ? 0 : 1));
    elements.forEach(el => {
        const key = el.dataset.moverField;
        if (fields[key]) {
            const staticText = el.textContent.replace('✏️', '').trim();
            // Невалидна цена от JSON (напр. голо „.5“ за ток в
            // prices.json) не презаписва статичния HTML — посетителят
            // вижда последната вярна цена, не суровата грешна стойност.
            if (key.startsWith('price_')
                    && moverPriceError(key, fields[key], staticText)) return;
            const value = key.startsWith('price_')
                ? moverNormalizePrice(key, fields[key], staticText)
                : fields[key];
            // Еднаква стойност не се презаписва: textContent би изтрил
            // вложени маркери (напр. data-faq-price span в отговор),
            // които синхронизацията на цените ползва.
            if (value.trim() !== staticText) el.textContent = value;
            moverSyncFieldSideEffects(key, value);
        }
    });
}

// ---------- Синхронизация: телефон и цени -> връзки и калкулатор ----------
// Когато клиентът смени телефона или цена през панела, tel:/sms: връзките
// и опциите на калкулатора на същата страница се обновяват веднага, за да
// не се разминават таблицата и сметката. Работи само ако елементите ги има
// на страницата; на други сайтове без такива полета е без ефект.
// Телефон в международен вид за tel:/sms: връзки: маха интервали, тирета
// и скоби; 00359... и 359... стават +359..., водеща 0 става +359.
// Връща '' при твърде къс номер.
function moverNormalizePhone(text) {
    const raw = String(text || '').trim();
    // Букви или чужд код не се „поправят“ мълчаливо — номерът е невалиден.
    if (/[A-Za-zА-Яа-яЁё]/.test(raw)) return '';
    let d = raw.replace(/[\s\-()]/g, '');
    if (/[^\d+]/.test(d) || d.indexOf('+', 1) !== -1) return '';
    if (d.startsWith('00359')) d = '+359' + d.slice(5);
    else if (d.startsWith('+359')) { /* вече е в международен вид */ }
    else if (d.startsWith('359') && d.length >= 11) d = '+' + d;
    else if (d.startsWith('0')) d = '+359' + d.slice(1);
    else return '';
    // Български номер: +359 и 8–9 цифри (мобилен или стационарен).
    if (!/^\+359\d{8,9}$/.test(d)) return '';
    return d;
}

function moverParseNumber(text) {
    const m = String(text).match(/-?(?:\d+(?:[.,]\d+)?|[.,]\d+)/);
    return m ? parseFloat(m[0].replace(',', '.')) : NaN;
}

// FAQ споменавания на цени (маркери data-faq-price / data-faq-example /
// data-faq-min) следват споделената цена и на страниците с панел.
function moverSyncFaqPrices(key, text) {
    const numbers = moverPriceNumbers(text);
    if (!numbers.length) return;
    const fmt = (num, decimals) => num.toFixed(decimals).replace('.', ',');
    document.querySelectorAll('[data-faq-price="' + key + '"]').forEach(el => {
        const tokens = el.textContent.match(/-?\d+(?:[.,]\d+)?/g) || [];
        let values = numbers.map(n => n.value);
        if (tokens.length !== values.length) {
            values = numbers.filter(n => n.kind !== 'min').map(n => n.value);
        }
        if (tokens.length !== values.length) return;
        let i = 0;
        el.textContent = el.textContent.replace(/-?\d+(?:[.,]\d+)?/g, (token) => {
            const num = values[i++];
            return fmt(num, /[.,]\d/.test(token) || num % 1 ? 2 : 0);
        });
    });
    document.querySelectorAll('[data-faq-example="' + key + '"]').forEach(el => {
        const rate = (numbers.find(n => n.kind === 'perKm') || numbers[0]).value;
        const minItem = numbers.find(n => n.kind === 'min');
        const min = minItem ? minItem.value : parseFloat(el.dataset.faqMin) || 0;
        const km = parseFloat(el.dataset.faqKm) || 0;
        if (!km || !(rate > 0)) return;
        const computed = km * 2 * rate;
        // Когато минимумът е над сметката, формулата показва вярната
        // сметка и отделно минимума — не „25 × 2 × 1,50 € = 80 €“.
        el.textContent = km + ' × 2 × ' + fmt(rate, 2) + ' € = '
            + fmt(computed, computed % 1 ? 2 : 0) + ' €'
            + (min > computed
                ? ', минимумът е ' + fmt(min, min % 1 ? 2 : 0) + ' €' : '');
    });
    const minItem = numbers.find(n => n.kind === 'min');
    if (minItem) {
        document.querySelectorAll('[data-faq-min="' + key + '"]:not([data-faq-example])').forEach(el => {
            el.textContent = el.textContent.replace(/-?\d+(?:[.,]\d+)?/,
                fmt(minItem.value, minItem.value % 1 ? 2 : 0));
        });
    }
}

function moverSyncFieldSideEffects(key, value) {
    const text = String(value || '').trim();
    if (!text) return;
    if (key === 'phone') {
        const digits = moverNormalizePhone(text);
        if (!digits) return;
        document.querySelectorAll('a[href^="tel:"]').forEach(a => { a.href = 'tel:' + digits; });
        document.querySelectorAll('a[href^="sms:"]').forEach(a => {
            a.href = a.href.replace(/^sms:[^?&]*/, 'sms:' + digits);
        });
        // Видимият номер в текста и GPS съобщенията следват новия номер.
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
            acceptNode: (node) => {
                const tag = node.parentElement && node.parentElement.tagName;
                return (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEXTAREA')
                    ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
            }
        });
        const nodes = [];
        while (walker.nextNode()) nodes.push(walker.currentNode);
        nodes.forEach(node => {
            if (/\b08\d{2} \d{2} \d{2} \d{2}\b/.test(node.nodeValue)) {
                node.nodeValue = node.nodeValue.replace(/\b08\d{2} \d{2} \d{2} \d{2}\b/g, text);
            }
        });
        document.querySelectorAll('[data-nogps], [data-fail]').forEach(el => {
            ['nogps', 'fail'].forEach(attr => {
                if (el.dataset[attr]) {
                    el.dataset[attr] = el.dataset[attr].replace(/\b08\d{2} \d{2} \d{2} \d{2}\b/g, text);
                }
            });
        });
        return;
    }
    moverSyncFaqPrices(key, text);
    const bandIndex = { price_p2000: 0, price_p2500: 1, price_p3000: 2, price_pover: 3 }[key];
    const extraKey = {
        price_ditch: 'ditch', price_flipditch: 'flipditch', price_fliproad: 'fliproad',
        price_load: 'load', price_crane2: 'crane2', price_craneover: 'craneover',
        price_hook: 'hook', price_dollies: 'dollies', price_night: 'night'
    }[key];
    if (bandIndex === undefined && !extraKey) return;
    const syncNumbers = moverPriceNumbers(text);
    const rateItem = syncNumbers.find(n => n.kind === 'perKm');
    const num = bandIndex !== undefined
        ? (rateItem || syncNumbers.find(n => n.kind !== 'min') || {}).value
        : moverParseNumber(text);
    if (!Number.isFinite(num) || num <= 0) return;
    const fmtRate = num.toFixed(2).replace('.', ',');
    const fmtInt = Number.isInteger(num) ? String(num) : fmtRate;
    if (bandIndex !== undefined) {
        const minItem = syncNumbers.find(n => n.kind === 'min');
        const min = minItem ? minItem.value : NaN;
        // Бележката „мин. X €“ в таблицата следва минимума от полето,
        // дори на страница без калкулатор (началната).
        if (Number.isFinite(min)) {
            const fieldEl = document.querySelector('[data-mover-field="' + key + '"]');
            const noteCell = fieldEl?.closest('tr')?.querySelector('td:last-child');
            if (noteCell && noteCell !== fieldEl && /мин/i.test(noteCell.textContent)) {
                noteCell.textContent = noteCell.textContent.replace(
                    /(мин\.?\s*)[\d.,]+/i,
                    '$1' + (Number.isInteger(min) ? min : min.toFixed(2).replace('.', ',')));
            }
        }
        const select = document.querySelector('[data-calc-weight]');
        const option = select && select.options[bandIndex];
        if (!option) return;
        option.dataset.rate = num;
        option.textContent = option.textContent.replace(/[\d.,]+(\s*€\/км)/, fmtRate + '$1');
        if (Number.isFinite(min)) {
            option.dataset.min = min;
            option.textContent = option.textContent.replace(
                /(мин\.?\s*)[\d.,]+/i, '$1' + (Number.isInteger(min) ? min : min.toFixed(2).replace('.', ',')));
        }
        select.dispatchEvent(new Event('change', { bubbles: true }));
        return;
    }
    const input = document.querySelector('[data-calc-key="' + extraKey + '"]');
    if (!input) return;
    if (extraKey === 'night') {
        input.dataset.percent = num;
        const span = input.closest('label')?.querySelector('span');
        const replacePercent = (label) => label
            .replace(/(\+\s*%)\s*[\d.,]+/, '$1' + fmtInt)
            .replace(/(\+\s*)[\d.,]+(\s*%)/, '$1' + fmtInt + '$2');
        if (span) span.textContent = replacePercent(span.textContent);
        const box = input.closest('[data-calc]');
        if (box && box.dataset.labelNight) {
            box.dataset.labelNight = replacePercent(box.dataset.labelNight);
        }
    } else {
        input.dataset.price = num;
        const span = input.closest('label')?.querySelector('span');
        if (span) span.textContent = span.textContent.replace(/[\d.,]+(\s*€)/, fmtInt + '$1');
    }
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

// Footer текстът се пази с обикновени нови редове; <br> в HTML и \n в
// JSON/textarea са едно и също. textContent би слял редовете без
// интервал („помощУдостоверение“), затова четем/пишем ред по ред.
function moverFooterText(el) {
    if (!el) return '';
    let out = '';
    const walk = (node) => {
        node.childNodes.forEach(child => {
            if (child.nodeType === Node.TEXT_NODE) out += child.textContent;
            else if (child.tagName === 'BR') out += '\n';
            else if (child.nodeType === Node.ELEMENT_NODE
                    && !child.classList.contains('mover-controls')) walk(child);
        });
    };
    walk(el);
    return out.split('\n').map(line => line.trim()).join('\n').trim();
}
function moverSetFooterText(el, text) {
    if (!el) return;
    const lines = String(text || '').replace(/<br\s*\/?>/gi, '\n')
        .split('\n').map(line => line.trim());
    el.textContent = '';
    lines.forEach((line, i) => {
        if (i) el.appendChild(document.createElement('br'));
        el.appendChild(document.createTextNode(line));
    });
}
function renderFooter(footer) {
    const footerEl = document.querySelector('footer p');
    if (footerEl && footer && typeof footer.text === 'string') {
        moverSetFooterText(footerEl, footer.text);
    }
}

// ---------- Секции ----------

const SECTION_TYPES = ['text', 'image', 'image-text', 'gallery', 'services', 'reviews', 'cta', 'divider'];

// Клиентски сайт, сглобен без #mover-container и без tpl-* шаблони в
// HTML-а (напр. АНАРХИЯ), иначе няма къде да се покажат бутоните
// „Добави секция тук“ и buildSection връща null за всеки тип.
// Панелът си създава липсващото сам: контейнер преди футъра и
// шаблоните за осемте типа. Бутоните в шаблоните са с
// data-mover-action, не inline onclick — строгата CSP ги блокира.
// Ако сайтът вече има контейнер/шаблони, те се ползват както досега.
const MOVER_SECTION_TEMPLATES = {
    text: `<section class="mover-section" data-type="text">
        <h2>Заглавие на секция</h2>
        <div class="content-container">Въведете текст тук...</div>
    </section>`,
    image: `<section class="mover-section" data-type="image">
        <h2>Заглавие</h2>
        <div class="img-upload">
            <img src="/assets/placeholder.webp" alt="Кликни за качване">
            <input type="file" hidden accept="image/jpeg,image/png,image/webp,image/gif">
        </div>
    </section>`,
    'image-text': `<section class="mover-section" data-type="image-text">
        <h2>Заглавие</h2>
        <div class="img-text-wrapper">
            <div class="img-upload">
                <img src="/assets/placeholder.webp" alt="Кликни за качване">
                <input type="file" hidden accept="image/jpeg,image/png,image/webp,image/gif">
            </div>
            <div class="content-container">Текст до снимката...</div>
        </div>
    </section>`,
    gallery: `<section class="mover-section" data-type="gallery">
        <h2>Галерия</h2>
        <div class="gallery-grid"></div>
        <button type="button" data-mover-action="add-gallery-image" class="add-image-btn mover-admin-only">+ Добави снимка</button>
    </section>`,
    services: `<section class="mover-section" data-type="services">
        <h2>Услуги</h2>
        <div class="mover-items"></div>
        <button type="button" data-mover-action="add-item" class="add-image-btn mover-admin-only">+ Добави услуга</button>
    </section>`,
    reviews: `<section class="mover-section" data-type="reviews">
        <h2>Отзиви от клиенти</h2>
        <div class="mover-items"></div>
        <button type="button" data-mover-action="add-item" class="add-image-btn mover-admin-only">+ Добави отзив</button>
    </section>`,
    cta: `<section class="mover-section" data-type="cta">
        <h2>Свържете се с нас</h2>
        <div class="content-container">Описание на действието...</div>
        <a href="#" class="cta-button">Обадете се</a>
    </section>`,
    divider: `<section class="mover-section" data-type="divider">
        <h2>Разделител</h2>
        <hr>
    </section>`
};

function moverEnsureSectionScaffold() {
    SECTION_TYPES.forEach(type => {
        if (document.getElementById('tpl-' + type)) return;
        const tpl = document.createElement('template');
        tpl.id = 'tpl-' + type;
        tpl.innerHTML = MOVER_SECTION_TEMPLATES[type];
        document.body.appendChild(tpl);
    });
    let container = document.getElementById('mover-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'mover-container';
        // Същата ширина като .wrap на клиентските сайтове, за да не
        // залепват новите секции за краищата на екрана.
        container.style.cssText = 'max-width:1120px;margin:0 auto;padding:0 20px';
        const footer = document.querySelector('footer');
        if (footer && footer.parentNode) footer.parentNode.insertBefore(container, footer);
        else document.body.appendChild(container);
    }
    return container;
}

function renderSections(sections) {
    const container = moverEnsureSectionScaffold();
    container.querySelectorAll('.mover-section').forEach(s => s.remove());
    sections.forEach(section => {
        const el = buildSection(section);
        if (el) container.appendChild(el);
    });
}

function buildSection(section) {
    const type = SECTION_TYPES.includes(section.type) ? section.type : 'text';
    moverEnsureSectionScaffold();
    const template = document.getElementById('tpl-' + type);
    if (!template) return null;
    const clone = template.content.cloneNode(true);
    const sectionEl = clone.querySelector('.mover-section');
    sectionEl.dataset.type = type;

    const h2 = sectionEl.querySelector('h2');
    if (h2 && section.title) h2.textContent = section.title;

    const contentEl = sectionEl.querySelector('.content-container');
    if (contentEl && section.content) contentEl.innerHTML = moverSanitizeHtml(section.content);

    if (type === 'image' || type === 'image-text') {
        const img = sectionEl.querySelector('img');
        if (img && section.image) {
            img.src = moverSafeImageSrc(section.image);
            sectionEl.querySelector('.img-upload')?.classList.add('has-image');
        }
    }

    if (type === 'gallery') {
        const grid = sectionEl.querySelector('.gallery-grid');
        grid.innerHTML = '';
        (section.images || []).forEach(src => grid.appendChild(galleryItem(src)));
        if (!grid.children.length) grid.appendChild(galleryItem(''));
    }

    if (type === 'services' || type === 'reviews') {
        const list = sectionEl.querySelector('.mover-items');
        list.innerHTML = '';
        (section.items || []).forEach(item => list.appendChild(repeaterItem(type, item)));
    }

    if (type === 'cta') {
        const btn = sectionEl.querySelector('.cta-button');
        if (btn && section.button) {
            btn.textContent = section.button.text || btn.textContent;
            if (section.button.href && /^(https?:|tel:|mailto:|#|\/)/i.test(section.button.href.trim())) btn.href = section.button.href;
        }
    }

    // Качването на снимка се връзва от JS, не с inline onclick/onchange
    // в шаблона — строгата CSP на хостинга блокира inline обработчиците.
    sectionEl.querySelectorAll('.img-upload').forEach(div => {
        if (!div.onclick) div.onclick = () => moverTriggerImageUpload(div);
        const input = div.querySelector('input[type="file"]');
        if (input && !input.onchange) input.onchange = () => moverHandleImageUpload(input);
    });

    return sectionEl;
}

function galleryItem(src) {
    const div = document.createElement('div');
    div.className = 'img-upload' + (src ? ' has-image' : '');
    div.onclick = () => moverTriggerImageUpload(div);
    const img = document.createElement('img');
    img.src = moverSafeImageSrc(src) || '/assets/placeholder.webp';
    img.alt = src ? '' : 'Кликни за качване';
    img.loading = 'lazy';
    const input = document.createElement('input');
    input.type = 'file';
    input.hidden = true;
    input.accept = 'image/jpeg,image/png,image/webp,image/gif';
    input.onchange = () => moverHandleImageUpload(input);
    div.append(img, input);
    if (isAdmin) {
        const del = document.createElement('button');
        del.className = 'mover-item-delete';
        del.textContent = '✕';
        del.title = 'Премахни снимката';
        del.onclick = (e) => { e.stopPropagation(); div.remove(); };
        div.appendChild(del);
    }
    return div;
}

// Repeater елемент: услуга (име, цена, описание) или отзив (име, текст).
function repeaterItem(type, item = {}) {
    const wrap = document.createElement('div');
    wrap.className = 'mover-item';
    if (type === 'services') {
        wrap.innerHTML = `
            <h3 class="mover-item-title"></h3>
            <div class="mover-item-price"></div>
            <p class="mover-item-text"></p>`;
        wrap.querySelector('.mover-item-title').textContent = item.title || 'Услуга';
        wrap.querySelector('.mover-item-price').textContent = item.price || '';
        wrap.querySelector('.mover-item-text').textContent = item.text || '';
    } else {
        wrap.innerHTML = `
            <blockquote class="mover-item-text"></blockquote>
            <div class="mover-item-author"></div>`;
        wrap.querySelector('.mover-item-text').textContent = item.text || 'Отзив от клиент';
        wrap.querySelector('.mover-item-author').textContent = item.author || '';
    }
    if (isAdmin) {
        const controls = document.createElement('div');
        controls.className = 'mover-item-controls';
        controls.innerHTML = `
            <button type="button" data-mover-action="edit-repeater">✏️ Редактирай</button>
            <button type="button" data-mover-action="delete-repeater">🗑️ Изтрий</button>`;
        wrap.appendChild(controls);
    }
    return wrap;
}

function editRepeaterItem(button) {
    const item = button.closest('.mover-item');
    const section = button.closest('.mover-section');
    const type = section.dataset.type;
    const fields = type === 'services'
        ? [['title', 'Име на услугата', item.querySelector('.mover-item-title').textContent],
           ['price', 'Цена', item.querySelector('.mover-item-price').textContent],
           ['text', 'Описание', item.querySelector('.mover-item-text').textContent]]
        : [['text', 'Отзив', item.querySelector('.mover-item-text').textContent],
           ['author', 'Име на клиента', item.querySelector('.mover-item-author').textContent]];

    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <div class="mover-modal-content">
            <h2>${type === 'services' ? 'Услуга' : 'Отзив'}</h2>
            ${fields.map(([key, label, value]) => `
                <label class="mover-field">${label}
                    <textarea data-field="${key}" rows="${key === 'text' ? 4 : 1}"></textarea>
                </label>`).join('')}
            <div class="mover-modal-buttons">
                <button class="mover-btn-save">Запази</button>
                <button type="button" class="mover-btn-cancel" data-mover-action="close-modal">Отказ</button>
            </div>
        </div>`;
    document.body.appendChild(modal);
    fields.forEach(([key, , value]) => {
        modal.querySelector(`[data-field="${key}"]`).value = value;
    });
    modal.querySelector('.mover-btn-save').onclick = () => {
        const data = {};
        modal.querySelectorAll('[data-field]').forEach(el => data[el.dataset.field] = el.value.trim());
        item.replaceWith(repeaterItem(type, data));
        closeModal();
        showToast('Готово. Натисни „Запази всичко“.', 'info');
    };
}

function moverAddItem(button) {
    const section = button.closest('.mover-section');
    const list = section.querySelector('.mover-items');
    const item = repeaterItem(section.dataset.type, {});
    list.appendChild(item);
    item.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function moverAddGalleryImage(button) {
    const grid = button.closest('.mover-section').querySelector('.gallery-grid');
    grid.appendChild(galleryItem(''));
}

// ---------- Калкулатор: тарифи ----------
// Тарифите живеят в content/calculator.json и се редактират от панела.
// Калкулаторът и текстовите цени на страницата четат от едно място,
// така че не могат да се разминат. Без JSON се ползват стойностите по-долу.

const MOVER_TARIFF_DEFAULTS = {
    lightPerKm: 1.00, lightMin: 50,
    midPerKm: 1.05, midMin: 55,
    heavyPerKm: 1.15, heavyMin: 60,
    servicePerKm: 0.80, serviceMin: 30,
    noHook: 5, tire: 20, delayHour: 15,
    heavyAccident: 75, ditch: 75, nightPercent: 30
};

const MOVER_TARIFF_FIELDS = [
    ['lightPerKm', 'До 1500 кг — цена на км (€)', 0, 10, 0.01],
    ['lightMin', 'До 1500 кг — минимум (€)', 0, 1000, 1],
    ['midPerKm', '1500–2000 кг — цена на км (€)', 0, 10, 0.01],
    ['midMin', '1500–2000 кг — минимум (€)', 0, 1000, 1],
    ['heavyPerKm', 'Над 2000 кг — цена на км (€)', 0, 10, 0.01],
    ['heavyMin', 'Над 2000 кг — минимум (€)', 0, 1000, 1],
    ['servicePerKm', 'Гориво / гума — цена на км (€)', 0, 10, 0.01],
    ['serviceMin', 'Гориво / гума — минимум (€)', 0, 1000, 1],
    ['noHook', 'Липса на кука (€)', 0, 1000, 1],
    ['tire', 'Блокирала/липсваща гума, на брой (€)', 0, 1000, 1],
    ['delayHour', 'Забавяне на място, на час (€)', 0, 1000, 1],
    ['heavyAccident', 'Тежка катастрофа (€)', 0, 5000, 1],
    ['ditch', 'Изваждане от канавка (€)', 0, 5000, 1],
    ['nightPercent', 'Нощна услуга 22:00–07:00 (+%)', 0, 200, 1]
];

let moverTariffs = { ...MOVER_TARIFF_DEFAULTS };

function moverSanitizeTariffs(input) {
    const clean = { ...MOVER_TARIFF_DEFAULTS };
    if (!input || typeof input !== 'object') return clean;
    MOVER_TARIFF_FIELDS.forEach(([key, , min, max, step]) => {
        const value = Number(input[key]);
        if (Number.isFinite(value) && value >= min && value <= max) {
            clean[key] = step < 1 ? Math.round(value * 100) / 100 : Math.round(value);
        }
    });
    return clean;
}

function moverFormatTariff(key, value) {
    if (key === 'nightPercent') return '+' + value + '%';
    if (key.endsWith('PerKm')) return value.toFixed(2) + ' €/км';
    return value + ' €';
}

function renderTariffs() {
    document.querySelectorAll('[data-tariff]').forEach(el => {
        const key = el.dataset.tariff;
        if (key in moverTariffs) el.textContent = moverFormatTariff(key, moverTariffs[key]);
    });
    document.dispatchEvent(new CustomEvent('mover:tariffs', { detail: { ...moverTariffs } }));
}

async function loadCalculatorTariffs() {
    try {
        const res = await fetch(MOVER_BASE + 'content/calculator.json', { cache: 'no-store' });
        if (res.ok) {
            const data = await res.json();
            // schema "four-bands" (четири тегловни класа) се пази за
            // разширението на панела; старите light/mid/heavy полета не
            // се четат от нея и не бива да се бъркат с тарифите на клиента.
            if (!data || data.schema !== 'four-bands') {
                moverTariffs = moverSanitizeTariffs(data);
            }
        }
    } catch (error) {
        // Без JSON калкулаторът работи със стойностите по подразбиране.
    }
    renderTariffs();
    return moverTariffs;
}

// Чиста сметка по текущите тарифи. Разстоянието е в едната посока,
// километрите се броят в двете посоки, както е прието в бранша.
function moverCalculatePrice(input = {}) {
    const t = moverTariffs;
    const distance = Math.max(0, Number(input.distanceKm) || 0);
    const totalKm = distance * 2;
    let base = 0;
    if (input.service === 'service') {
        base = Math.max(t.serviceMin, totalKm * t.servicePerKm);
    } else {
        const bands = {
            light: [t.lightPerKm, t.lightMin],
            mid: [t.midPerKm, t.midMin],
            heavy: [t.heavyPerKm, t.heavyMin]
        };
        const [perKm, min] = bands[input.weight] || bands.light;
        base = Math.max(min, totalKm * perKm);
    }
    const lines = [{ label: 'Базова цена (двете посоки)', amount: base }];
    let total = base;
    const add = (label, amount) => {
        if (amount > 0) { lines.push({ label, amount }); total += amount; }
    };
    if (input.noHook) add('Липса на кука', t.noHook);
    add('Блокирала/липсваща гума × ' + (input.tires || 0), (Number(input.tires) || 0) * t.tire);
    add('Забавяне × ' + (input.delayHours || 0) + ' ч', (Number(input.delayHours) || 0) * t.delayHour);
    if (input.heavyAccident) add('Тежка катастрофа', t.heavyAccident);
    if (input.ditch) add('Изваждане от канавка', t.ditch);
    if (input.night) add('Нощна услуга +' + t.nightPercent + '%', total * t.nightPercent / 100);
    return { base, total, lines, tariffs: { ...t } };
}

window.MoverCalculator = {
    get tariffs() { return { ...moverTariffs }; },
    ready: null,
    calculate: moverCalculatePrice
};

function openTariffsModal() {
    document.querySelector('.mover-modal')?.remove();
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <form class="mover-modal-content mover-tariffs-form">
            <h2>Тарифи на калкулатора</h2>
            <p class="mover-tariffs-note">Промяната влиза в сила веднага — и в калкулатора, и в цените на страницата.</p>
            <div class="mover-tariffs-grid">
                ${MOVER_TARIFF_FIELDS.map(([key, label, min, max, step]) => `
                    <label class="mover-field">${label}
                        <input type="number" name="${key}" min="${min}" max="${max}" step="${step}" required class="mover-edit-input">
                    </label>`).join('')}
            </div>
            <p class="mover-form-error" style="display:none;color:#dc2626"></p>
            <div class="mover-modal-buttons">
                <button type="submit" class="mover-btn-save">Запази тарифите</button>
                <button type="button" class="mover-btn-cancel">Отказ</button>
            </div>
        </form>`;
    document.body.appendChild(modal);
    const form = modal.querySelector('form');
    MOVER_TARIFF_FIELDS.forEach(([key]) => { form.elements[key].value = moverTariffs[key]; });
    modal.querySelector('.mover-btn-cancel').onclick = () => modal.remove();
    form.onsubmit = async (event) => {
        event.preventDefault();
        const next = {};
        MOVER_TARIFF_FIELDS.forEach(([key]) => { next[key] = Number(form.elements[key].value); });
        const clean = moverSanitizeTariffs(next);
        const invalid = MOVER_TARIFF_FIELDS.some(([key]) => clean[key] !== next[key]);
        const error = modal.querySelector('.mover-form-error');
        if (invalid) {
            error.textContent = 'Провери стойностите — някоя е извън допустимите граници.';
            error.style.display = 'block';
            return;
        }
        if (isDemoMode) {
            moverTariffs = clean;
            renderTariffs();
            moverDemoPersist();
            modal.remove();
            showToast('✅ Тарифите важат само при теб — в демото нищо не се записва на сървъра.', 'success');
            return;
        }
        try {
            const res = await fetch('mover-admin/save.php?page=calculator', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(clean)
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.ok) {
                moverTariffs = clean;
                renderTariffs();
                modal.remove();
                showToast('✅ Тарифите са запазени и вече важат.', 'success');
            } else if (res.status === 403) {
                error.textContent = 'Сесията е изтекла. Влез отново с #admin.';
                error.style.display = 'block';
            } else {
                error.textContent = 'Записът не мина. Опитай отново.';
                error.style.display = 'block';
            }
        } catch (e) {
            error.textContent = 'Няма връзка със сървъра. Опитай отново.';
            error.style.display = 'block';
        }
    };
}

// Делегирани кликове за бутоните на панела. Inline onclick атрибути
// НЕ се ползват: строга CSP (script-src 'self') ги блокира и моливчетата
// умират на хостинга. Шаблоните в клиентския HTML ползват същите
// data-mover-action атрибути (add-gallery-image / add-item).
document.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-mover-action]');
    if (!btn) return;
    const action = btn.dataset.moverAction;
    if (action === 'edit-field') { event.preventDefault(); openFieldModal(btn); }
    else if (action === 'edit-element') openEditModal(btn);
    else if (action === 'save-field') saveFieldEdit();
    else if (action === 'save-modal') saveModalEdit();
    else if (action === 'close-modal') closeModal();
    else if (action === 'move-section') moveSection(btn, Number(btn.dataset.dir) || 1);
    else if (action === 'delete-section') deleteSection(btn);
    else if (action === 'add-section') addSection(btn.dataset.type);
    else if (action === 'edit-repeater') editRepeaterItem(btn);
    else if (action === 'delete-repeater') btn.closest('.mover-item')?.remove();
    else if (action === 'add-gallery-image') moverAddGalleryImage(btn);
    else if (action === 'add-item') moverAddItem(btn);
    else if (action === 'trigger-upload') moverTriggerImageUpload(btn);
});

// ---------- Вход и режим на редакция ----------

function adminLogin() {
    showLoginModal('Парола:');
}

function showLoginModal(message) {
    document.querySelector('.mover-modal')?.remove();
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.innerHTML = `
        <form class="mover-modal-content mover-login-form">
            <h2>Вход в админ</h2>
            <label class="mover-field">${message}
                <input type="password" name="password" autocomplete="current-password" class="mover-edit-input">
            </label>
            <div class="mover-modal-buttons">
                <button type="submit" class="mover-btn-save">Влез</button>
                <button type="button" class="mover-btn-cancel">Отказ</button>
            </div>
        </form>`;
    document.body.appendChild(modal);
    const form = modal.querySelector('form');
    const input = form.querySelector('input[name="password"]');
    input.focus();
    modal.querySelector('.mover-btn-cancel').onclick = () => {
        modal.remove();
        adminStarted = false;
        window.location.hash = '';
    };
    form.onsubmit = async (event) => {
        event.preventDefault();
        const pass = input.value;
        if (!pass) return;
        try {
            const res = await fetch('mover-admin/auth.php', {
                method: 'POST',
                body: JSON.stringify({ pass }),
                headers: { 'Content-Type': 'application/json' }
            });
            const data = await res.json();
            if (data.ok) {
                modal.remove();
                isAdmin = true;
                await loadContent();
                enableEditMode();
            } else if (res.status === 429) {
                modal.remove();
                adminStarted = false;
                alert('Твърде много грешни опити. Опитай отново след 15 минути.');
                window.location.hash = '';
            } else {
                showLoginModal('Грешна парола. Опитай отново:');
            }
        } catch (error) {
            modal.remove();
            adminStarted = false;
            alert('Админът не е достъпен в момента.');
            window.location.hash = '';
        }
    };
}

function enableEditMode() {
    document.body.classList.add('mover-edit-active');
    if (isDemoMode) injectDemoBanner();
    document.querySelectorAll('#cookie-consent, .cookie-consent, #cookie-banner, .cookie-banner, #cookieConsent, .cookieConsent').forEach(el => el.remove());
    injectGlobalSaveButton();

    // Hero заглавието и подзаглавието носят SEO-то и са заключени —
    // показват се с катинар, не се редактират през панела.
    injectHeroLockBadges();
    const selectors = [
        'footer p',
        '.mover-section h2',
        '.mover-section .content-container'
    ];
    const seen = new Set();
    selectors.forEach(selector => {
        document.querySelectorAll(selector).forEach(el => {
            if (!seen.has(el)) { seen.add(el); wrapEditableElement(el); }
        });
    });

    document.querySelectorAll('[data-mover-field]').forEach(wrapFieldElement);
    document.querySelectorAll('.add-image-btn').forEach(btn => {
        if (btn.nextElementSibling?.classList.contains('mover-format-note')) return;
        const note = document.createElement('p');
        note.className = 'mover-format-note';
        note.textContent = 'Снимките се свиват автоматично за бърз сайт. Поддържат се WebP, JPEG, PNG и GIF (максимум 8 MB). Пример: снимка 4,2 MB от телефон става около 180 KB WebP.';
        btn.after(note);
    });
    document.querySelectorAll('.mover-section').forEach(wrapSectionControls);
    injectAddSectionButtons();
    showToast(isDemoMode
        ? 'Публично демо без парола. Пробвай свободно — промените се виждат само при теб.'
        : 'Режим на редакция. Промените се пазят с „Запази всичко“.', 'success');
}

function injectHeroLockBadges() {
    const seen = new Set();
    ['#hero-title', '#hero-subtitle', '.hero h1', '.hero p',
     '.hero-section h1', '.hero-section p'].forEach(selector => {
        document.querySelectorAll(selector).forEach(el => {
            if (seen.has(el) || el.dataset.moverLocked) return;
            seen.add(el);
            el.dataset.moverLocked = '1';
            const badge = document.createElement('span');
            badge.className = 'mover-lock-badge';
            badge.textContent = '🔒 Защитено за SEO';
            badge.title = 'Това поле носи класирането в Google и е заключено. Променя се само при настройка от студиото.';
            el.after(badge);
        });
    });
}

function wrapEditableElement(element) {
    const wrapper = document.createElement('div');
    wrapper.className = 'mover-editable-wrapper';
    element.parentNode.insertBefore(wrapper, element);
    wrapper.appendChild(element);
    const controls = document.createElement('div');
    controls.className = 'mover-controls';
    controls.innerHTML = `<button type="button" class="mover-btn-edit" data-mover-action="edit-element">✏️ Редактирай</button>`;
    wrapper.appendChild(controls);
}

function wrapFieldElement(element) {
    // summary трябва да е първо дете на details — обвивка около него чупи ЧЗВ.
    // Затова моливчето влиза вътре в summary, а details се отваря за редакция.
    if (element.tagName === 'SUMMARY') {
        element.closest('details')?.setAttribute('open', '');
        const controls = document.createElement('span');
        controls.className = 'mover-controls';
        controls.innerHTML = `<button type="button" class="mover-btn-edit" data-mover-action="edit-field">✏️</button>`;
        element.appendChild(controls);
        return;
    }
    if (element.closest('details')) element.closest('details').setAttribute('open', '');
    const wrapper = document.createElement('span');
    wrapper.className = 'mover-editable-wrapper mover-field-wrapper';
    element.parentNode.insertBefore(wrapper, element);
    wrapper.appendChild(element);
    const controls = document.createElement('span');
    controls.className = 'mover-controls';
    controls.innerHTML = `<button type="button" class="mover-btn-edit" data-mover-action="edit-field">✏️</button>`;
    wrapper.appendChild(controls);
}

function openFieldModal(button) {
    const wrapper = button.closest('.mover-field-wrapper');
    const element = wrapper ? wrapper.querySelector('[data-mover-field]') : button.closest('[data-mover-field]');
    if (!element) return;
    currentEditingElement = element;
    const fieldKey = element.dataset.moverField || '';
    const hint = fieldKey === 'phone'
        ? 'Български номер, например 0882 59 51 35.'
        : fieldKey.startsWith('price_')
            ? 'Цена в евро, десетичните със запетая, например 1,50 €/км.'
            : '';
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <div class="mover-modal-content">
            <h2>Редакция</h2>
            <input type="text" id="mover-edit-input" class="mover-edit-input">
            ${hint ? '<p class="mover-field-hint"></p>' : ''}
            <div class="mover-modal-buttons">
                <button type="button" data-mover-action="save-field" class="mover-btn-save">Запази</button>
                <button type="button" data-mover-action="close-modal" class="mover-btn-cancel">Отказ</button>
            </div>
        </div>`;
    document.body.appendChild(modal);
    const hintEl = modal.querySelector('.mover-field-hint');
    if (hintEl) hintEl.textContent = hint;
    const input = document.getElementById('mover-edit-input');
    input.addEventListener('paste', (event) => {
        const text = event.clipboardData?.getData('text') || '';
        if (/[\r\n]/.test(text)) {
            event.preventDefault();
            showToast('Полето се пише на един ред.', 'error');
        }
    });
    input.value = element.textContent.replace('✏️', '').trim();
    input.focus();
    input.select();
}

function saveFieldEdit() {
    const input = document.getElementById('mover-edit-input');
    if (!currentEditingElement || !input) { closeModal(); return; }
    const element = currentEditingElement;
    const key = element.dataset.moverField || '';
    const value = input.value.trim();
    const oldValue = element.textContent.replace('✏️', '').trim();
    // Еднолентово поле: нов ред не се приема (иначе се слепва с текста).
    if (/[\r\n]/.test(input.value)) {
        showToast('Полето се пише на един ред.', 'error');
        input.focus();
        return;
    }
    // Празен телефон или цена не се приема — иначе сайтът остава без
    // номер за обаждане или с празна цена.
    if ((key === 'phone' || key.startsWith('price_')) && !value) {
        showToast(key === 'phone'
            ? 'Телефонът не може да е празен.'
            : 'Цената не може да е празна.', 'error');
        input.focus();
        return;
    }
    if (key === 'phone') {
        const phoneError = moverPhoneError(value);
        if (phoneError) { showToast(phoneError, 'error'); input.focus(); return; }
    }
    if (key.startsWith('price_')) {
        const priceError = moverPriceError(key, value, oldValue);
        if (priceError) { showToast(priceError, 'error'); input.focus(); return; }
        // „+1,50“ / „от 1,50“ / нощно „30“ стават каноничната форма
        // с единицата на полето, преди потвърждение и запис.
        const normalized = moverNormalizePrice(key, value, oldValue);
        if (normalized !== value) {
            input.value = normalized;
            return saveFieldEditNormalized(element, key, normalized, oldValue);
        }
        const newNum = (moverPriceNumbers(value).find(n => n.kind === 'perKm')
            || moverPriceNumbers(value).find(n => n.kind !== 'min') || {}).value;
        const oldNum = (moverPriceNumbers(oldValue).find(n => n.kind === 'perKm')
            || moverPriceNumbers(oldValue).find(n => n.kind !== 'min') || {}).value;
        // Голяма промяна (>50%) иска потвърждение — защита от грешка при писане.
        if (Number.isFinite(oldNum) && oldNum > 0 && Number.isFinite(newNum)
                && Math.abs(newNum - oldNum) / oldNum > 0.5) {
            moverConfirm(
                'Цената се променя от „' + oldValue + '“ на „' + value + '“. Сигурен ли си?',
                () => applyFieldEdit(element, key, value),
                { keepExisting: true });
            return;
        }
    }
    applyFieldEdit(element, key, value);
}

function saveFieldEditNormalized(element, key, value, oldValue) {
    const newNum = (moverPriceNumbers(value).find(n => n.kind === 'perKm')
        || moverPriceNumbers(value).find(n => n.kind !== 'min') || {}).value;
    const oldNum = (moverPriceNumbers(oldValue).find(n => n.kind === 'perKm')
        || moverPriceNumbers(oldValue).find(n => n.kind !== 'min') || {}).value;
    if (Number.isFinite(oldNum) && oldNum > 0 && Number.isFinite(newNum)
            && Math.abs(newNum - oldNum) / oldNum > 0.5) {
        moverConfirm(
            'Цената се променя от „' + oldValue + '“ на „' + value + '“. Сигурен ли си?',
            () => applyFieldEdit(element, key, value),
            { keepExisting: true });
        return;
    }
    applyFieldEdit(element, key, value);
}

function applyFieldEdit(element, key, value) {
    element.textContent = value;
    moverSyncFieldSideEffects(key, value);
    showToast('Готово. Натисни „Запази всичко“.', 'info');
    closeModal();
}

function wrapSectionControls(sectionEl) {
    if (sectionEl.querySelector(':scope > .mover-section-controls')) return;
    const controls = document.createElement('div');
    controls.className = 'mover-section-controls';
    controls.innerHTML = `
        <button type="button" data-mover-action="move-section" data-dir="-1" title="Нагоре">⬆️</button>
        <button type="button" data-mover-action="move-section" data-dir="1" title="Надолу">⬇️</button>
        <button type="button" data-mover-action="delete-section" title="Изтрий секцията">🗑️</button>`;
    sectionEl.appendChild(controls);
}

function moveSection(button, direction) {
    const section = button.closest('.mover-section');
    let sibling = direction < 0 ? section.previousElementSibling : section.nextElementSibling;
    while (sibling && !sibling.classList.contains('mover-section')) {
        sibling = direction < 0 ? sibling.previousElementSibling : sibling.nextElementSibling;
    }
    if (sibling) {
        if (direction < 0) section.parentNode.insertBefore(section, sibling);
        else section.parentNode.insertBefore(sibling, section);
        refreshAddSectionButtons();
    }
}

function moverConfirm(message, onYes, options = {}) {
    if (!options.keepExisting) document.querySelector('.mover-modal')?.remove();
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    if (options.keepExisting) modal.style.zIndex = '10003';
    modal.innerHTML = `
        <div class="mover-modal-content">
            <p class="mover-confirm-text"></p>
            <div class="mover-modal-buttons">
                <button class="mover-btn-save mover-confirm-yes">Да</button>
                <button class="mover-btn-cancel mover-confirm-no">Отказ</button>
            </div>
        </div>`;
    modal.querySelector('.mover-confirm-text').textContent = message;
    document.body.appendChild(modal);
    modal.querySelector('.mover-confirm-no').onclick = () => modal.remove();
    modal.querySelector('.mover-confirm-yes').onclick = () => { modal.remove(); onYes(); };
}

function deleteSection(button) {
    moverConfirm('Да изтрия ли тази секция?', () => {
        button.closest('.mover-section').remove();
        refreshAddSectionButtons();
        showToast('Секцията е изтрита. Натисни „Запази всичко“.', 'info');
    });
}

// ---------- Модал за текст ----------

function openEditModal(button) {
    const wrapper = button.closest('.mover-editable-wrapper');
    const element = wrapper.querySelector('h1, h2, p, .content-container');
    if (!element) return;
    currentEditingElement = element;

    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <div class="mover-modal-content">
            <h2>Редакция на текст</h2>
            <textarea id="mover-edit-textarea" rows="8"></textarea>
            <div class="mover-modal-buttons">
                <button type="button" data-mover-action="save-modal" class="mover-btn-save">Запази</button>
                <button type="button" data-mover-action="close-modal" class="mover-btn-cancel">Отказ</button>
            </div>
        </div>`;
    document.body.appendChild(modal);
    const textarea = document.getElementById('mover-edit-textarea');
    // Футър и заглавия се редактират като чист текст; само секционното
    // съдържание пази богатия текст и минава през чистача при запис.
    textarea.value = element.classList.contains('content-container')
        ? element.innerHTML
        : element.closest('footer') ? moverFooterText(element)
        : element.textContent.trim();
    textarea.focus();
}

function saveModalEdit() {
    const textarea = document.getElementById('mover-edit-textarea');
    if (currentEditingElement && textarea) {
        if (currentEditingElement.classList.contains('content-container')) {
            currentEditingElement.innerHTML = moverSanitizeHtml(textarea.value);
        } else if (currentEditingElement.closest('footer')) {
            moverSetFooterText(currentEditingElement, textarea.value);
        } else {
            currentEditingElement.textContent = textarea.value.trim();
        }
        showToast('Текстът е обновен. Натисни „Запази всичко“.', 'info');
    }
    closeModal();
}

function closeModalOnOverlay(event) {
    if (event.target.className === 'mover-modal') closeModal();
}

function closeModal() {
    document.querySelector('.mover-modal')?.remove();
    currentEditingElement = null;
}

// Esc затваря най-горния модал и изхвърля незаписаното, както клик отвън.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const modals = document.querySelectorAll('.mover-modal');
    if (!modals.length) return;
    modals[modals.length - 1].remove();
    if (modals.length === 1) currentEditingElement = null;
});

// ---------- Добавяне на секция ----------

let insertBeforeEl = null;

function makeAddSectionButton() {
    const btn = document.createElement('button');
    btn.className = 'mover-add-section-btn';
    btn.textContent = '➕ Добави секция тук';
    btn.onclick = () => {
        insertBeforeEl = btn.nextElementSibling;
        showAddSectionModal();
    };
    return btn;
}

function injectAddSectionButtons() {
    const container = moverEnsureSectionScaffold();
    container.querySelectorAll('.mover-section').forEach(section => {
        container.insertBefore(makeAddSectionButton(), section);
    });
    container.appendChild(makeAddSectionButton());
}

function refreshAddSectionButtons() {
    document.querySelectorAll('.mover-add-section-btn').forEach(b => b.remove());
    injectAddSectionButtons();
}

function showAddSectionModal() {
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <div class="mover-modal-content">
            <h2>Нова секция</h2>
            <div class="mover-section-choices">
                <button type="button" data-mover-action="add-section" data-type="text">📝 Текст</button>
                <button type="button" data-mover-action="add-section" data-type="image">🖼️ Снимка</button>
                <button type="button" data-mover-action="add-section" data-type="image-text">🖼️📝 Снимка и текст</button>
                <button type="button" data-mover-action="add-section" data-type="gallery">🎨 Галерия</button>
                <button type="button" data-mover-action="add-section" data-type="services">🧰 Услуги с цени</button>
                <button type="button" data-mover-action="add-section" data-type="reviews">⭐ Отзиви</button>
                <button type="button" data-mover-action="add-section" data-type="cta">📢 Призив за действие</button>
                <button type="button" data-mover-action="add-section" data-type="divider">➖ Разделител</button>
            </div>
            <div class="mover-modal-buttons">
                <button type="button" data-mover-action="close-modal" class="mover-btn-cancel">Отказ</button>
            </div>
        </div>`;
    document.body.appendChild(modal);
}

function addSection(type) {
    const defaults = {
        text: { title: 'Заглавие', content: 'Текст...' },
        image: { title: 'Заглавие' },
        'image-text': { title: 'Заглавие', content: 'Текст до снимката...' },
        gallery: { title: 'Галерия', images: [] },
        services: { title: 'Услуги', items: [{ title: 'Услуга', price: '', text: '' }] },
        reviews: { title: 'Отзиви от клиенти', items: [{ text: 'Отзив от клиент', author: '' }] },
        cta: { title: 'Свържете се с нас', content: 'Описание...', button: { text: 'Обадете се', href: 'tel:' } },
        divider: {}
    };
    const sectionEl = buildSection({ type, ...(defaults[type] || {}) });
    if (sectionEl) {
        const container = moverEnsureSectionScaffold();
        if (insertBeforeEl && insertBeforeEl.parentNode === container) {
            container.insertBefore(sectionEl, insertBeforeEl);
        } else {
            container.appendChild(sectionEl);
        }
        insertBeforeEl = null;
        refreshAddSectionButtons();
        sectionEl.querySelectorAll('h2, .content-container').forEach(wrapEditableElement);
        wrapSectionControls(sectionEl);
        sectionEl.scrollIntoView({ behavior: 'smooth' });
        showToast('Секцията е добавена. Редактирай и натисни „Запази всичко“.', 'info');
    }
    closeModal();
}

// ---------- Запис ----------

function injectGlobalSaveButton() {
    const container = document.createElement('div');
    container.id = 'mover-admin-controls';
    const hasCalculator = document.querySelector('[data-mover-calculator]');
    container.innerHTML = isDemoMode ? `
        ${hasCalculator ? '<button id="mover-tariffs">🧮 Тарифи на калкулатора</button>' : ''}
        <button id="mover-demo-reset">↩️ Върни демото в началото</button>
        <button id="mover-global-save">💾 Запази (само при теб)</button>` : `
        ${hasCalculator ? '<button id="mover-tariffs">🧮 Тарифи на калкулатора</button>' : ''}
        <button id="mover-restore">🕘 Предишни версии</button>
        <button id="mover-change-password">🔑 Смени парола</button>
        <button id="mover-global-save">💾 Запази всичко</button>`;
    document.body.appendChild(container);
    document.getElementById('mover-tariffs')?.addEventListener('click', openTariffsModal);
    document.getElementById('mover-global-save').addEventListener('click', saveAllContent);
    document.getElementById('mover-change-password')?.addEventListener('click', changePassword);
    document.getElementById('mover-restore')?.addEventListener('click', restorePrevious);
    document.getElementById('mover-demo-reset')?.addEventListener('click', moverDemoReset);
}


function moverRelativePath(src) {
    try {
        const url = new URL(src, location.href);
        const dir = location.pathname.replace(/[^/]*$/, '');
        return url.pathname.startsWith(dir) ? url.pathname.slice(dir.length) : url.pathname;
    } catch (e) { return src; }
}

function collectAllContent() {
    const sections = Array.from(document.querySelectorAll('.mover-section')).map(section => {
        const type = section.dataset.type || 'text';
        const base = { type };
        const h2 = section.querySelector(':scope > h2, :scope .mover-editable-wrapper h2');
        if (h2) base.title = h2.textContent.trim();
        const contentEl = section.querySelector('.content-container');
        if (contentEl) base.content = moverSanitizeHtml(contentEl.innerHTML.trim());

        if (type === 'image' || type === 'image-text') {
            const img = section.querySelector('img');
            if (img && img.src && !img.src.includes('placeholder') && !img.src.startsWith('data:')) {
                base.image = moverRelativePath(img.src);
            }
        }
        if (type === 'gallery') {
            base.images = Array.from(section.querySelectorAll('.gallery-grid img'))
                .map(img => img.src)
                .filter(src => src && !src.includes('placeholder') && !src.startsWith('data:'))
                .map(src => moverRelativePath(src));
        }
        if (type === 'services') {
            base.items = Array.from(section.querySelectorAll('.mover-item')).map(item => ({
                title: item.querySelector('.mover-item-title')?.textContent.trim() || '',
                price: item.querySelector('.mover-item-price')?.textContent.trim() || '',
                text: item.querySelector('.mover-item-text')?.textContent.trim() || ''
            }));
        }
        if (type === 'reviews') {
            base.items = Array.from(section.querySelectorAll('.mover-item')).map(item => ({
                text: item.querySelector('.mover-item-text')?.textContent.trim() || '',
                author: item.querySelector('.mover-item-author')?.textContent.trim() || ''
            }));
        }
        if (type === 'cta') {
            const btn = section.querySelector('.cta-button');
            if (btn) base.button = { text: btn.textContent.trim(), href: btn.getAttribute('href') || '#' };
        }
        return base;
    });

    const fields = {};
    document.querySelectorAll('[data-mover-field]').forEach(el => {
        fields[el.dataset.moverField] = el.textContent.replace('✏️', '').trim();
    });

    return {
        fields,
        hero: {
            title: moverSanitizeHtml(document.querySelector('#hero-title')?.innerHTML || document.querySelector('.hero h1')?.innerHTML || document.querySelector('.hero-section h1')?.innerHTML || ''),
            subtitle: moverSanitizeHtml(document.querySelector('#hero-subtitle')?.innerHTML || document.querySelector('.hero p')?.innerHTML || document.querySelector('.hero-section p')?.innerHTML || '')
        },
        sections,
        footer: { text: moverFooterText(document.querySelector('footer p')) }
    };
}

function changePassword() {
    if (isDemoMode) { showToast('В демото няма парола. На твоя сайт панелът е с парола.', 'info'); return; }
    document.querySelector('.mover-modal')?.remove();
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.innerHTML = `
        <form class="mover-modal-content mover-login-form">
            <h2>Смяна на парола</h2>
            <label class="mover-field">Сегашна парола:
                <input type="password" name="current" autocomplete="current-password" class="mover-edit-input">
            </label>
            <label class="mover-field">Нова парола (поне 10 знака):
                <input type="password" name="next" autocomplete="new-password" class="mover-edit-input">
            </label>
            <label class="mover-field">Повтори новата парола:
                <input type="password" name="confirm" autocomplete="new-password" class="mover-edit-input">
            </label>
            <p class="mover-form-error" style="display:none;color:#dc2626"></p>
            <div class="mover-modal-buttons">
                <button type="submit" class="mover-btn-save">Смени паролата</button>
                <button type="button" class="mover-btn-cancel">Отказ</button>
            </div>
        </form>`;
    document.body.appendChild(modal);
    const form = modal.querySelector('form');
    const error = modal.querySelector('.mover-form-error');
    const showError = (text) => { error.textContent = text; error.style.display = 'block'; };
    modal.querySelector('.mover-btn-cancel').onclick = () => modal.remove();
    form.onsubmit = async (event) => {
        event.preventDefault();
        const current = form.current.value;
        const next = form.next.value;
        if (next.length < 10) { showError('Паролата трябва да е поне 10 знака.'); return; }
        if (form.confirm.value !== next) { showError('Паролите не съвпадат.'); return; }
        try {
            const res = await fetch('mover-admin/change-password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ current, next })
            });
            const data = await res.json();
            if (data.ok) { modal.remove(); showToast('Паролата е сменена.', 'success'); }
            else if (res.status === 401) showError('Сегашната парола е грешна.');
            else showError('Паролата не беше сменена. Опитай отново.');
        } catch (e) {
            showError('Смяната не е достъпна в момента.');
        }
    };
}

async function restorePrevious() {
    if (isDemoMode) { moverDemoReset(); return; }
    let versions;
    try {
        const res = await fetch('mover-admin/restore.php', { cache: 'no-store' });
        const data = await res.json();
        if (!data.ok) throw new Error('list failed');
        versions = data.versions;
    } catch (error) {
        showToast('Списъкът с версии не е достъпен в момента.', 'error');
        return;
    }
    const fmt = (ts) => new Date(parseInt(String(ts).split('-')[0], 10) * 1000).toLocaleString('bg-BG', {
        day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
    const group = (title, page, list) => list && list.length ? `
        <h3 style="margin:14px 0 6px;font-size:15px">${title}</h3>
        ${list.map((ts, i) => `
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid #e5e7eb">
                <span>${fmt(ts)}${i === 0 ? ' <small>(последна преди текущата)</small>' : ''}</span>
                <button type="button" class="mover-btn-save mover-restore-version" data-page="${page}" data-version="${ts}">Върни</button>
            </div>`).join('')}` : '';
    const body = group('Съдържание на страницата', moverPageName(), versions[moverPageName()])
        + group('Тарифи на калкулатора', 'calculator', versions.calculator);
    document.querySelector('.mover-modal')?.remove();
    const modal = document.createElement('div');
    modal.className = 'mover-modal';
    modal.onclick = closeModalOnOverlay;
    modal.innerHTML = `
        <div class="mover-modal-content">
            <h2>Предишни версии</h2>
            <p class="mover-tariffs-note">Пазим последните 10 версии. Връщането не изтрива текущата — тя става най-новата предишна версия, така че можеш да се върнеш и обратно.</p>
            ${body || '<p>Още няма предишни версии. Първата ще се появи след първия запис.</p>'}
            <div class="mover-modal-buttons">
                <button type="button" class="mover-btn-cancel">Затвори</button>
            </div>
        </div>`;
    document.body.appendChild(modal);
    modal.querySelector('.mover-btn-cancel').onclick = () => modal.remove();
    modal.querySelectorAll('.mover-restore-version').forEach(btn => {
        btn.onclick = () => {
            const page = btn.dataset.page;
            const version = btn.dataset.version;
            moverConfirm('Да върна ли версията от ' + fmt(version) + '? Текущата версия се запазва и можеш да се върнеш обратно.', async () => {
                try {
                    const res = await fetch('mover-admin/restore.php?page=' + page + '&version=' + version, { method: 'POST' });
                    const data = await res.json();
                    if (data.ok) {
                        showToast('Версията е върната. Презареждам...', 'success');
                        setTimeout(() => window.location.reload(), 800);
                    } else if (res.status === 404) {
                        showToast('Тази версия вече я няма.', 'error');
                    } else {
                        showToast('Връщането не мина. Опитай отново.', 'error');
                    }
                } catch (error) {
                    showToast('Връщането не е достъпно в момента.', 'error');
                }
            });
        };
    });
}

async function saveAllContent() {
    // Защита и при запис: същите правила като при редакция на поле.
    const phoneEl = document.querySelector('[data-mover-field="phone"]');
    if (phoneEl) {
        const phoneError = moverPhoneError(phoneEl.textContent.replace('✏️', '').trim());
        if (phoneError) { showToast(phoneError, 'error'); return; }
    }
    let badPrice = null;
    document.querySelectorAll('[data-mover-field^="price_"]').forEach(el => {
        const v = el.textContent.replace('✏️', '').trim();
        // oldValue '' = текстова цена без число от стар сайт не блокира записа;
        // твърдите правила (0, таван, лева, 1.500) пак важат.
        if (moverPriceError(el.dataset.moverField, v, '')) badPrice = v;
    });
    if (badPrice !== null) {
        showToast('Има невалидна цена („' + badPrice + '“) — поправи я преди запис.', 'error');
        return;
    }
    if (isDemoMode) {
        moverDemoPersist();
        showToast('Запазено в демото. Бутонът „Върни демото в началото“ възстановява оригинала.', 'success');
        return;
    }
    const saveBtn = document.getElementById('mover-global-save');
    const original = saveBtn.textContent;
    saveBtn.textContent = '⏳ Запазване...';
    saveBtn.disabled = true;
    try {
        const content = collectAllContent();
        const res = await fetch('mover-admin/save.php?page=' + moverPageName(), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(content)
        });
        const result = await res.json().catch(() => ({}));
        if (res.ok && result.ok) {
            localStorage.removeItem('mover_content_backup');
            // Споделените цени/телефон save.php записва сам в
            // content/prices.json в същата заявка и го потвърждава
            // с prices:true — втора заявка не трябва. Само стар
            // save.php без това поле получава старата втора заявка
            // (page=prices), за да работи смесена версия при качване.
            let sharedOk = result.prices !== false;
            if (moverSharedPricesEnabled && result.prices === undefined) {
                const shared = {};
                Object.entries(content.fields || {}).forEach(([k, v]) => {
                    if (MOVER_SHARED_KEY.test(k)) shared[k] = v;
                });
                if (Object.keys(shared).length) {
                    try {
                        const r2 = await fetch('mover-admin/save.php?page=prices', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ fields: shared })
                        });
                        const d2 = await r2.json().catch(() => ({}));
                        sharedOk = r2.ok && d2.ok;
                    } catch (e) { sharedOk = false; }
                }
            }
            showToast(sharedOk
                ? '✅ Запазено. Промените са на живо.'
                : '⚠️ Страницата е запазена, но цените не се синхронизираха към другите страници. Опитай „Запази всичко“ отново.',
                sharedOk ? 'success' : 'error');
        } else if (res.status === 403) {
            localStorage.setItem('mover_content_backup', JSON.stringify(content));
            showToast('Сесията е изтекла. Влез отново с #admin — промените са пазени локално.', 'error');
        } else {
            localStorage.setItem('mover_content_backup', JSON.stringify(content));
            showToast('Записът не мина. Промените са пазени локално, опитай пак.', 'error');
        }
    } catch (error) {
        showToast('Няма връзка със сървъра. Опитай пак.', 'error');
    } finally {
        saveBtn.textContent = original;
        saveBtn.disabled = false;
    }
}

// ---------- Качване на снимки ----------

function moverTriggerImageUpload(el) {
    if (!isAdmin) return;
    el.querySelector('input')?.click();
}

function moverFormatSize(bytes) {
    if (!bytes) return '0 KB';
    if (bytes >= 1024 * 1024) return (bytes / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';
    return Math.max(1, Math.round(bytes / 1024)) + ' KB';
}

// В демото снимката не се качва; размерът след конверсия се смята
// в браузъра (canvas -> WebP, макс 1600 px), както прави сървърът.
function moverEstimateWebpSize(file) {
    return new Promise(resolve => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
            try {
                const scale = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
                canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(blob => { URL.revokeObjectURL(url); resolve(blob ? blob.size : null); }, 'image/webp', 0.82);
            } catch (e) { URL.revokeObjectURL(url); resolve(null); }
        };
        img.onerror = () => { URL.revokeObjectURL(url); resolve(null); };
        img.src = url;
    });
}

async function moverHandleImageUpload(inputElement) {
    const file = inputElement.files[0];
    if (!file) return;
    const uploadDiv = inputElement.closest('.img-upload');
    const img = uploadDiv.querySelector('img');
    const reader = new FileReader();
    reader.onload = () => { img.src = reader.result; };
    reader.readAsDataURL(file);

    if (isDemoMode) {
        uploadDiv.classList.add('has-image');
        const after = await moverEstimateWebpSize(file);
        showToast(after
            ? `Снимката се вижда само при теб — в демото не се качва на сървъра. Размер: ${moverFormatSize(file.size)} → около ${moverFormatSize(after)} WebP.`
            : 'Снимката се вижда само при теб — в демото не се качва на сървъра.', 'info');
        return;
    }

    try {
        const formData = new FormData();
        formData.append('image', file);
        const response = await fetch('mover-admin/upload.php', { method: 'POST', body: formData });
        const data = await response.json().catch(() => ({}));
        if (response.ok && data.ok) {
            img.src = data.url;
            uploadDiv.classList.add('has-image');
            showToast(data.before && data.after
                ? `✅ Снимката е качена: ${moverFormatSize(data.before)} → ${moverFormatSize(data.after)}. Натисни „Запази всичко“.`
                : '✅ Снимката е качена. Натисни „Запази всичко“.', 'success');
        } else {
            throw new Error(data.error || 'Upload failed');
        }
    } catch (error) {
        showToast('Качването не мина. Провери файла и опитай пак.', 'error');
    }
}

// ---------- Съобщения ----------

function showToast(message, type = 'info') {
    const toast = document.createElement('div');
    toast.className = `mover-toast mover-toast-${type}`;
    toast.textContent = message;
    document.body.appendChild(toast);
    setTimeout(() => toast.remove(), type === 'error' ? 6000 : 3500);
}

// ---------- Публично демо (#admin-demo) ----------

function injectDemoBanner() {
    if (document.getElementById('mover-demo-banner')) return;
    const banner = document.createElement('div');
    banner.id = 'mover-demo-banner';
    const text = document.createElement('span');
    text.textContent = 'Публично демо: промените се виждат само при теб и не се записват на сървъра. На твоя сайт панелът е с парола и промените се запазват истински.';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'mover-demo-banner-close';
    close.textContent = '×';
    close.title = 'Затвори';
    close.setAttribute('aria-label', 'Затвори надписа за демото');
    close.onclick = () => banner.remove();
    banner.append(text, close);
    document.body.appendChild(banner);
}

function moverDemoPersist() {
    try {
        const content = collectAllContent();
        const shared = {};
        Object.entries(content.fields || {}).forEach(([k, v]) => {
            if (MOVER_SHARED_KEY.test(k)) shared[k] = v;
        });
        sessionStorage.setItem(MOVER_DEMO_KEY, JSON.stringify({
            content,
            shared: moverValidSharedFields(shared),
            tariffs: { ...moverTariffs }
        }));
    } catch (e) { /* sessionStorage може да е недостъпен — промените остават на екрана */ }
}

function moverDemoRestore() {
    try {
        const raw = sessionStorage.getItem(MOVER_DEMO_KEY);
        if (!raw) return false;
        const saved = JSON.parse(raw);
        if (saved.content) {
            renderHero(saved.content.hero);
            renderFields(saved.content.fields);
            renderSections(saved.content.sections || []);
            renderFooter(saved.content.footer);
        }
        // Споделените цени от демото важат и на другата страница.
        if (moverSharedPricesEnabled && saved.shared) {
            renderFields(moverValidSharedFields(saved.shared));
        }
        if (saved.tariffs) {
            moverTariffs = moverSanitizeTariffs(saved.tariffs);
            renderTariffs();
        }
        return true;
    } catch (e) { return false; }
}

function moverDemoReset() {
    try { sessionStorage.removeItem(MOVER_DEMO_KEY); } catch (e) {}
    window.location.reload();
}

// ---------- Старт ----------

let adminStarted = false;

document.addEventListener('DOMContentLoaded', async () => {
    window.MoverCalculator.ready = loadCalculatorTariffs();
    if (isDemoMode) {
        adminStarted = true;
        await Promise.all([loadContent(), window.MoverCalculator.ready]);
        moverDemoRestore();
        enableEditMode();
    } else if (isAdmin) { adminStarted = true; adminLogin(); }
    else loadContent();
});

// Ако #admin се добави след зареждането (без рефреш), пак искаме парола.
// #admin-demo след зареждане презарежда страницата в пробен режим.
window.addEventListener('hashchange', () => {
    // Смяна на режима след зареждане: презареждането дава чисто състояние
    // (демо -> #admin показва входа с парола, #admin -> демо влиза в проба).
    if (MOVER_DEMO_ENABLED && window.location.hash === '#admin-demo' && !isDemoMode) {
        window.location.reload();
        return;
    }
    if (window.location.hash === '#admin' && isDemoMode) {
        window.location.reload();
        return;
    }
    if (window.location.hash === '#admin' && !adminStarted) {
        adminStarted = true;
        adminLogin();
    }
});
