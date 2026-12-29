<?php
// Mover Admin — запис на съдържанието в content/<page>.json.
// Само за влязъл администратор. Пази резервно копие преди всеки запис.
// Записът е атомарен и заключен срещу едновременна редакция; данните се
// валидират по схема. След запис статичният HTML на страницата се
// прегенерира (hero, маркирани полета, footer, секции), така че
// критичното съдържание е в първоначалния HTML, не само през JS/JSON.

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure'   => !empty($_SERVER['HTTPS']),
]);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (empty($_SESSION['mover_auth'])) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Unauthorized']));
}

// Сесията изтича след 8 часа бездействие от входа.
if (time() - (int) ($_SESSION['mover_auth_time'] ?? 0) > 8 * 3600) {
    $_SESSION = [];
    session_destroy();
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Session expired']));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Method not allowed']));
}

$page = $_GET['page'] ?? 'index';
if (!preg_match('/^[a-z0-9_-]+$/', $page)) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Invalid page']));
}

$raw = file_get_contents('php://input');
if (strlen($raw) > 2 * 1024 * 1024) {
    http_response_code(413);
    exit(json_encode(['ok' => false, 'error' => 'Content too large']));
}
$input = json_decode($raw, true);
if (!is_array($input)) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Invalid JSON']));
}

require_once __DIR__ . '/common.php';

// ---------- Валидация по схема ----------
function mover_str($v, $max) {
    return is_string($v) && mb_strlen($v) <= $max;
}
function mover_validate($page, $input) {
    if ($page === 'calculator') {
        // Тарифи: само числа в разумни граници.
        foreach ($input as $k => $v) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', (string) $k)) return false;
            if (!is_int($v) && !is_float($v)) return false;
            if ($v < 0 || $v > 100000) return false;
        }
        return count($input) <= 64;
    }
    foreach (array_keys($input) as $k) {
        if (!in_array($k, ['fields', 'hero', 'sections', 'footer', 'bandMins'], true)) return false;
    }
    if (isset($input['bandMins'])) {
        // Минимумите на лентите се пазят отделно от полето (виж
        // mover_seed_band_mins); сървърът ги презаписва със своите.
        if (!is_array($input['bandMins']) || count($input['bandMins']) > 16) return false;
        foreach ($input['bandMins'] as $k => $v) {
            if (!preg_match('/^price_[a-z0-9_]+$/', (string) $k)) return false;
            if (!is_numeric($v) || $v <= 0 || $v > 2000) return false;
        }
    }
    if (isset($input['fields'])) {
        if (!is_array($input['fields']) || count($input['fields']) > 200) return false;
        foreach ($input['fields'] as $k => $v) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', (string) $k)) return false;
            if (!mover_str($v, 2000)) return false;
            // Цените се валидират на сървъра със същите правила като
            // в браузъра — под 0,50 €/км, тавани, точна форма.
            if (mover_price_error((string) $k, $v) !== '') return false;
        }
    }
    if (isset($input['hero'])) {
        if (!is_array($input['hero'])) return false;
        foreach (['title', 'subtitle'] as $k) {
            if (isset($input['hero'][$k]) && !mover_str($input['hero'][$k], 2000)) return false;
        }
    }
    if (isset($input['footer'])) {
        if (!is_array($input['footer'])) return false;
        if (isset($input['footer']['text']) && !mover_str($input['footer']['text'], 2000)) return false;
    }
    if (isset($input['sections'])) {
        if (!is_array($input['sections']) || count($input['sections']) > 100) return false;
        $types = ['text', 'image', 'image-text', 'gallery', 'services', 'reviews', 'cta', 'divider'];
        foreach ($input['sections'] as $s) {
            if (!is_array($s) || !in_array($s['type'] ?? '', $types, true)) return false;
            foreach (['title', 'content', 'image'] as $k) {
                if (isset($s[$k]) && !mover_str($s[$k], 50000)) return false;
            }
            if (isset($s['images'])) {
                if (!is_array($s['images']) || count($s['images']) > 100) return false;
                foreach ($s['images'] as $img) {
                    if (!mover_str($img, 500)) return false;
                }
            }
            if (isset($s['items'])) {
                if (!is_array($s['items']) || count($s['items']) > 200) return false;
                foreach ($s['items'] as $item) {
                    if (!is_array($item)) return false;
                    foreach ($item as $v) {
                        if (!mover_str($v, 5000)) return false;
                    }
                }
            }
            if (isset($s['button'])) {
                if (!is_array($s['button'])) return false;
                foreach (['text', 'href'] as $k) {
                    if (isset($s['button'][$k]) && !mover_str($s['button'][$k], 500)) return false;
                }
            }
        }
    }
    return true;
}
if (!mover_validate($page, $input)) {
    http_response_code(422);
    exit(json_encode(['ok' => false, 'error' => 'Invalid content schema']));
}

$contentDir = __DIR__ . '/../content';
if (!is_dir($contentDir)) {
    mkdir($contentDir, 0755, true);
}
$file = $contentDir . '/' . $page . '.json';

// Заключване срещу едновременна редакция: вторият запис чака първия.
$lockHandle = fopen($contentDir . '/.mover-save.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'Lock failed']));
}

// Старите споделени цени/телефон — за разпространение към схемата,
// amp.html и llms файловете след записа (виж mover_propagate_shared).
$oldShared = [];
$pricesFile = $contentDir . '/prices.json';
if (is_file($pricesFile)) {
    $pricesData = json_decode((string) file_get_contents($pricesFile), true);
    if (is_array($pricesData['fields'] ?? null)) $oldShared = $pricesData['fields'];
}

// Старо копие без footer: допълваме го от текущия HTML, докато той
// още показва оригиналния долен текст — иначе restore на това копие
// няма откъде да върне футъра. Същото за текущия JSON.
if ($page !== 'calculator' && $page !== 'prices') {
    mover_seed_footer_backups($file, __DIR__ . '/../' . $page . '.html', true);
    mover_seed_band_mins($file, __DIR__ . '/../' . $page . '.html', true);
}

// Резервно копие преди презапис; пазят се последните 10.
if (is_file($file)) {
    copy($file, $file . '.bak.' . mover_backup_suffix());
    $backups = glob($file . '.bak.*') ?: [];
    sort($backups);
    while (count($backups) > 10) {
        @unlink(array_shift($backups));
    }
}

// H1 е заключен: заявката не може да го смени. Запазваме заглавието
// от съществуващия JSON; ако такова няма, не приемаме ново от заявката.
if (isset($input['hero']) && is_array($input['hero'])) {
    $existing = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!empty($existing['hero']['title']) && is_string($existing['hero']['title'])) {
        $input['hero']['title'] = $existing['hero']['title'];
    } else {
        unset($input['hero']['title']);
    }
    if (isset($input['hero']['subtitle'])) {
        $input['hero']['subtitle'] = mover_sanitize_html($input['hero']['subtitle']);
    }
}
// Секциите се чистят на сървъра преди запис, не само при рендер.
if (isset($input['sections']) && is_array($input['sections'])) {
    foreach ($input['sections'] as &$section) {
        if (isset($section['content'])) $section['content'] = mover_sanitize_html($section['content']);
        if (isset($section['image'])) $section['image'] = mover_safe_image_src($section['image']);
        if (isset($section['images']) && is_array($section['images'])) {
            $section['images'] = array_values(array_filter(array_map('mover_safe_image_src', $section['images'])));
        }
        if (isset($section['button']['href'])
                && !preg_match('/^(https?:\/\/|tel:|mailto:|\/|#)/', trim($section['button']['href']))) {
            $section['button']['href'] = '#';
        }
    }
    unset($section);
}

// Footer винаги се записва, с \n редове: от заявката, иначе от
// съществуващия JSON, иначе от статичния HTML. Така резервното копие
// от първия запис нататък носи долния текст и restore го връща.
if ($page !== 'calculator') {
    $footerText = '';
    if (isset($input['footer']['text']) && is_string($input['footer']['text'])) {
        $footerText = mover_normalize_footer_text($input['footer']['text']);
    }
    if ($footerText === '') {
        $existing = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!empty($existing['footer']['text']) && is_string($existing['footer']['text'])) {
            $footerText = mover_normalize_footer_text($existing['footer']['text']);
        }
    }
    if ($footerText === '') {
        $pageHtml = __DIR__ . '/../' . $page . '.html';
        if (is_file($pageHtml)) {
            $footerText = mover_footer_text_from_html((string) file_get_contents($pageHtml));
        }
    }
    $input['footer'] = ['text' => $footerText];
}

// bandMins: минимумите на лентите живеят отделно от полето, за да
// пази полето/клетката оригиналния формат. Старите (от допълването
// преди записа) са за разпространението на старите стойности; новите
// следват полето, ако собственикът е записал минимум в него.
$oldBandMins = [];
if ($page !== 'calculator' && $page !== 'prices') {
    $existing = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $bandMins = is_array($existing['bandMins'] ?? null) ? $existing['bandMins'] : [];
    $oldBandMins = $bandMins;
    foreach (($input['fields'] ?? []) as $k => $v) {
        if (!is_string($v)) continue;
        $numbers = mover_canonical_price_numbers((string) $k, $v);
        if ($numbers === null) continue;
        foreach ($numbers as $n) {
            if ($n['kind'] === 'min') $bandMins[$k] = $n['value'];
        }
    }
    if ($bandMins) $input['bandMins'] = $bandMins;
    else unset($input['bandMins']);
} else {
    unset($input['bandMins']);
}

// Атомарен запис: първо временен файл, после преименуване.
$tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
ini_set('serialize_precision', '-1');
$json = json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// Some hosts ignore serialize_precision and write long float tails (1.0500000000000000444...).
// Trim numeric values back to at most 4 decimal places.
$json = preg_replace_callback('/(:\s*)(-?\d+\.\d{5,})/', function ($m) {
    $rounded = rtrim(rtrim(number_format((float) $m[2], 4, '.', ''), '0'), '.');
    return $m[1] . $rounded;
}, $json);
if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $file)) {
    @unlink($tmp);
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'Write failed']));
}

// ---------- Прегенериране на статичния HTML ----------
// Критичното съдържание влиза в първоначалния HTML: hero, маркирани
// полета (data-mover-field), footer и секциите в #mover-container.
// Ако HTML файлът липсва или нещо се провали, JSON записът остава
// валиден и отговорът честно казва prerender:false.
function mover_prerender($page, $input) {
    if ($page === 'calculator') {
        // Тарифите се вписват и в статичния HTML (data-tariff полетата),
        // за да са цените верни и без JS — не само в calculator.json.
        $htmlFile = __DIR__ . '/../index.html';
        if (!is_file($htmlFile) || !is_writable($htmlFile)) return false;
        $html = file_get_contents($htmlFile);
        if ($html === false) return false;
        $orig = $html;
        foreach ($input as $key => $value) {
            if (!is_numeric($value)) continue;
            if ($key === 'nightPercent') {
                $text = '+' . (int) $value . '%';
            } elseif (substr($key, -5) === 'PerKm') {
                $text = number_format((float) $value, 2, '.', '') . ' €/км';
            } else {
                $text = (int) $value . ' €';
            }
            $html = preg_replace_callback(
                '/(<([a-z0-9]+)[^>]*data-tariff="' . preg_quote($key, '/') . '"[^>]*>).*?(<\/\2>)/s',
                function ($m) use ($text) { return $m[1] . $text . $m[3]; },
                $html);
        }
        if ($html === $orig) return true;
        $tmpHtml = $htmlFile . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmpHtml, $html, LOCK_EX) === false || !rename($tmpHtml, $htmlFile)) {
            @unlink($tmpHtml);
            return false;
        }
        @chmod($htmlFile, 0644);
        return true;
    }
    $htmlFile = __DIR__ . '/../' . $page . '.html';
    if (!is_file($htmlFile) || !is_writable($htmlFile)) return false;
    $html = file_get_contents($htmlFile);
    if ($html === false) return false;
    $orig = $html;

    // H1 е заключен и не се презаписва от заявка. Подзаглавието минава
    // през сървърно чистене на HTML.
    if (!empty($input['hero']['subtitle'])) {
        $subtitle = mover_sanitize_html($input['hero']['subtitle']);
        $html = preg_replace_callback('/(<p[^>]*id="hero-subtitle"[^>]*>).*?(<\/p>)/s',
            function ($m) use ($subtitle) { return $m[1] . $subtitle . $m[2]; }, $html, 1);
    }
    // Маркирани полета: <span data-mover-field="phone">...</span>
    foreach (($input['fields'] ?? []) as $key => $value) {
        $html = preg_replace_callback(
            '/(<([a-z0-9]+)[^>]*data-mover-field="' . preg_quote($key, '/') . '"[^>]*>)(.*?)(<\/\2>)/s',
            function ($m) use ($value) {
                $inner = mover_esc($value);
                // Вложен маркер за цена в ЧЗВ отговор (data-faq-price span)
                // се пази, когато текстът около него не е пипан — иначе
                // следващата смяна на цената няма какво да синхронизира.
                // Ако клиентът е пренаписал отговора, неговият текст печели.
                if (preg_match('/^(.*?)<span[^>]*data-faq-price="[^"]*"[^>]*>.*?<\/span>(.*)$/s', $m[3], $span)) {
                    $prefix = html_entity_decode(strip_tags($span[1]), ENT_QUOTES, 'UTF-8');
                    $suffix = html_entity_decode(strip_tags($span[2]), ENT_QUOTES, 'UTF-8');
                    if ($prefix !== '' && strpos($value, $prefix) === 0
                            && ($suffix === '' || substr($value, -strlen($suffix)) === $suffix)) {
                        $middle = substr($value, strlen($prefix),
                            strlen($value) - strlen($prefix) - strlen($suffix));
                        $spanOpen = preg_replace('/>.*$/s', '>', substr($m[3], strlen($span[1])));
                        $inner = mover_esc($prefix) . $spanOpen . mover_esc($middle)
                            . '</span>' . mover_esc($suffix);
                    }
                }
                return $m[1] . $inner . $m[4];
            },
            // Всички срещания: телефонът може да стои на няколко места.
            $html);
    }
    $html = mover_sync_faq_schema($html, $input['fields'] ?? []);
    // Footer: първият <p> във <footer>, редовете с <br> (не сливане).
    if (isset($input['footer']['text']) && is_string($input['footer']['text'])) {
        $footerHtml = mover_footer_html($input['footer']['text']);
        $html = preg_replace_callback('/(<footer\b[^>]*>.*?<p[^>]*>).*?(<\/p>)/s',
            function ($m) use ($footerHtml) { return $m[1] . $footerHtml . $m[2]; },
            $html, 1);
    }
    // Секции в #mover-container (само ако контейнерът е празен или
    // съдържа само mover-section елементи — не пипаме чуждо съдържание).
    if (isset($input['sections'])) {
        $sectionsHtml = '';
        foreach ($input['sections'] as $s) $sectionsHtml .= mover_section_html($s) . "\n";
        $marked = "<!-- mover:sections:start -->\n" . $sectionsHtml . "<!-- mover:sections:end -->";
        if (strpos($html, '<!-- mover:sections:start -->') !== false) {
            $html = preg_replace_callback('/<!-- mover:sections:start -->.*?<!-- mover:sections:end -->/s',
                function () use ($marked) { return $marked; }, $html, 1);
        } else {
            // Първи път: само ако контейнерът е празен.
            $html = preg_replace_callback('/(<div[^>]*id="mover-container"[^>]*>)\s*(<\/div>)/s',
                function ($m) use ($marked) { return $m[1] . "\n" . $marked . "\n" . $m[2]; }, $html, 1);
        }
    }
    if ($html === $orig) return true; // нищо за промяна — пак е актуално
    $tmpHtml = $htmlFile . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmpHtml, $html, LOCK_EX) === false || !rename($tmpHtml, $htmlFile)) {
        @unlink($tmpHtml);
        return false;
    }
    @chmod($htmlFile, 0644);
    return true;
}


$prerender = mover_prerender($page, $input);

// Споделените цени/телефон се записват в content/prices.json от самия
// save.php, в същата заявка и под същото заключване — панелът вече не
// прави втора заявка (page=prices), която можеше да падне след като
// страницата и статичните копия вече са обновени. Редът е важен:
// първо prices.json, после разпространението към схема/AMP/llms.
// Пишем само ако файлът вече съществува: наличието му е включването
// на споделените цени за сайта (meta mover-shared-prices), сайт без
// него не получава нов файл от обикновен запис.
$newShared = [];
foreach (($input['fields'] ?? []) as $k => $v) {
    if ($k === 'phone' || strpos($k, 'price_') === 0) $newShared[$k] = $v;
}
$pricesOk = true;
$mergedShared = $newShared ? array_merge($oldShared, $newShared) : $oldShared;
if ($newShared && $page === 'prices') {
    // Старият панел още праща втора заявка page=prices: тя е безвредна
    // и идемпотентна. Основният запис вече е писал файла; ако заявката
    // носи само част от полетата, връщаме липсващите от предишното
    // съдържание, вместо prices.json да се свие до подаденото.
    if ($mergedShared !== $newShared) {
        $tmpPrices = $pricesFile . '.tmp.' . bin2hex(random_bytes(4));
        $pricesJson = json_encode(['fields' => $mergedShared],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($pricesJson === false
                || file_put_contents($tmpPrices, $pricesJson, LOCK_EX) === false
                || !rename($tmpPrices, $pricesFile)) {
            @unlink($tmpPrices);
            $pricesOk = false;
            $mergedShared = $oldShared;
        } else {
            @chmod($pricesFile, 0644);
        }
    }
} elseif ($newShared) {
    if (!is_file($pricesFile)) {
        $pricesOk = false;
    } else {
        // Сливане, не замяна: страница с част от полетата (само телефон)
        // не трие останалите цени; редът на ключовете се пази, защото
        // разпространението съпоставя каталога по него.
        $mergedShared = array_merge($oldShared, $newShared);
        if ($mergedShared !== $oldShared) {
            copy($pricesFile, $pricesFile . '.bak.' . mover_backup_suffix());
            $priceBackups = glob($pricesFile . '.bak.*') ?: [];
            sort($priceBackups, SORT_STRING);
            while (count($priceBackups) > 10) @unlink(array_shift($priceBackups));
            $tmpPrices = $pricesFile . '.tmp.' . bin2hex(random_bytes(4));
            $pricesJson = json_encode(['fields' => $mergedShared],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($pricesJson === false
                    || file_put_contents($tmpPrices, $pricesJson, LOCK_EX) === false
                    || !rename($tmpPrices, $pricesFile)) {
                @unlink($tmpPrices);
                $pricesOk = false;
                $mergedShared = $oldShared;
            } else {
                @chmod($pricesFile, 0644);
            }
        }
    }
}

// Цени/телефон: статичните копия (схема, AMP, llms) следват записа.
// При неуспешен запис на prices.json не разпространяваме: старите
// стойности остават навсякъде и повторен „Запази всичко“ довършва.
// Разпространението вижда минимума от bandMins, дори когато полето
// носи само ставка — иначе бележките/опциите/llms опашката не следват
// върнат или сменен минимум. prices.json остава с оригиналния формат.
$propagated = ($pricesOk && $newShared)
    ? mover_propagate_shared(
        mover_effective_shared($oldShared, $oldBandMins),
        mover_effective_shared($mergedShared, $input['bandMins'] ?? [])) : [];

flock($lockHandle, LOCK_UN);
fclose($lockHandle);

echo json_encode(['ok' => true, 'prerender' => $prerender,
    'prices' => $pricesOk, 'propagated' => $propagated]);
