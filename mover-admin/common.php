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
// Старо копие без footer поле: долният текст се допълва от статичния
// HTML, докато той още показва текста от времето на копието. Това се
// прави при запис (преди презапис на HTML) за текущия JSON и всички
// съществуващи копия, и при restore само за текущия JSON (той става
// резервно копие при размяната). Целта на restore НЕ се допълва от
// текущия HTML — там вече стои новият текст и връщането би го запазило.
function mover_seed_footer_in_file($jsonFile, $footerText) {
    if ($footerText === '' || !is_file($jsonFile)) return false;
    $data = json_decode((string) file_get_contents($jsonFile), true);
    if (!is_array($data)) return false;
    if (!empty($data['footer']['text']) && is_string($data['footer']['text'])
            && mover_normalize_footer_text($data['footer']['text']) !== '') return false;
    $data['footer'] = ['text' => $footerText];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json !== false && mover_write_file_atomic($jsonFile, $json);
}
function mover_seed_footer_backups($file, $htmlFile, $includeBackups = true) {
    if (!is_file($htmlFile)) return;
    $footerText = mover_footer_text_from_html((string) file_get_contents($htmlFile));
    if ($footerText === '') return;
    mover_seed_footer_in_file($file, $footerText);
    if ($includeBackups) {
        foreach (glob($file . '.bak.*') ?: [] as $bak) {
            mover_seed_footer_in_file($bak, $footerText);
        }
    }
}
// Минимумът на лентата („мин. 70 €“) живее само в бележката до цената,
// не в полето. Ако запис смени минимума, старото копие без минимум
// няма откъде да върне стария. Затова при запис (и за текущия JSON при
// restore, който става копие) минимумът от текущия HTML се пази
// ОТДЕЛНО в bandMins, не се долепва към полето: полето и клетката на
// страницата пазят оригиналния си формат („1,50 €/км“ без „, мин.“),
// а restore ползва bandMins само за разпространението към бележките,
// опциите, схемата и llms.
function mover_seed_band_mins_in_file($jsonFile, $mins, $html = '') {
    if (!$mins || !is_file($jsonFile)) return false;
    $data = json_decode((string) file_get_contents($jsonFile), true);
    if (!is_array($data) || !is_array($data['fields'] ?? null)) return false;
    if (!is_array($data['bandMins'] ?? null)) $data['bandMins'] = [];
    $changed = false;
    foreach ($mins as $key => $min) {
        $value = $data['fields'][$key] ?? null;
        if (!is_string($value)) continue;
        $numbers = mover_canonical_price_numbers($key, $value);
        if ($numbers === null) continue;
        if (count($numbers) === 2) {
            // Полето носи минимум. Ако клетката на страницата няма
            // „мин.“, този суфикс е долепен от старото допълване, не
            // от собственика — маха се от полето и отива в bandMins,
            // за да не се появи „, мин.“ в клетката след restore.
            $fieldMin = null;
            foreach ($numbers as $n) if ($n['kind'] === 'min') $fieldMin = $n['value'];
            $cellHasMin = true;
            if ($html !== '' && preg_match('/<([a-z0-9]+)[^>]*data-mover-field="'
                    . preg_quote($key, '/') . '"[^>]*>([^<]*)<\/\1>/', $html, $cm)) {
                $cellHasMin = (bool) preg_match('/(?:минимум|мин|min)\.?/iu', $cm[2]);
            }
            if (!$cellHasMin && preg_match('/^(.*?)[,\s·]*(?:минимум|мин\.?)\s*[\d.,]+\s*€\s*$/iu', $value, $sm)) {
                $data['fields'][$key] = trim($sm[1]);
                $changed = true;
            }
            if ($fieldMin !== null && ($data['bandMins'][$key] ?? null) !== $fieldMin) {
                $data['bandMins'][$key] = $fieldMin;
                $changed = true;
            }
            continue;
        }
        if (count($numbers) !== 1) continue;
        if (!isset($data['bandMins'][$key])) {
            $data['bandMins'][$key] = $min;
            $changed = true;
        }
    }
    if (!$changed) return false;
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json !== false && mover_write_file_atomic($jsonFile, $json);
}
// Стойности само за разпространение: лента без минимум в полето
// получава минимума от bandMins, за да се обновят бележките, опциите,
// схемата и llms опашката. Записаното поле/prices.json не се пипат.
function mover_effective_shared($shared, $bandMins) {
    if (!is_array($bandMins) || !$bandMins) return $shared;
    foreach ($bandMins as $key => $min) {
        if (!isset($shared[$key]) || !is_string($shared[$key]) || !is_numeric($min)) continue;
        $numbers = mover_canonical_price_numbers($key, $shared[$key]);
        if ($numbers === null || count($numbers) !== 1) continue;
        $minText = floor($min) == $min ? (string) (int) $min
            : number_format((float) $min, 2, ',', '');
        $shared[$key] = trim($shared[$key]) . ', мин. ' . $minText . ' €';
    }
    return $shared;
}
function mover_seed_band_mins($file, $htmlFile, $includeBackups = true) {
    if (!is_file($htmlFile)) return;
    $html = (string) file_get_contents($htmlFile);
    $mins = [];
    if (preg_match_all('/\bdata-price-min-key="(price_[a-z0-9_]+)"[^>]*>([^<]*)/', $html, $ms, PREG_SET_ORDER)) {
        foreach ($ms as $m) {
            if (isset($mins[$m[1]])) continue;
            $nums = mover_numbers($m[2]);
            // Бележката може да е комбинирана клетка (лендинг): тогава
            // минимумът е второто число, не ставката.
            if (count($nums) >= 2) $mins[$m[1]] = $nums[1];
            elseif (count($nums) === 1) $mins[$m[1]] = $nums[0];
        }
    }
    if (preg_match_all('/<option[^>]*\bdata-min="([\d.]+)"[^>]*\bdata-price-key="(price_[a-z0-9_]+)"/', $html, $ms, PREG_SET_ORDER)) {
        foreach ($ms as $m) if (!isset($mins[$m[2]])) $mins[$m[2]] = (float) $m[1];
    }
    if (!$mins) return;
    mover_seed_band_mins_in_file($file, $mins, $html);
    if ($includeBackups) {
        foreach (glob($file . '.bak.*') ?: [] as $bak) {
            mover_seed_band_mins_in_file($bak, $mins, $html);
        }
    }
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
    // Ценовите клетки в таблицата са в реда на price_* полетата, всяка
    // последвана от бележка („мин. 70 € · двупосочно“). Числата се
    // прегенерират от новата стойност, както видимите клетки, а
    // минимумът в бележката следва полето — не остава стар.
    $lang = 'bg';
    if (preg_match('/<html[^>]*\blang="([a-zA-Z-]+)"/', $html, $lm)) $lang = strtolower($lm[1]);
    $decimal = $lang === 'en' ? '.' : ',';
    $idx = 0;
    $html = preg_replace_callback(
        '/(<td class="price">)(.*?)(<\/td>)(\s*<td>)(.*?)(<\/td>)/s',
        function ($m) use (&$idx, $changed, $priceKeys, $decimal) {
            $key = $priceKeys[$idx++] ?? null;
            if ($key === null || !isset($changed[$key])) return $m[0];
            $numbers = mover_canonical_price_numbers($key, $changed[$key][1]);
            if ($numbers === null) return $m[0];
            $values = array_column($numbers, 'value');
            $inner = html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8');
            preg_match_all('/-?\d+(?:[.,]\d+)?/', $inner, $tokens);
            $nonMin = [];
            foreach ($numbers as $n) if ($n['kind'] !== 'min') $nonMin[] = $n['value'];
            if (count($tokens[0]) === count($nonMin) && count($values) !== count($tokens[0])) {
                $values = $nonMin;
            }
            $next = mover_replace_visible_numbers($inner, $values, $decimal);
            if ($next === null) {
                $next = mover_replace_visible_skip_min($inner, $nonMin, $decimal);
            }
            $price = $next === null ? $m[2] : mover_esc($next);
            $note = $m[5];
            foreach ($numbers as $n) {
                if ($n['kind'] !== 'min') continue;
                $noteText = html_entity_decode(strip_tags($note), ENT_QUOTES, 'UTF-8');
                $nextNote = mover_replace_visible_numbers($noteText, [$n['value']], $decimal);
                if ($nextNote !== null) $note = mover_esc($nextNote);
            }
            return $m[1] . $price . $m[3] . $m[4] . $note . $m[6];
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
            . '|\s+\(?\s*(?:минимум|мин\.?)\s*' . $component . '\s*\)?)?~iu',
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
            // Форматът на реда се пази: опашката „, минимум 70 €“ остава
            // със същите думи, сменя се само числото ѝ; ако редът няма
            // опашка, минимумът от полето не се долепва към реда.
            $newNumbers = mover_canonical_price_numbers($key, $newVal);
            $newMin = null;
            if ($newNumbers !== null) {
                foreach ($newNumbers as $n) if ($n['kind'] === 'min') $newMin = $n['value'];
            }
            if ($newMin !== null) {
                $ratePart = preg_replace('/[,\s·(]*(?:минимум|мин\.?)\s*[\d.,]+\s*(?:€|EUR|евро)?\s*\)?\s*$/iu', '', $newVal);
                $ratePart = preg_replace('/^\s*(?:минимум|мин\.?)\s*[\d.,]+\s*(?:€|EUR|евро)?\s*[,\s·]*/iu', '', (string) $ratePart);
                $newVal = trim((string) $ratePart);
                if ($minTail !== null) {
                    $tail = substr($line, $minTail[0], $minTail[1] - $minTail[0]);
                    $tail = preg_replace_callback('/\d+(?:[.,]\d+)?/',
                        function ($tm) use ($newMin) {
                            return mover_format_like($tm[0], $newMin);
                        }, $tail, 1);
                    $newVal .= $tail;
                }
            } elseif ($minTail !== null) {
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
// ---------- Видими цени в статичния HTML ----------
// Областните/езиковите страници нямат панел: цените им се обновяваха
// само през prices-sync.js в браузъра, а статичният HTML (без JS, за
// търсачки) оставаше стар. Тук правим същото като prices-sync.js, но
// на сървъра при запис: клетки data-price-key / data-price-min-key,
// ЧЗВ споменавания, калкулаторни добавки и видимия телефон се
// прегенерират от новите стойности, с езиковия формат на страницата.
function mover_canonical_price_numbers($key, $value) {
    if (mover_price_error($key, (string) $value) !== '') return null;
    $numbers = mover_price_numbers((string) $value);
    if (!$numbers) return null;
    $isBand = (bool) preg_match('/^(price_p2000|price_p2500|price_p3000|price_pover)$/', $key);
    $isMixed = (bool) preg_match('/^(price_jump|price_fuel|price_tire)$/', $key);
    if ($isBand) {
        if (count($numbers) === 1) return [['value' => $numbers[0]['value'], 'kind' => 'perKm']];
        if (count($numbers) !== 2) return null;
        $rate = null; $min = null;
        foreach ($numbers as $n) {
            if ($rate === null && $n['kind'] === 'perKm') $rate = $n;
            if ($min === null && $n['kind'] === 'min') $min = $n;
        }
        if ($rate === null) foreach ($numbers as $n) if ($n['kind'] !== 'min') { $rate = $n; break; }
        if ($min === null) foreach ($numbers as $n) if ($n !== $rate) { $min = $n; break; }
        if ($rate === null || $min === null || $rate === $min) return null;
        return [['value' => $rate['value'], 'kind' => 'perKm'],
                ['value' => $min['value'], 'kind' => 'min']];
    }
    if ($isMixed) {
        if ($key === 'price_fuel') return [['value' => $numbers[0]['value'], 'kind' => 'perKm']];
        if (count($numbers) !== 2) return null;
        return [['value' => $numbers[0]['value'], 'kind' => 'fixed'],
                ['value' => $numbers[1]['value'], 'kind' => 'perKm']];
    }
    if ($key === 'price_night') return [['value' => $numbers[0]['value'], 'kind' => 'percent']];
    return [['value' => $numbers[0]['value'], 'kind' => 'fixed']];
}
function mover_format_visible_number($value, $token, $decimal) {
    $dec = preg_match('/[.,]\d/', (string) $token) ? 2
        : (floor($value) != $value ? 2 : 0);
    return number_format($value, $dec, $decimal, '');
}
function mover_num_attr($value) {
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
}
// Заменя числата в надписа с новите, по ред, като пази езиковия
// формат. Ако броят числа не съвпада, връща null и надписът не се пипа.
function mover_replace_visible_numbers($text, $values, $decimal) {
    preg_match_all('/-?\d+(?:[.,]\d+)?/', $text, $tokens);
    if (!$tokens[0] || count($tokens[0]) !== count($values)) return null;
    $i = 0;
    return preg_replace_callback('/-?\d+(?:[.,]\d+)?/', function ($m) use (&$i, $values, $decimal) {
        return mover_format_visible_number($values[$i++], $m[0], $decimal);
    }, $text);
}
// Комбинирана клетка „1,50 €/км · мин. 70 €“, а полето носи само
// ставката: сменя се само числото на ставката, минимумът в клетката
// остава какъвто е (той се сменя само ако полето носи нов минимум).
function mover_replace_visible_skip_min($text, $values, $decimal) {
    if (!preg_match_all('/-?\d+(?:[.,]\d+)?/', $text, $tokens, PREG_OFFSET_CAPTURE)) return null;
    if (count($tokens[0]) !== count($values) + 1) return null;
    $minIdx = null;
    foreach ($tokens[0] as $i => [$token, $pos]) {
        $before = substr($text, max(0, $pos - 12), min(12, $pos));
        if (preg_match('/(?:минимум|мин|min)\.?\s*€?\s*$/iu', $before)) { $minIdx = $i; break; }
    }
    if ($minIdx === null) return null;
    $i = 0; $idx = 0;
    return preg_replace_callback('/-?\d+(?:[.,]\d+)?/',
        function ($m) use (&$i, &$idx, $values, $decimal, $minIdx) {
            if ($idx++ === $minIdx) return $m[0];
            return mover_format_visible_number($values[$i++], $m[0], $decimal);
        }, $text);
}
function mover_replace_extra_label($text, $calcKey, $value, $decimal) {
    $formatted = mover_format_visible_number($value, floor($value) != $value ? '1.50' : '70', $decimal);
    if ($calcKey === 'night') {
        if (preg_match('/\+\s*%\s*\d/', $text)) {
            return preg_replace('/(\+\s*%\s*)\d+(?:[.,]\d+)?/', '${1}' . $formatted, $text, 1);
        }
        return preg_replace('/(\+\s*)\d+(?:[.,]\d+)?(\s*%)/', '${1}' . $formatted . '${2}', $text, 1);
    }
    if (preg_match('/€\s*\d/u', $text)) {
        return preg_replace('/(€\s*)\d+(?:[.,]\d+)?/u', '${1}' . $formatted, $text, 1);
    }
    return preg_replace('/\d+(?:[.,]\d+)?(?=\s*€)/u', $formatted, $text, 1);
}
function mover_sync_visible_prices($html, $changed) {
    $lang = 'bg';
    if (preg_match('/<html[^>]*\blang="([a-zA-Z-]+)"/', $html, $lm)) $lang = strtolower($lm[1]);
    $decimal = $lang === 'en' ? '.' : ',';
    $clean = [];
    foreach ($changed as $key => $pair) {
        if (strpos($key, 'price_') !== 0) continue;
        $parsed = mover_canonical_price_numbers($key, $pair[1]);
        if ($parsed !== null) $clean[$key] = $parsed;
    }
    if ($clean) {
        // Ценови клетки и опции на калкулатора. Клетките с
        // data-mover-field също се синхронизират: прегенерирането пипа
        // само страницата на записа, а таблицата на българския
        // калкулатор (data-mover-field + data-price-key) иначе остава
        // със старата ставка в статичния HTML при запис от началната.
        $html = preg_replace_callback(
            '/<([a-z0-9]+)([^>]*\bdata-price-key="(price_[a-z0-9_]+)"[^>]*)>([^<]*)<\/\1>/',
            function ($m) use ($clean, $decimal) {
                [$all, $tag, $attrs, $key, $inner] = $m;
                if (!isset($clean[$key])) return $all;
                $numbers = $clean[$key];
                $values = array_column($numbers, 'value');
                if ($tag === 'option') {
                    $rate = $numbers[0]['value'];
                    $min = null;
                    foreach ($numbers as $n) if ($n['kind'] === 'min') $min = $n['value'];
                    if ($min === null && preg_match('/\bdata-min="([\d.]+)"/', $attrs, $dm)) {
                        $min = (float) $dm[1];
                    }
                    $label = preg_replace('/(€\s*)\d+(?:[.,]\d+)?(\s*\/(?:км|km))/iu',
                        '${1}' . mover_format_visible_number($rate, '1.50', $decimal) . '${2}', $inner, 1);
                    $label = preg_replace('/\d+(?:[.,]\d+)?(\s*€\s*\/(?:км|km))/iu',
                        mover_format_visible_number($rate, '1,50', $decimal) . '${1}', $label, 1);
                    if ($min !== null) {
                        $label = preg_replace('/((?:мин|min)\.?\s*€?\s*)\d+(?:[.,]\d+)?/iu',
                            '${1}' . mover_format_visible_number($min, floor($min) != $min ? '1.50' : '70', $decimal),
                            $label, 1);
                        $attrs = preg_match('/\bdata-min="[^"]*"/', $attrs)
                            ? preg_replace('/\bdata-min="[^"]*"/', 'data-min="' . mover_num_attr($min) . '"', $attrs, 1)
                            : $attrs . ' data-min="' . mover_num_attr($min) . '"';
                    }
                    $attrs = preg_match('/\bdata-rate="[^"]*"/', $attrs)
                        ? preg_replace('/\bdata-rate="[^"]*"/', 'data-rate="' . mover_num_attr($rate) . '"', $attrs, 1)
                        : $attrs . ' data-rate="' . mover_num_attr($rate) . '"';
                    return '<' . $tag . $attrs . '>' . $label . '</' . $tag . '>';
                }
                preg_match_all('/-?\d+(?:[.,]\d+)?/', $inner, $tokens);
                $nonMin = [];
                foreach ($numbers as $n) if ($n['kind'] !== 'min') $nonMin[] = $n['value'];
                if (count($tokens[0]) === count($nonMin) && count($values) !== count($tokens[0])) {
                    $values = $nonMin;
                }
                $next = mover_replace_visible_numbers($inner, $values, $decimal);
                if ($next === null) {
                    // Лендинг клетка ставка+минимум, поле само със ставка.
                    $next = mover_replace_visible_skip_min($inner, $nonMin, $decimal);
                }
                return $next === null ? $all : '<' . $tag . $attrs . '>' . $next . '</' . $tag . '>';
            }, $html);
        // Бележки „мин. X €“ (лендинг клетката носи и двете и е готова).
        $html = preg_replace_callback(
            '/<([a-z0-9]+)([^>]*\bdata-price-min-key="(price_[a-z0-9_]+)"[^>]*)>([^<]*)<\/\1>/',
            function ($m) use ($clean, $decimal) {
                [$all, $tag, $attrs, $key, $inner] = $m;
                if (!isset($clean[$key]) || preg_match('/\bdata-price-key=/', $attrs)) return $all;
                foreach ($clean[$key] as $n) {
                    if ($n['kind'] !== 'min') continue;
                    $next = mover_replace_visible_numbers($inner, [$n['value']], $decimal);
                    return $next === null ? $all : '<' . $tag . $attrs . '>' . $next . '</' . $tag . '>';
                }
                return $all;
            }, $html);
        // ЧЗВ споменавания на цени.
        $html = preg_replace_callback(
            '/<([a-z0-9]+)([^>]*\bdata-faq-price="(price_[a-z0-9_]+)"[^>]*)>([^<]*)<\/\1>/',
            function ($m) use ($clean, $decimal) {
                [$all, $tag, $attrs, $key, $inner] = $m;
                if (!isset($clean[$key])) return $all;
                $values = array_column($clean[$key], 'value');
                preg_match_all('/-?\d+(?:[.,]\d+)?/', $inner, $tokens);
                if (count($tokens[0]) !== count($values)) {
                    $values = [];
                    foreach ($clean[$key] as $n) if ($n['kind'] !== 'min') $values[] = $n['value'];
                }
                $next = mover_replace_visible_numbers($inner, $values, $decimal);
                if ($next === null) {
                    $next = mover_replace_visible_skip_min($inner, $values, $decimal);
                }
                return $next === null ? $all : '<' . $tag . $attrs . '>' . $next . '</' . $tag . '>';
            }, $html);
        // ЧЗВ пример с изчисление: формулата се преизчислява.
        $html = preg_replace_callback(
            '/<([a-z0-9]+)([^>]*\bdata-faq-example="(price_[a-z0-9_]+)"[^>]*)>([^<]*)<\/\1>/',
            function ($m) use ($clean, $decimal, $lang) {
                [$all, $tag, $attrs, $key, $inner] = $m;
                if (!isset($clean[$key])) return $all;
                $rate = null; $min = null;
                foreach ($clean[$key] as $n) {
                    if ($n['kind'] === 'perKm') $rate = $n['value'];
                    if ($n['kind'] === 'min') $min = $n['value'];
                }
                if ($rate === null) $rate = $clean[$key][0]['value'];
                if ($min !== null) {
                    $attrs = preg_match('/\bdata-faq-min="[^"]*"/', $attrs)
                        ? preg_replace('/\bdata-faq-min="[^"]*"/', 'data-faq-min="' . mover_num_attr($min) . '"', $attrs, 1)
                        : $attrs;
                } elseif (preg_match('/\bdata-faq-min="([\d.]+)"/', $attrs, $dm)) {
                    $min = (float) $dm[1];
                }
                $km = preg_match('/\bdata-faq-km="([\d.]+)"/', $attrs, $kmM) ? (float) $kmM[1] : 0;
                if (!$km || !($rate > 0)) return $all;
                $computed = $km * 2 * $rate;
                $wording = ['bg' => ', минимумът е ', 'en' => ', the minimum is ',
                    'ro' => ', minimul este ', 'tr' => ', minimum '][$lang] ?? ', минимумът е ';
                $text = mover_num_attr($km) . ' × 2 × '
                    . mover_format_visible_number($rate, '1,50', $decimal) . ' € = '
                    . mover_format_visible_number($computed, floor($computed) != $computed ? '1,50' : '70', $decimal) . ' €'
                    . ($min !== null && $min > $computed
                        ? $wording . mover_format_visible_number($min, floor($min) != $min ? '1,50' : '70', $decimal) . ' €'
                        : '');
                return '<' . $tag . $attrs . '>' . $text . '</' . $tag . '>';
            }, $html);
        $html = preg_replace_callback(
            '/<([a-z0-9]+)([^>]*\bdata-faq-min="(price_[a-z0-9_]+)"[^>]*)>([^<]*)<\/\1>/',
            function ($m) use ($clean, $decimal) {
                [$all, $tag, $attrs, $key, $inner] = $m;
                if (!isset($clean[$key])) return $all;
                foreach ($clean[$key] as $n) {
                    if ($n['kind'] !== 'min') continue;
                    $next = mover_replace_visible_numbers($inner, [$n['value']], $decimal);
                    return $next === null ? $all : '<' . $tag . $attrs . '>' . $next . '</' . $tag . '>';
                }
                return $all;
            }, $html);
        // Калкулаторни добавки: data-price/data-percent и етикетът до тях.
        $extraToKey = ['ditch' => 'price_ditch', 'flipditch' => 'price_flipditch',
            'fliproad' => 'price_fliproad', 'load' => 'price_load',
            'crane2' => 'price_crane2', 'craneover' => 'price_craneover',
            'hook' => 'price_hook', 'dollies' => 'price_dollies', 'night' => 'price_night'];
        $html = preg_replace_callback(
            '/<input\b([^>]*\bdata-calc-key="([a-z-]+)"[^>]*)>(\s*<span[^>]*>)([^<]*)(<\/span>)/',
            function ($m) use ($clean, $decimal, $extraToKey) {
                [$all, $attrs, $calcKey, $spanOpen, $label, $spanClose] = $m;
                $key = $extraToKey[$calcKey] ?? null;
                if ($key === null || !isset($clean[$key])) return $all;
                $value = $clean[$key][0]['value'];
                $attrName = $calcKey === 'night' ? 'data-percent' : 'data-price';
                $attrs = preg_match('/\b' . $attrName . '="[^"]*"/', $attrs)
                    ? preg_replace('/\b' . $attrName . '="[^"]*"/', $attrName . '="' . mover_num_attr($value) . '"', $attrs, 1)
                    : $attrs . ' ' . $attrName . '="' . mover_num_attr($value) . '"';
                if (preg_match('/\bdata-label="([^"]*(?:€|%)[^"]*)"/u', $attrs, $dl)) {
                    $newLabel = mover_replace_extra_label($dl[1], $calcKey, $value, $decimal);
                    $attrs = str_replace('data-label="' . $dl[1] . '"',
                        'data-label="' . $newLabel . '"', $attrs);
                }
                $label = mover_replace_extra_label($label, $calcKey, $value, $decimal);
                return '<input' . $attrs . '>' . $spanOpen . $label . $spanClose;
            }, $html);
        if (isset($clean['price_night'])) {
            $night = $clean['price_night'][0]['value'];
            $html = preg_replace_callback('/\bdata-label-night="([^"]*)"/',
                function ($m) use ($night, $decimal) {
                    return 'data-label-night="'
                        . mover_replace_extra_label($m[1], 'night', $night, $decimal) . '"';
                }, $html);
        }
    }
    if (isset($changed['phone'])) {
        [$oldPhone, $newPhone] = $changed['phone'];
        // Видимият номер, tel:/sms: линковете и GPS съобщенията в
        // data атрибути — не само схемата и meta описанията.
        $html = str_replace(
            ['tel:' . mover_phone_intl($oldPhone), 'sms:' . mover_phone_intl($oldPhone),
             mover_phone_intl_spaced($oldPhone), mover_phone_intl($oldPhone), $oldPhone],
            ['tel:' . mover_phone_intl($newPhone), 'sms:' . mover_phone_intl($newPhone),
             mover_phone_intl_spaced($newPhone), mover_phone_intl($newPhone), $newPhone],
            $html);
    }
    return $html;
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
        $new = mover_sync_visible_prices($new, $changed);
        if (basename($htmlFile) === 'amp.html') {
            $new = mover_sync_amp($new, $changed, $priceKeys);
        }
        if ($new !== $html && mover_write_file_atomic($htmlFile, $new)) {
            $updated[] = basename($htmlFile);
        }
    }
    // Hero подзаглавията в content/*.json се зареждат върху статичния HTML,
    // затова нощният процент там също се обновява (напр. „добавя 30%“).
    if (isset($changed['price_night'])) {
        $oldPct = preg_replace('/[^0-9.,]/', '', $changed['price_night'][0]);
        $newPct = preg_replace('/[^0-9.,]/', '', $changed['price_night'][1]);
        if ($oldPct !== '' && $newPct !== '' && $oldPct !== $newPct) {
            foreach (glob($root . '/content/*.json') ?: [] as $jsonFile) {
                $json = file_get_contents($jsonFile);
                if ($json === false) continue;
                $data = json_decode($json, true);
                if (!is_array($data) || empty($data['hero']['subtitle']) || !is_string($data['hero']['subtitle'])) continue;
                $sub = preg_replace('/(?<![0-9.,])' . preg_quote($oldPct, '/') . '(?=%)/', $newPct, $data['hero']['subtitle']);
                if ($sub === $data['hero']['subtitle']) continue;
                $data['hero']['subtitle'] = $sub;
                $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                if ($encoded !== false && mover_write_file_atomic($jsonFile, $encoded . "\n")) {
                    $updated[] = 'content/' . basename($jsonFile);
                }
            }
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
