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
    foreach (['index', 'calculator'] as $name) {
        $versions = [];
        foreach (glob($contentDir . '/' . $name . '.json.bak.*') ?: [] as $bak) {
            $ts = (int) substr($bak, strrpos($bak, '.') + 1);
            if ($ts > 0) $versions[] = $ts;
        }
        rsort($versions);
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

// Секциите се прегенерират в #mover-container със същата логика
// като при запис (save.php) — иначе върнатата версия оставя в
// статичния HTML секции, които в нея ги няма (или обратното).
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
        rename($tmp, $file . '.bak.' . time());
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
$file = $contentDir . '/' . $page . '.json';
$version = isset($_GET['version']) && preg_match('/^\d+$/', (string) $_GET['version'])
    ? (int) $_GET['version'] : null;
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
            foreach (($content['fields'] ?? []) as $key => $value) {
                if (!is_string($value)) continue;
                $html = preg_replace_callback(
                    '/(<([a-z0-9]+)[^>]*data-mover-field="' . preg_quote($key, '/') . '"[^>]*>).*?(<\/\2>)/s',
                    function ($m) use ($value) { return $m[1] . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . $m[3]; },
                    $html, 1);
            }
            $html = mover_sync_faq_schema($html, $content['fields'] ?? []);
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

echo json_encode(['ok' => true]);
