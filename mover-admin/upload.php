<?php
// Mover Admin — качване на изображения.
// Типът се проверява по реалното съдържание на файла, не по подадения
// от браузъра MIME тип. Снимката се свива автоматично: максимум 1600 px
// по дългата страна и се записва като WebP (или JPEG, ако сървърът
// няма WebP поддръжка). Така клиентът не може да забави сайта с
// 8-мегабайтова снимка от телефона.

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['image'])) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'No file']));
}

$file = $_FILES['image'];
if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Upload failed']));
}

// Максимум 8 MB на входа; изходът е свит.
if ($file['size'] <= 0 || $file['size'] > 8 * 1024 * 1024) {
    http_response_code(413);
    exit(json_encode(['ok' => false, 'error' => 'File too large']));
}

// Проверка по съдържание: getimagesize чете реалния формат.
$info = @getimagesize($file['tmp_name']);
$allowed = [
    IMAGETYPE_JPEG => 'jpg',
    IMAGETYPE_PNG  => 'png',
    IMAGETYPE_WEBP => 'webp',
    IMAGETYPE_GIF  => 'gif',
];
if ($info === false || !isset($allowed[$info[2]])) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Invalid image type']));
}
$ext = $allowed[$info[2]];

$uploadDir = __DIR__ . '/../assets/uploads';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// Папката за качени файлове никога не изпълнява скриптове.
$guard = $uploadDir . '/.htaccess';
if (!is_file($guard)) {
    file_put_contents($guard, "php_admin_flag engine off\n<FilesMatch \"\\.(php|phtml|phar|cgi|pl|asp|aspx|shtml)$\">\n    Require all denied\n</FilesMatch>\n");
}

$baseName = date('Ymd_His') . '_' . bin2hex(random_bytes(6));

// --- Автоматично свиване с GD, ако е наличен ---
$saved = false;
if (function_exists('imagecreatefromstring')) {
    $raw = file_get_contents($file['tmp_name']);
    $img = $raw !== false ? @imagecreatefromstring($raw) : false;
    if ($img !== false) {
        // Ориентация от EXIF за снимки от телефон.
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file['tmp_name']);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            if ($orientation === 3) $img = imagerotate($img, 180, 0);
            elseif ($orientation === 6) $img = imagerotate($img, -90, 0);
            elseif ($orientation === 8) $img = imagerotate($img, 90, 0);
        }

        $w = imagesx($img);
        $h = imagesy($img);
        $maxSide = 1600;
        if ($w > $maxSide || $h > $maxSide) {
            $scale = $maxSide / max($w, $h);
            $newW = max(1, (int) round($w * $scale));
            $newH = max(1, (int) round($h * $scale));
            $resized = imagecreatetruecolor($newW, $newH);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);
            imagedestroy($img);
            $img = $resized;
        }

        if (function_exists('imagewebp')) {
            $name = $baseName . '.webp';
            $saved = imagewebp($img, $uploadDir . '/' . $name, 82);
        } else {
            $name = $baseName . '.jpg';
            $saved = imagejpeg($img, $uploadDir . '/' . $name, 85);
        }
        imagedestroy($img);
    }
}

// Резервен вариант без GD: оригиналът, както преди.
if (!$saved) {
    $name = $baseName . '.' . $ext;
    $path = $uploadDir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $path)) {
        http_response_code(500);
        exit(json_encode(['ok' => false, 'error' => 'Upload failed']));
    }
}

chmod($uploadDir . '/' . $name, 0644);

echo json_encode([
    'ok'     => true,
    'url'    => 'assets/uploads/' . $name,
    'before' => (int) $file['size'],
    'after'  => (int) @filesize($uploadDir . '/' . $name),
]);
