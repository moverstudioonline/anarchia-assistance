<?php
// Mover Admin — общи функции за save.php и restore.php:
// чистене на HTML, рендер на секции, ЧЗВ схема и разпространение
// на цени/телефон към схемата, amp.html и llms файловете.
// Една реализация за запис и връщане, за да не се разминават.

function mover_backup_suffix() {
    // Време + микросекунди + случайна част: два записа в една и съща
    // секунда не си презаписват резервното копие.
    $now = microtime(true);
    return sprintf('%d-%06d-%s', (int) $now,
        (int) (($now - (int) $now) * 1000000), bin2hex(random_bytes(2)));
}

// Сървърно чистене на HTML от редактора — същите правила като
// moverSanitizeHtml в JS, но тук са задължителни: заявката може
// да дойде и без браузър. Разрешени тагове без атрибути, освен
// безопасен href на линк. Опасните тагове се махат с текста им,
// останалите непознати се заменят с текста си.
function mover_sanitize_html($html) {
    $allowed = ['p', 'br', 'strong', 'b', 'em', 'i', 'span', 'ul', 'ol', 'li', 'a'];
    $dangerous = ['script', 'style', 'iframe', 'object', 'embed', 'form',
        'input', 'button', 'textarea', 'select', 'link', 'meta', 'title',
        'svg', 'math', 'video', 'audio', 'source', 'img'];
    $html = (string) $html;
    foreach ($dangerous as $tag) {
        $html = preg_replace('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '\s*>/is', '', $html);
        $html = preg_replace('/<' . $tag . '\b[^>]*\/?>/is', '', $html);
    }
    $html = preg_replace('/<!--.*?-->/s', '', $html);
    return preg_replace_callback('/<\/?([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>/', function ($m) use ($allowed) {
        $tag = strtolower($m[1]);
        if (!in_array($tag, $allowed, true)) return '';
        if ($m[0][1] === '/') return '</' . $tag . '>';
        if ($tag === 'br') return '<br>';
        if ($tag === 'a' && preg_match('/href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $m[2], $href)) {
            $url = trim(html_entity_decode($href[1] !== '' ? $href[1] : ($href[2] ?? ($href[3] ?? '')), ENT_QUOTES, 'UTF-8'));
            if (preg_match('/^(https?:|tel:|mailto:|#|\/)/i', $url)) {
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
            }
        }
        return '<' . $tag . '>';
    }, $html);
}

function mover_safe_image_src($src) {
    $v = trim((string) $src);
    return preg_match('/^(https?:\/\/|data:image\/|\/|\.\/|assets\/|images\/|[a-z0-9_-]+\/)/i', $v) ? $v : '';
}

function mover_esc($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
// Footer текстът се пази в JSON с обикновени нови редове (\n), а в
// HTML се пише с <br>. Никога през textContent/esc без превръщане —
// иначе редовете се сливат („помощУдостоверение“).
function mover_normalize_footer_text($s) {
    $s = (string) $s;
    $s = preg_replace('/<br\s*\/?>/i', "\n", $s);
    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $lines = array_map('trim', explode("\n", $s));
    return trim(implode("\n", $lines), "\n");
}
function mover_footer_html($s) {
    return str_replace("\n", '<br>', mover_esc(mover_normalize_footer_text($s)));
}
// Първият <p> във <footer> от статичния HTML, като текст с \n редове.
// Ползва се, когато JSON/заявката още нямат footer поле (стар сайт),
// за да не се губи долният текст при първия запис.
function mover_footer_text_from_html($html) {
    if (!preg_match('/<footer\b[^>]*>.*?<p[^>]*>(.*?)<\/p>/s', (string) $html, $m)) return '';
    return mover_normalize_footer_text($m[1]);
}
function mover_section_html($s) {
    $type = $s['type'];
    $title = mover_esc($s['title'] ?? '');
    $content = mover_sanitize_html($s['content'] ?? ''); // сървърно чистене, не вярваме на браузъра
    $out = '<section class="mover-section" data-type="' . mover_esc($type) . '">';
    if ($title !== '' && $type !== 'divider') $out .= '<h2>' . $title . '</h2>';
    if ($type === 'text') {
        $out .= '<div class="content-container">' . $content . '</div>';
    } elseif ($type === 'image') {
        if (!empty($s['image'])) $out .= '<img src="' . mover_esc(mover_safe_image_src($s['image'])) . '" alt="' . $title . '" loading="lazy">';
    } elseif ($type === 'image-text') {
        if (!empty($s['image'])) $out .= '<img src="' . mover_esc(mover_safe_image_src($s['image'])) . '" alt="' . $title . '" loading="lazy">';
        $out .= '<div class="content-container">' . $content . '</div>';
    } elseif ($type === 'gallery') {
        $out .= '<div class="gallery-grid">';
        foreach (($s['images'] ?? []) as $img) {
            $out .= '<img src="' . mover_esc(mover_safe_image_src($img)) . '" alt="' . $title . '" loading="lazy">';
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
// Имена на услугите за llms редовете — свободни варианти, не точна
// котва: редът може да е пренаписан („За кола до 2000 кг взимаме
// 1,50 евро на километър“), стига услугата да се разпознава по име.
// По-конкретните варианти са първи; при застъпване печели по-дългото
// и по-конкретно съвпадение (обърнато от канавка срещу канавка).
function mover_llms_service_patterns() {
    return [
        'price_p2000' => ['до\s*2000\s*кг', '2000\s*кг'],
        'price_p2500' => ['до\s*2500\s*кг', '2500\s*кг'],
        'price_p3000' => ['до\s*3000\s*кг', '3000\s*кг'],
        'price_pover' => ['над\s*3000\s*кг'],
        'price_flipditch' => ['(?:вадене\s+на\s+)?обърнат\w*[^;,]{0,40}?канавк\w*(?:\s*/\s*дере)?',
            'обърнат\w*[^;,]{0,20}?дере\w*'],
        'price_fliproad' => ['(?:вадене\s+на\s+)?обърнат\w*[^;,]{0,40}?асфалт\w*'],
        'price_ditch' => ['вадене\s+от\s+канавк\w*(?:\s*/\s*дере)?',
            'канавк\w*(?:\s*/\s*дере)?'],
        'price_load' => ['товаро[-\s]?разтоварн\w*(?:\s+дейности)?', 'разтоварване\w*'],
        'price_crane2' => ['кран\w*[^;,]{0,30}?до\s*2\s*т(?:она)?\b', 'до\s*2\s*т(?:она)?\b'],
        'price_craneover' => ['кран\w*[^;,]{0,30}?над\s*2\s*т(?:она)?\b', 'над\s*2\s*т(?:она)?\b'],
        'price_hook' => ['липсващ\w*\s+кука\w*', 'кука\w*'],
        'price_dollies' => ['помощн\w*\s+количк\w*', 'количк\w*'],
        'price_jump' => ['подаване\s+на\s+ток\w*', 'стартиране\s+на\s+кола\w*', '\bток\b'],
        'price_fuel' => ['доставка\s+на\s+гориво\w*', 'гориво\w*'],
        'price_tire' => ['смяна\s+на\s+гума\w*', 'гума\w*'],
        'price_night' => ['нощн\w*\s+тариф\w*', 'нощем', 'през\s+нощта', 'нощ\w*'],
        'price_delay' => ['забавяне\w*', 'закъснение\w*', 'престой\w*'],
    ];
}
// Ценов израз в свободен текст: „1,50 €/км“, „€1.50 per km“,
// „150 евро“, „от 100 €“, „30 € + 1,50 €/км“, „+30%“, „30 процента“.
// Връща [начало, край] в байтове спрямо подадения текст или null.
// Голо число след разделител („Кука — 20“) се приема само ако няма
// израз с валута/процент и числото не е тегло, време или разстояние.
function mover_llms_price_span($text) {
    $amount = '\d+(?:[.,]\d+)?';
    $unit = '(?:\s*/\s*(?:км|km|бр\.?|час\w*)'
        . '|\s+(?:на|за|per)\s+(?:километър\w*|км|km|брой|час\w*))?';
    $component = '(?:(?:€|EUR|евро)\s*' . $amount . $unit
        . '|' . $amount . '\s*(?:€|EUR|евро)' . $unit
        . '|[+-]?' . $amount . '\s*(?:%|процент\w*)'
        . '|' . $amount . '\s*/\s*(?:км|km))';
    $price = '(?:(?:цената\s+на\s+горивото|горивото\s+по\s+цена)\s*(?:\+|плюс)\s*' . $component
        . '|(?:от\s+)?' . $component . '(?:\s*(?:\+|плюс)\s*' . $component . ')*)';
    // Опашката „, минимум 70 €“ при лентите не е част от полето в
    // prices.json: пази се, освен ако новата стойност носи свой минимум.
    if (preg_match('~' . $price . '(\s*,\s*(?:минимум|мин\.?)\s*' . $component
            . '|\s+(?:минимум|мин\.?)\s*' . $component . ')?~iu',
            $text, $m, PREG_OFFSET_CAPTURE)) {
        $start = $m[0][1];
        $end = $start + strlen($m[0][0]);
        $minTail = ($m[1][0] ?? '') !== '' ? [$m[1][1], $m[1][1] + strlen($m[1][0])] : null;
        return [$start, $end, $minTail];
    }
    if (preg_match_all('~(?<![\d.,/×x])(\d+(?:[.,]\d+)?)'
            . '(?!\s*(?:кг|т(?:она)?\b|км|km|час\w*|:|/|%|€|EUR|евро|×))~iu',
            $text, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[1] as [$num, $pos]) {
            $before = substr($text, 0, $pos);
            if (preg_match('/(?:до|над|от|минимум|мин\.?)\s*$/iu', $before)) continue;
            if (!preg_match('/[:—–\-=]\s*$/u', $before) && trim($before) !== '') continue;
            return [$pos, $pos + strlen($num), null];
        }
    }
    return null;
}
function mover_sync_llms($text, $changed, $oldShared = []) {
    // Цената се прегенерира от полето в prices.json по име на услугата,
    // не по точна котва + стара стойност: пренаписан ред или вече
    // разминала се стара цена пак се обновяват. Всеки сегмент от реда
    // принадлежи на най-конкретно разпознатата услуга в него, затова
    // еднаквите цени на различни услуги не се развалят взаимно.
    $patterns = mover_llms_service_patterns();
    $knownKeys = [];
    foreach (array_merge(array_keys($oldShared), array_keys($changed)) as $key) {
        if (isset($patterns[$key])) $knownKeys[$key] = true;
    }
    $keyOrder = array_flip(array_keys($patterns));
    $lines = explode("\n", $text);
    foreach ($lines as &$line) {
        // Редове с формула (примери за сметка) се преизчисляват по-долу,
        // не се пипат като ценови редове.
        if (strpos($line, '×') !== false) continue;
        if (preg_match('~€\s*\+\s*[\d.,]+\s*€\s*=~u', $line)) continue;
        $candidates = [];
        foreach (array_keys($knownKeys) as $key) {
            foreach ($patterns[$key] as $idx => $pattern) {
                if (!preg_match_all('~' . $pattern . '~iu', $line, $ms, PREG_OFFSET_CAPTURE)) continue;
                foreach ($ms[0] as [$match, $pos]) {
                    $candidates[] = [
                        'key' => $key, 'start' => $pos, 'end' => $pos + strlen($match),
                        'score' => (count($patterns[$key]) - $idx) * 1000 + strlen($match)
                            + (count($patterns) - $keyOrder[$key]),
                    ];
                }
            }
        }
        if (!$candidates) continue;
        usort($candidates, function ($a, $b) {
            return $b['score'] <=> $a['score'] ?: $a['start'] <=> $b['start'];
        });
        $accepted = [];
        foreach ($candidates as $cand) {
            foreach ($accepted as $acc) {
                if ($cand['start'] < $acc['end'] && $acc['start'] < $cand['end']) continue 2;
            }
            $accepted[] = $cand;
        }
        usort($accepted, function ($a, $b) { return $a['start'] <=> $b['start']; });
        $edits = [];
        foreach ($accepted as $i => $match) {
            $key = $match['key'];
            if (!isset($changed[$key])) continue;
            $newVal = $changed[$key][1];
            // Цената обикновено е след името, до следващата друга услуга
            // или до края на сегмента (;). Същата услуга, спомената пак,
            // не реже региона — цената може да е след второто споменаване.
            $regionEnd = strlen($line);
            for ($j = $i + 1; $j < count($accepted); $j++) {
                if ($accepted[$j]['key'] !== $key) { $regionEnd = $accepted[$j]['start']; break; }
            }
            $semi = strpos($line, ';', $match['end']);
            if ($semi !== false && $semi < $regionEnd) $regionEnd = $semi;
            $span = mover_llms_price_span(substr($line, $match['end'], $regionEnd - $match['end']));
            if ($span !== null) {
                $span = [$span[0] + $match['end'], $span[1] + $match['end'],
                    $span[2] === null ? null
                        : [$span[2][0] + $match['end'], $span[2][1] + $match['end']]];
            } else {
                // Цена преди името („От 100 € започва ваденето от канавка“):
                // последният ценови израз в сегмента преди името.
                $segStart = 0;
                $prevSemi = strrpos(substr($line, 0, $match['start']), ';');
                if ($prevSemi !== false) $segStart = $prevSemi + 1;
                for ($j = $i - 1; $j >= 0; $j--) {
                    if ($accepted[$j]['key'] !== $key) {
                        $segStart = max($segStart, $accepted[$j]['end']);
                        break;
                    }
                }
                $before = substr($line, $segStart, $match['start'] - $segStart);
                $offset = 0;
                while (($found = mover_llms_price_span(substr($before, $offset))) !== null) {
                    $span = [$found[0] + $segStart + $offset, $found[1] + $segStart + $offset,
                        $found[2] === null ? null
                            : [$found[2][0] + $segStart + $offset, $found[2][1] + $segStart + $offset]];
                    $offset = $found[1] + $offset;
                    if ($offset >= strlen($before)) break;
                }
            }
            if ($span === null) continue;
            [$start, $end, $minTail] = $span;
            // Минимумът в опашката се пази, ако новата стойност няма свой.
            if ($minTail !== null && !preg_match('/(?:минимум|мин\.?)/iu', $newVal)) {
                $end = $minTail[0];
            }
            foreach ($edits as $edit) {
                if ($start < $edit[1] && $edit[0] < $end) continue 2;
            }
            // „От 90 евро започва…“ в началото на изречение пази главната буква.
            if (preg_match('/^\p{Lu}/u', substr($line, $start, $end - $start))) {
                $newVal = mb_strtoupper(mb_substr($newVal, 0, 1, 'UTF-8'), 'UTF-8')
                    . mb_substr($newVal, 1, null, 'UTF-8');
            }
            $edits[] = [$start, $end, $newVal];
        }
        usort($edits, function ($a, $b) { return $b[0] <=> $a[0]; });
        foreach ($edits as [$start, $end, $newVal]) {
            $line = substr_replace($line, $newVal, $start, $end - $start);
        }
    }
    unset($line);
    $text = implode("\n", $lines);
    if (isset($changed['phone'])) {
        [$oldPhone, $newPhone] = $changed['phone'];
        $text = str_replace(
            [mover_phone_intl_spaced($oldPhone), mover_phone_intl($oldPhone), $oldPhone],
            [mover_phone_intl_spaced($newPhone), mover_phone_intl($newPhone), $newPhone],
            $text);
    }
    // Примерите за сметка следват ставката до 2000 кг, каквато и да е
    // била написаната в примера стара ставка.
    if (isset($changed['price_p2000'])) {
        $newNums = mover_numbers($changed['price_p2000'][1]);
        if ($newNums) {
            $newRate = number_format($newNums[0], 2, ',', '');
            $text = preg_replace_callback(
                '/(\d+)\s*×\s*2\s*×\s*[\d.,]+\s*=\s*[\d.,]+/',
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


// ---------- Сървърна валидация на цени ----------
// Същите правила като moverPriceError в JS, но тук са задължителни:
// под 0,50 €/км, тавани, точна форма на смесените полета, без лева/
// стотинки/долари, без двусмислено „1.500“. Връща '' при валидна цена.
function mover_price_numbers($text) {
    $out = [];
    $v = (string) $text;
    if (!preg_match_all('/-?(?:\d+(?:[.,]\d+)?|[.,]\d+)/', $v, $ms, PREG_OFFSET_CAPTURE)) return $out;
    foreach ($ms[0] as [$token, $pos]) {
        $before = substr($v, max(0, $pos - 12), min(12, $pos));
        $after = substr($v, $pos + strlen($token), 14);
        $kind = 'fixed';
        if (preg_match('/мин\.?\s*$/iu', $before) || preg_match('/^\s*€?\s*(?:мин|min)\.?/iu', $after)) $kind = 'min';
        elseif (preg_match('/^\s*€?\s*\/(км|km)/iu', $after)) $kind = 'perKm';
        elseif (preg_match('/^\s*%/', $after) || preg_match('/%\s*$/', $before)
            || preg_match('/^\s*процент/iu', $after)) $kind = 'percent';
        $out[] = ['value' => (float) str_replace(',', '.', $token), 'kind' => $kind];
    }
    return $out;
}
function mover_price_error($key, $value) {
    if (!preg_match('/^price_[a-z0-9_]+$/', $key)) return '';
    $v = trim((string) $value);
    if ($v === '') return 'empty';
    if (preg_match('/(лв\.?|BGN|лев)/iu', $v)) return 'currency';
    if (preg_match('/(стотинк|ст\.)/iu', $v)) return 'stotinki';
    if (preg_match('/(\$|USD|долар)/iu', $v)) return 'currency';
    if (preg_match('/\d\.\d{3}(?!\d)/', $v) || preg_match('/(?:^|[^\d])[.,]\d{3}(?!\d)/', $v)) return 'ambiguous';
    if (preg_match('/\d\s+\d/u', $v)) return 'space';
    if (preg_match('/\d[.,]\d+[.,]/', $v) || preg_match('/\d\s*[-–—]\s*\d/u', $v)) return 'format';
    $numbers = mover_price_numbers($v);
    $isBand = (bool) preg_match('/^(price_p2000|price_p2500|price_p3000|price_pover)$/', $key);
    $isMixed = (bool) preg_match('/^(price_jump|price_fuel|price_tire)$/', $key);
    $maxNumbers = ($isBand || $isMixed) ? 2 : 1;
    if (count($numbers) > $maxNumbers) return 'count';
    if (!$numbers) return 'no-number';
    $hasMin = (bool) preg_match('/(?:мин|min)\.?/iu', $v);
    $hasPerKm = (bool) preg_match('/\/\s*(?:км|km)/iu', $v);
    $hasPercent = (bool) preg_match('/%|процент/iu', $v);
    $hasEuro = (bool) preg_match('/€|\bEUR\b/iu', $v);
    if ($key === 'price_night' && ($hasEuro || $hasPerKm)) return 'unit';
    if ($key !== 'price_night' && $hasPercent) return 'unit';
    if (!$isBand && !$isMixed && $key !== 'price_night' && $hasPerKm) return 'unit';
    if ($isBand && $hasMin && count($numbers) === 1) return 'unit';
    if (!$isBand && $hasMin) return 'unit';
    if ($isBand && count($numbers) === 2 && !$hasMin) return 'format';
    if ($isMixed) {
        $expected = $key === 'price_fuel' ? 1 : 2;
        if (count($numbers) !== $expected) return 'format';
        if ($expected === 2 && $numbers[0]['kind'] === 'perKm') return 'format';
        // Втората (при гориво единствената) стойност е ставка на км,
        // дори да е написана голо — подът 0,50 важи за нея.
        $rateIdx = $expected - 1;
        if ($numbers[$rateIdx]['kind'] === 'fixed') $numbers[$rateIdx]['kind'] = 'perKm';
    }
    if ($isBand && $numbers[0]['kind'] === 'fixed') $numbers[0]['kind'] = 'perKm';
    if ($isBand && count($numbers) === 2 && $numbers[1]['kind'] === 'fixed') $numbers[1]['kind'] = 'min';
    if ($key === 'price_night' && $numbers[0]['kind'] === 'fixed') $numbers[0]['kind'] = 'percent';
    foreach ($numbers as $n) {
        if (!($n['value'] > 0)) return 'zero';
        if ($n['kind'] === 'perKm' && $n['value'] < 0.5) return 'floor';
        if ($n['kind'] === 'perKm' && $n['value'] > 20) return 'ceiling';
        if ($n['kind'] === 'min' && $n['value'] > 2000) return 'ceiling';
        if ($n['kind'] === 'percent' && $n['value'] > 200) return 'ceiling';
        if ($n['kind'] === 'fixed' && $n['value'] > 5000) return 'ceiling';
    }
    return '';
}
