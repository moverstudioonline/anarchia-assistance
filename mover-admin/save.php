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
        if (!in_array($k, ['fields', 'hero', 'sections', 'footer'], true)) return false;
    }
    if (isset($input['fields'])) {
        if (!is_array($input['fields']) || count($input['fields']) > 200) return false;
        foreach ($input['fields'] as $k => $v) {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', (string) $k)) return false;
            if (!mover_str($v, 2000)) return false;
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

// Резервно копие преди презапис; пазят се последните 10.
if (is_file($file)) {
    copy($file, $file . '.bak.' . time());
    $backups = glob($file . '.bak.*') ?: [];
    sort($backups);
    while (count($backups) > 10) {
        @unlink(array_shift($backups));
    }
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
function mover_esc($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function mover_section_html($s) {
    $type = $s['type'];
    $title = mover_esc($s['title'] ?? '');
    $content = $s['content'] ?? ''; // HTML от редактора, както в JS рендера
    $out = '<section class="mover-section" data-type="' . mover_esc($type) . '">';
    if ($title !== '' && $type !== 'divider') $out .= '<h2>' . $title . '</h2>';
    if ($type === 'text') {
        $out .= '<div class="content-container">' . $content . '</div>';
    } elseif ($type === 'image') {
        if (!empty($s['image'])) $out .= '<img src="' . mover_esc($s['image']) . '" alt="' . $title . '" loading="lazy">';
    } elseif ($type === 'image-text') {
        if (!empty($s['image'])) $out .= '<img src="' . mover_esc($s['image']) . '" alt="' . $title . '" loading="lazy">';
        $out .= '<div class="content-container">' . $content . '</div>';
    } elseif ($type === 'gallery') {
        $out .= '<div class="gallery-grid">';
        foreach (($s['images'] ?? []) as $img) {
            $out .= '<img src="' . mover_esc($img) . '" alt="' . $title . '" loading="lazy">';
        }
        $out .= '</div>';
    } elseif ($type === 'services' || $type === 'reviews') {
        $out .= '<div class="mover-items">';
        foreach (($s['items'] ?? []) as $item) {
            $out .= '<div class="mover-item">';
            if ($type === 'services') {
                $out .= '<div class="mover-item-title">' . mover_esc($item['title'] ?? '') . '</div>';
                if (!empty($item['price'])) $out .= '<div class="mover-item-price">' . mover_esc($item['price']) . '</div>';
                if (!empty($item['text'])) $out .= '<div class="mover-item-text">' . mover_esc($item['text']) . '</div>';
            } else {
                $out .= '<blockquote class="mover-item-text">' . mover_esc($item['text'] ?? '') . '</blockquote>';
                if (!empty($item['author'])) $out .= '<div class="mover-item-author">' . mover_esc($item['author']) . '</div>';
            }
            $out .= '</div>';
        }
        $out .= '</div>';
    } elseif ($type === 'cta') {
        $out .= '<div class="content-container">' . $content . '</div>';
        $btn = $s['button'] ?? [];
        $href = $btn['href'] ?? '#';
        if (!preg_match('/^(https?:\/\/|tel:|mailto:|\/|#)/', $href)) $href = '#';
        $out .= '<a href="' . mover_esc($href) . '" class="cta-button">' . mover_esc($btn['text'] ?? 'Обадете се') . '</a>';
    } elseif ($type === 'divider') {
        $out .= '<hr>';
    }
    return $out . '</section>';
}

// ЧЗВ схемата (FAQPage JSON-LD) се прегенерира от същите полета,
// които клиентът редактира видимо — схема и текст никога не се разминават.
function mover_sync_faq_schema($html, $fields) {
    $pairs = [];
    foreach (($fields ?? []) as $key => $value) {
        if (preg_match('/^faq(\d+)Q$/', $key, $m)) $pairs[(int)$m[1]]['q'] = $value;
        if (preg_match('/^faq(\d+)A$/', $key, $m)) $pairs[(int)$m[1]]['a'] = $value;
    }
    if (!$pairs) return $html;
    ksort($pairs);
    $entities = [];
    foreach ($pairs as $pair) {
        if (empty($pair['q']) || empty($pair['a'])) continue;
        $entities[] = ['@type' => 'Question', 'name' => $pair['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $pair['a']]];
    }
    if (!$entities) return $html;
    $schema = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
    // Езикът на старата ЧЗВ схема се пази при прегенериране.
    if (preg_match('/<script[^>]*application\/ld\+json[^>]*>(?:(?!<\/script>).)*"FAQPage"(?:(?!<\/script>).)*?"inLanguage"\s*:\s*"([a-zA-Z-]+)"/s', $html, $lang)) {
        $schema = ['@context' => 'https://schema.org', '@type' => 'FAQPage',
            'inLanguage' => $lang[1], 'mainEntity' => $entities];
    }
    $block = '<script type="application/ld+json" data-mover-faq-schema>' . "\n"
        . json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n</script>";
    if (strpos($html, 'data-mover-faq-schema') !== false) {
        return preg_replace_callback('/<script[^>]*data-mover-faq-schema[^>]*>.*?<\/script>/s', function () use ($block) { return $block; }, $html, 1);
    }
    // Стара схема без маркер: заменяме само ако е FAQPage.
    if (preg_match('/<script[^>]*application\/ld\+json[^>]*>(?:(?!<\/script>).)*"FAQPage"(?:(?!<\/script>).)*<\/script>/s', $html)) {
        return preg_replace_callback('/<script[^>]*application\/ld\+json[^>]*>(?:(?!<\/script>).)*"FAQPage"(?:(?!<\/script>).)*<\/script>/s', function () use ($block) { return $block; }, $html, 1);
    }
    return str_replace('</head>', $block . "\n</head>", $html);
}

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

    // Hero (заглавие/подзаглавие по id) — текстът е HTML от настройката.
    if (!empty($input['hero']['title'])) {
        $html = preg_replace('/(<h1[^>]*id="hero-title"[^>]*>).*?(<\/h1>)/s',
            '$1' . $input['hero']['title'] . '$2', $html, 1);
    }
    if (!empty($input['hero']['subtitle'])) {
        $html = preg_replace('/(<p[^>]*id="hero-subtitle"[^>]*>).*?(<\/p>)/s',
            '$1' . $input['hero']['subtitle'] . '$2', $html, 1);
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
    // Footer: първият <p> във <footer>.
    if (!empty($input['footer']['text'])) {
        $html = preg_replace_callback('/(<footer\b[^>]*>.*?<p[^>]*>).*?(<\/p>)/s',
            function ($m) use ($input) { return $m[1] . mover_esc($input['footer']['text']) . $m[2]; },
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


// ---------- Разпространение на цени/телефон ----------
// Споделените полета (phone, price_*) живеят в content/prices.json и се
// показват на страниците през JS, но LocalBusiness схемата, amp.html и
// llms файловете са статични копия. При запис сравняваме старите и
// новите стойности и обновяваме само тези копия — контекстно, защото
// една и съща цена може да стои на няколко услуги (2,00 €/км два пъти,
// „от 100 €“ три пъти): глобална замяна стара→нова би развалила другите.
function mover_numbers($s) {
    preg_match_all('/\d+(?:[.,]\d+)?/', (string) $s, $m);
    return array_map(function ($n) { return (float) str_replace(',', '.', $n); }, $m[0]);
}
function mover_format_like($oldNum, $value) {
    $sep = strpos($oldNum, '.') !== false ? '.' : (strpos($oldNum, ',') !== false ? ',' : '');
    $dec = $sep === '' ? 0 : strlen(substr(strrchr($oldNum, $sep), 1));
    return number_format($value, $dec, $sep === '' ? '.' : $sep, '');
}
// Заменя първите count числа в текста с новите стойности, като пази
// формата на всяко старо число (1,50 / 1.50 / 100) — така работи и за
// преведените схеми (€1.50/km, from €100).
function mover_replace_numbers($text, $newValues) {
    $i = 0;
    return preg_replace_callback('/\d+(?:[.,]\d+)?/', function ($m) use (&$i, $newValues) {
        if ($i >= count($newValues)) return $m[0];
        return mover_format_like($m[0], $newValues[$i++]);
    }, $text);
}
function mover_phone_intl($phone) {
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if (strpos(trim((string) $phone), '+') === 0) return '+' . $digits;
    if (strpos($digits, '359') === 0) return '+' . $digits;
    if (strpos($digits, '0') === 0) return '+359' . substr($digits, 1);
    return '+' . $digits;
}
function mover_phone_intl_spaced($phone) {
    // „0882 59 51 35“ -> „+359 882 59 51 35“ (групирането се пази).
    $phone = trim((string) $phone);
    if (strpos($phone, '+') === 0) return $phone;
    if (preg_match('/^0(\S.*)$/', $phone, $m)) return '+359 ' . $m[1];
    return mover_phone_intl($phone);
}
function mover_write_file_atomic($file, $content) {
    if (!is_file($file) || !is_writable($file)) return false;
    if (file_get_contents($file) === $content) return true;
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    @chmod($file, 0644);
    return true;
}
// Обновява един LocalBusiness възел в декодирана JSON-LD структура.
function mover_sync_business_node(&$node, $changed, $priceKeys, $oldShared) {
    if (!is_array($node)) return;
    $type = $node['@type'] ?? '';
    if ($type === 'LocalBusiness' || (is_string($type) && substr($type, -8) === 'Business')) {
        if (isset($changed['phone'])) {
            if (isset($node['telephone'])) $node['telephone'] = mover_phone_intl($changed['phone'][1]);
            if (isset($node['description']) && is_string($node['description'])) {
                $node['description'] = str_replace($changed['phone'][0], $changed['phone'][1], $node['description']);
            }
        }
        $items = &$node['hasOfferCatalog']['itemListElement'];
        if (!isset($items)) $items = null;
        // Каталогът е в същия ред като price_* полетата; ако бройките не
        // съвпадат, не гадаем коя оферта на кое поле отговаря.
        if (is_array($items) && count($items) === count($priceKeys)) {
            foreach ($items as $idx => &$offer) {
                $key = $priceKeys[$idx];
                if (!isset($changed[$key]) || !is_array($offer)) continue;
                [$oldVal, $newVal] = $changed[$key];
                $spec = &$offer['priceSpecification'];
                if (!is_array($spec)) continue;
                $oldNums = mover_numbers($oldVal);
                $newNums = mover_numbers($newVal);
                if (!$oldNums || count($oldNums) !== count($newNums)) continue;
                if (isset($spec['description']) && is_string($spec['description'])) {
                    // Предпазна проверка: числата в описанието трябва да
                    // започват със старите числа на полето, иначе описанието
                    // не е това, което мислим, и не го пипаме.
                    $descNums = mover_numbers($spec['description']);
                    $match = count($descNums) >= count($oldNums);
                    for ($i = 0; $match && $i < count($oldNums); $i++) {
                        if (abs($descNums[$i] - $oldNums[$i]) > 0.001) $match = false;
                    }
                    if (!$match) continue;
                    $spec['description'] = mover_replace_numbers($spec['description'], $newNums);
                }
                $isBand = in_array($key, ['price_p2000', 'price_p2500', 'price_p3000', 'price_pover'], true);
                $first = $newNums[0];
                $firstOut = $isBand ? (float) $first
                    : (floor($first) == $first ? (int) $first : (float) $first);
                if (isset($spec['price'])) $spec['price'] = $firstOut;
                if (isset($offer['price'])) $offer['price'] = $firstOut;
                if (isset($spec['minPrice'])) {
                    if ($isBand) {
                        // Минимумът на лентата се сменя само ако е част от
                        // полето („1,50 €/км, мин. 70 €“ — второто число).
                        if (count($newNums) >= 2) {
                            $spec['minPrice'] = floor($newNums[1]) == $newNums[1]
                                ? (int) $newNums[1] : (float) $newNums[1];
                        }
                    } elseif (!in_array($key, ['price_fuel', 'price_night'], true)) {
                        $spec['minPrice'] = $firstOut;
                    }
                }
                unset($spec);
            }
            unset($offer);
            unset($items);
        }
    }
    foreach ($node as &$child) {
        if (is_array($child)) mover_sync_business_node($child, $changed, $priceKeys, $oldShared);
    }
    unset($child);
}
function mover_sync_html_schema($html, $changed, $priceKeys, $oldShared) {
    return preg_replace_callback(
        '/(<script[^>]*application\/ld\+json[^>]*>)(.*?)(<\/script>)/s',
        function ($m) use ($changed, $priceKeys, $oldShared) {
            if (strpos($m[2], 'LocalBusiness') === false && strpos($m[2], 'Business') === false) return $m[0];
            $data = json_decode(trim($m[2]), true);
            if (!is_array($data)) return $m[0];
            $before = $data;
            mover_sync_business_node($data, $changed, $priceKeys, $oldShared);
            if ($data === $before) return $m[0];
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            return $json === false ? $m[0] : $m[1] . $json . $m[3];
        }, $html);
}
function mover_sync_amp($html, $changed, $priceKeys) {
    // Ценовите клетки в таблицата са в реда на price_* полетата;
    // сменяме само клетка, чийто текст е точно старата стойност.
    $idx = 0;
    $html = preg_replace_callback('/(<td class="price">)(.*?)(<\/td>)/s',
        function ($m) use (&$idx, $changed, $priceKeys) {
            $key = $priceKeys[$idx++] ?? null;
            if ($key === null || !isset($changed[$key])) return $m[0];
            if (trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8')) !== $changed[$key][0]) return $m[0];
            return $m[1] . mover_esc($changed[$key][1]) . $m[3];
        }, $html);
    if (isset($changed['phone'])) {
        [$oldPhone, $newPhone] = $changed['phone'];
        $html = str_replace(
            [mover_phone_intl_spaced($oldPhone), mover_phone_intl($oldPhone), $oldPhone],
            [mover_phone_intl_spaced($newPhone), mover_phone_intl($newPhone), $newPhone],
            $html);
    }
    return $html;
}
function mover_sync_llms($text, $changed, $oldShared = []) {
    // Котви: текстът непосредствено преди цената в llms редовете.
    // Сменяме само ако след котвата стои точно старата стойност.
    $anchors = [
        'price_p2000' => ['До 2000 кг: ', 'Репатриране МПС до 2000 кг: '],
        'price_p2500' => ['До 2500 кг: ', 'Репатриране МПС до 2500 кг: '],
        'price_p3000' => ['До 3000 кг: ', 'Репатриране МПС до 3000 кг: '],
        'price_pover' => ['Над 3000 кг: ', 'Репатриране МПС над 3000 кг: '],
        'price_ditch' => ['Вадене от канавка/дере: ', 'Вадене от канавка / дере: '],
        'price_flipditch' => ['обърнато МПС от канавка/дере: ', 'Вадене на обърнато МПС от канавка / дере: '],
        'price_fliproad' => ['обърнато МПС от асфалт: ', 'Обърнато МПС от асфалт: '],
        'price_load' => ['Товаро-разтоварни дейности след ПТП: ', 'Товаро-разтоварни дейности: '],
        'price_crane2' => ['до 2 т — ', 'Товарене с кран (паяк) до 2 т: '],
        'price_craneover' => ['над 2 т — ', 'Товарене с кран (паяк) над 2 т: '],
        'price_hook' => ['Липсваща кука: '],
        'price_dollies' => ['помощни колички: ', 'Помощни колички: '],
        'price_jump' => ['Подаване на ток: '],
        'price_fuel' => ['доставка на гориво: ', 'Доставка на гориво: '],
        'price_tire' => ['смяна на гума: ', 'Смяна на гума: '],
        'price_night' => ['Нощна тарифа 22:00–07:00: ', 'нощна тарифа '],
        'price_delay' => ['Забавяне: '],
    ];
    foreach ($changed as $key => [$oldVal, $newVal]) {
        foreach (($anchors[$key] ?? []) as $anchor) {
            $text = str_replace($anchor . $oldVal, $anchor . $newVal, $text);
        }
    }
    if (isset($changed['phone'])) {
        [$oldPhone, $newPhone] = $changed['phone'];
        $text = str_replace(
            [mover_phone_intl_spaced($oldPhone), mover_phone_intl($oldPhone), $oldPhone],
            [mover_phone_intl_spaced($newPhone), mover_phone_intl($newPhone), $newPhone],
            $text);
    }
    // Примерите за сметка следват ставката до 2000 кг.
    if (isset($changed['price_p2000'])) {
        $oldNums = mover_numbers($changed['price_p2000'][0]);
        $newNums = mover_numbers($changed['price_p2000'][1]);
        if ($oldNums && $newNums) {
            $oldRate = number_format($oldNums[0], 2, ',', '');
            $newRate = number_format($newNums[0], 2, ',', '');
            $text = preg_replace_callback(
                '/(\d+) × 2 × ' . preg_quote($oldRate, '/') . ' = [\d.,]+/',
                function ($m) use ($newNums, $newRate) {
                    $total = (int) $m[1] * 2 * $newNums[0];
                    $totalStr = floor($total) == $total ? (string) (int) $total
                        : number_format($total, 2, ',', '');
                    return $m[1] . ' × 2 × ' . $newRate . ' = ' . $totalStr;
                }, $text);
        }
    }

    // Примерът с канавката и нощният пример в llms-full следват цените.
    $cur = function ($key) use ($changed, $oldShared) {
        $v = $changed[$key][1] ?? ($oldShared[$key] ?? null);
        $nums = $v === null ? [] : mover_numbers($v);
        return $nums ? $nums[0] : null;
    };
    $fmtEur = function ($v) {
        return floor($v) == $v ? (string) (int) $v : number_format($v, 2, ',', '');
    };
    if (isset($changed['price_p2000']) || isset($changed['price_ditch'])) {
        $rate = $cur('price_p2000'); $ditch = $cur('price_ditch');
        if ($rate !== null && $ditch !== null) {
            $base = 30 * 2 * $rate;
            $text = preg_replace(
                '/(30 км до 2000 кг плюс вадене от канавка: )[\d.,]+ € \+ [\d.,]+ € = [\d.,]+ €/',
                '${1}' . $fmtEur($base) . ' € + ' . $fmtEur($ditch) . ' € = ' . $fmtEur($base + $ditch) . ' €',
                $text);
        }
    }
    if (isset($changed['price_p2000']) || isset($changed['price_ditch']) || isset($changed['price_night'])) {
        $rate = $cur('price_p2000'); $ditch = $cur('price_ditch'); $night = $cur('price_night');
        if ($rate !== null && $ditch !== null && $night !== null) {
            $base = 30 * 2 * $rate + $ditch;
            $mult = 1 + $night / 100;
            $text = preg_replace(
                '/(през нощта \(22:00–07:00\): )[\d.,]+ € × [\d.,]+ = [\d.,]+ €/',
                '${1}' . $fmtEur($base) . ' € × ' . number_format($mult, 2, ',', '')
                    . ' = ' . $fmtEur($base * $mult) . ' €',
                $text);
        }
    }
    return $text;
}
function mover_propagate_shared($oldShared, $newShared) {
    $changed = [];
    foreach ($newShared as $key => $newVal) {
        if (!isset($oldShared[$key]) || !is_string($oldShared[$key]) || !is_string($newVal)) continue;
        if ($oldShared[$key] !== $newVal) $changed[$key] = [$oldShared[$key], $newVal];
    }
    if (!$changed) return [];
    $priceKeys = [];
    foreach (array_keys($oldShared) as $key) {
        if (strpos($key, 'price_') === 0) $priceKeys[] = $key;
    }
    $root = __DIR__ . '/..';
    $updated = [];
    foreach (glob($root . '/*.html') ?: [] as $htmlFile) {
        $html = file_get_contents($htmlFile);
        if ($html === false) continue;
        $new = mover_sync_html_schema($html, $changed, $priceKeys, $oldShared);
        if (isset($changed['phone'])) {
            // Телефонът в meta/og описанията също е статичен.
            $new = preg_replace_callback('/<meta[^>]*>/', function ($m) use ($changed) {
                return str_replace($changed['phone'][0], $changed['phone'][1], $m[0]);
            }, $new);
        }
        if (basename($htmlFile) === 'amp.html') {
            $new = mover_sync_amp($new, $changed, $priceKeys);
        }
        if ($new !== $html && mover_write_file_atomic($htmlFile, $new)) {
            $updated[] = basename($htmlFile);
        }
    }
    foreach (['llms.txt', 'llms-full.txt'] as $name) {
        $file = $root . '/' . $name;
        if (!is_file($file)) continue;
        $text = file_get_contents($file);
        if ($text === false) continue;
        $new = mover_sync_llms($text, $changed, $oldShared);
        if ($new !== $text && mover_write_file_atomic($file, $new)) {
            $updated[] = $name;
        }
    }
    return $updated;
}

$prerender = mover_prerender($page, $input);

// Цени/телефон: статичните копия (схема, AMP, llms) следват записа.
$newShared = [];
foreach (($input['fields'] ?? []) as $k => $v) {
    if ($k === 'phone' || strpos($k, 'price_') === 0) $newShared[$k] = $v;
}
$propagated = $newShared ? mover_propagate_shared($oldShared, $newShared) : [];

flock($lockHandle, LOCK_UN);
fclose($lockHandle);

echo json_encode(['ok' => true, 'prerender' => $prerender, 'propagated' => $propagated]);
