<?php
// Mover Admin — връщане на предишната версия на съдържанието.
// Разменя текущия content/<page>.json с най-новото резервно копие,
// така че и връщането може да се отмени с повторно натискане.

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure'   => !empty($_SERVER['HTTPS']),
]);

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['mover_auth'])) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Unauthorized']));
}

if (time() - (int) ($_SESSION['mover_auth_time'] ?? 0) > 8 * 3600) {
    $_SESSION = [];
    session_destroy();
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Session expired']));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Списък с предишните версии: съдържание и тарифи поотделно,
    // най-новата първа. Връща само времена, не съдържание.
    $contentDir = __DIR__ . '/../content';
    $list = [];
    foreach (['index', 'calculator', 'prices'] as $name) {
        $versions = [];
        foreach (glob($contentDir . '/' . $name . '.json.bak.*') ?: [] as $bak) {
            // Токенът е време или време-микросекунди-случайно; връща се
            // както е, за да сочи точния файл при връщане.
            $token = substr($bak, strpos($bak, '.json.bak.') + strlen('.json.bak.'));
            if (preg_match('/^\d+(-\d+-[a-f0-9]+)?$/', $token)) $versions[] = $token;
        }
        rsort($versions, SORT_STRING);
        $list[$name] = array_slice($versions, 0, 10);
    }
    echo json_encode(['ok' => true, 'versions' => $list]);
    exit;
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

require_once __DIR__ . '/common.php';

function mover_restore_file($file, $version = null) {
    if ($version !== null) {
        $latest = $file . '.bak.' . $version;
        if (!is_file($latest)) return false;
    } else {
        $backups = glob($file . '.bak.*') ?: [];
        sort($backups);
        $latest = end($backups);
    }
    if ($latest === false || !is_file($latest)) return false;
    // Размяна: текущата версия става най-новото копие, копието става текуща.
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    if (is_file($file) && !copy($file, $tmp)) return false;
    if (!copy($latest, $file)) {
        @unlink($tmp);
        return false;
    }
    if (is_file($tmp)) {
        rename($tmp, $file . '.bak.' . mover_backup_suffix());
        @unlink($latest);
        $backups = glob($file . '.bak.*') ?: [];
        sort($backups);
        while (count($backups) > 10) {
            @unlink(array_shift($backups));
        }
    }
    return true;
}

$contentDir = __DIR__ . '/../content';
// Същото заключване като при запис — връщане и запис не се застъпват.
$lockHandle = fopen($contentDir . '/.mover-save.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'Lock failed']));
}
$pricesFile = $contentDir . '/prices.json';
$oldShared = [];
if (is_file($pricesFile)) {
    $pricesData = json_decode((string) file_get_contents($pricesFile), true);
    if (is_array($pricesData['fields'] ?? null)) $oldShared = $pricesData['fields'];
}
$file = $contentDir . '/' . $page . '.json';
$version = isset($_GET['version'])
    && preg_match('/^\d+(-\d+-[a-f0-9]+)?$/', (string) $_GET['version'])
    ? (string) $_GET['version'] : null;
// Текущият JSON става резервно копие при размяната: ако няма footer
// поле, допълваме го от текущия HTML (неговият текст). Копието, което
// възстановяваме, не се пипа — то е допълнено при записа, който го е
// създал; тук HTML вече показва новия текст.
if ($page !== 'calculator' && $page !== 'prices') {
    mover_seed_footer_backups($file, __DIR__ . '/../' . $page . '.html', false);
    mover_seed_band_mins($file, __DIR__ . '/../' . $page . '.html', false);
}
// Минимумите преди връщането (текущият JSON след допълването) — за
// разпространението на старите стойности, ако полето е само ставка.
$currentBandMins = [];
if (is_file($file)) {
    $currentContent = json_decode((string) file_get_contents($file), true);
    if (is_array($currentContent['bandMins'] ?? null)) {
        $currentBandMins = $currentContent['bandMins'];
    }
}
$restored = mover_restore_file($file, $version);

// Тарифите на калкулатора живеят в отделен файл (calculator.json),
// но за собственика връщането е едно действие — връщаме и тях.
$calcFile = $contentDir . '/calculator.json';
$calcRestored = false;
if ($version === null && $page !== 'calculator' && is_file($calcFile)) {
    $calcRestored = mover_restore_file($calcFile);
}

if (!$restored && !$calcRestored) {
    http_response_code(404);
    exit(json_encode(['ok' => false, 'error' => 'No backup']));
}

// След връщане полетата, ЧЗВ схемата и секциите се вписват в статичния HTML
// от възстановения index.json — иначе страницата и схемата остават стари.
$contentFile = $contentDir . '/' . $page . '.json';
if ($page !== 'calculator' && is_file($contentFile)) {
    $content = json_decode((string) file_get_contents($contentFile), true);
    $htmlFile = __DIR__ . '/../' . $page . '.html';
    if (is_array($content) && is_file($htmlFile) && is_writable($htmlFile)) {
        $html = file_get_contents($htmlFile);
        if ($html !== false) {
            $orig = $html;
            // Същото прегенериране като save.php — всички полета, не само
            // маркираните: подзаглавие, полета, ЧЗВ схема, footer, секции.
            // H1 е заключен и не се пипа. isset, не !empty: възстановена
            // празна стойност също трябва да изчисти страницата.
            if (isset($content['hero']['subtitle']) && is_string($content['hero']['subtitle'])) {
                $subtitle = mover_sanitize_html($content['hero']['subtitle']);
                $html = preg_replace_callback('/(<p[^>]*id="hero-subtitle"[^>]*>).*?(<\/p>)/s',
                    function ($m) use ($subtitle) { return $m[1] . $subtitle . $m[2]; }, $html, 1);
            }
            foreach (($content['fields'] ?? []) as $key => $value) {
                if (!is_string($value)) continue;
                $html = preg_replace_callback(
                    '/(<([a-z0-9]+)[^>]*data-mover-field="' . preg_quote($key, '/') . '"[^>]*>)(.*?)(<\/\2>)/s',
                    function ($m) use ($value) {
                        $inner = mover_esc($value);
                        // Вложен маркер за цена в ЧЗВ отговор се пази,
                        // както при запис — иначе следващата смяна на
                        // цената няма какво да синхронизира.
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
                    $html);
            }
            $html = mover_sync_faq_schema($html, $content['fields'] ?? []);
            // Footer: първият <p> във <footer>, както при запис — редовете
            // с <br>. Старо копие без footer поле: долният текст се взима
            // от текущата страница и се вписва в JSON, за да го има за
            // следващите връщания (старата стойност не е била записана).
            $footerText = (isset($content['footer']['text']) && is_string($content['footer']['text']))
                ? mover_normalize_footer_text($content['footer']['text'])
                : mover_footer_text_from_html($html);
            $footerHtml = mover_footer_html($footerText);
            $html = preg_replace_callback('/(<footer\b[^>]*>.*?<p[^>]*>).*?(<\/p>)/s',
                function ($m) use ($footerHtml) { return $m[1] . $footerHtml . $m[2]; },
                $html, 1);
            if (!isset($content['footer']['text']) || $content['footer']['text'] !== $footerText) {
                $content['footer'] = ['text' => $footerText];
                $tmpJson = $contentFile . '.tmp.' . bin2hex(random_bytes(4));
                $json = json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json !== false && file_put_contents($tmpJson, $json, LOCK_EX) !== false) {
                    rename($tmpJson, $contentFile);
                    @chmod($contentFile, 0644);
                } else {
                    @unlink($tmpJson);
                }
            }
            // Секции в #mover-container — същата логика като save.php:
            // маркираният блок се заменя изцяло (празни секции = празен
            // блок, старите секции изчезват); първи път само ако
            // контейнерът е празен, чуждо съдържание не се пипа.
            if (isset($content['sections']) && is_array($content['sections'])) {
                $sectionsHtml = '';
                foreach ($content['sections'] as $s) {
                    if (is_array($s) && isset($s['type'])) $sectionsHtml .= mover_section_html($s) . "\n";
                }
                $marked = "<!-- mover:sections:start -->\n" . $sectionsHtml . "<!-- mover:sections:end -->";
                if (strpos($html, '<!-- mover:sections:start -->') !== false) {
                    $html = preg_replace_callback('/<!-- mover:sections:start -->.*?<!-- mover:sections:end -->/s',
                        function () use ($marked) { return $marked; }, $html, 1);
                } else {
                    $html = preg_replace_callback('/(<div[^>]*id="mover-container"[^>]*>)\s*(<\/div>)/s',
                        function ($m) use ($marked) { return $m[1] . "\n" . $marked . "\n" . $m[2]; }, $html, 1);
                }
            }
            if ($html !== $orig) {
                $tmpHtml = $htmlFile . '.tmp.' . bin2hex(random_bytes(4));
                if (file_put_contents($tmpHtml, $html, LOCK_EX) !== false && rename($tmpHtml, $htmlFile)) {
                    @chmod($htmlFile, 0644);
                } else {
                    @unlink($tmpHtml);
                }
            }
        }
    }
}

// След връщане тарифите се вписват и в статичния HTML (data-tariff),
// за да не остане страницата със старите цени без JS.
if (is_file($calcFile)) {
    $tariffs = json_decode((string) file_get_contents($calcFile), true);
    $htmlFile = __DIR__ . '/../index.html';
    if (is_array($tariffs) && is_file($htmlFile) && is_writable($htmlFile)) {
        $html = file_get_contents($htmlFile);
        if ($html !== false) {
            $orig = $html;
            foreach ($tariffs as $key => $value) {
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
            if ($html !== $orig) {
                $tmpHtml = $htmlFile . '.tmp.' . bin2hex(random_bytes(4));
                if (file_put_contents($tmpHtml, $html, LOCK_EX) !== false && rename($tmpHtml, $htmlFile)) {
                    @chmod($htmlFile, 0644);
                } else {
                    @unlink($tmpHtml);
                }
            }
        }
    }
}

// Цените/телефонът се връщат заедно със съдържанието: възстановените
// полета са източникът, prices.json се презаписва от тях (текущият се
// пази като резервно копие), после същото разпространение като при
// запис обновява схемата, amp.html и llms файловете.
$propagated = [];
$newShared = [];
$restoredContent = is_file($file)
    ? json_decode((string) file_get_contents($file), true) : null;
foreach (($restoredContent['fields'] ?? []) as $k => $v) {
    if (($k === 'phone' || strpos($k, 'price_') === 0) && is_string($v)
            && mover_price_error((string) $k, $v) === '') {
        $newShared[$k] = $v;
    }
}
if ($newShared && $page !== 'prices') {
    if (is_file($pricesFile)) {
        copy($pricesFile, $pricesFile . '.bak.' . mover_backup_suffix());
        $backups = glob($pricesFile . '.bak.*') ?: [];
        sort($backups, SORT_STRING);
        while (count($backups) > 10) @unlink(array_shift($backups));
    }
    $merged = array_merge($oldShared, $newShared);
    $tmpPrices = $pricesFile . '.tmp.' . bin2hex(random_bytes(4));
    $pricesJson = json_encode(['fields' => $merged],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (file_put_contents($tmpPrices, $pricesJson, LOCK_EX) !== false) {
        rename($tmpPrices, $pricesFile);
        @chmod($pricesFile, 0644);
    } else {
        @unlink($tmpPrices);
    }
    // Минимумът от възстановения bandMins влиза само в
    // разпространението (бележки, опции, схема, llms опашка);
    // полето, клетката и prices.json пазят оригиналния формат.
    $restoredBandMins = is_array($restoredContent['bandMins'] ?? null)
        ? $restoredContent['bandMins'] : [];
    $propagated = mover_propagate_shared(
        mover_effective_shared($oldShared, $currentBandMins),
        mover_effective_shared($merged, $restoredBandMins));
} elseif ($page === 'prices' && $newShared) {
    $propagated = mover_propagate_shared($oldShared, array_merge($oldShared, $newShared));
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);

echo json_encode(['ok' => true, 'propagated' => $propagated]);
