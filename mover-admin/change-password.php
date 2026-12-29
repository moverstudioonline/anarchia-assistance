<?php
// Mover Admin — смяна на парола от самия клиент.
// Изисква активна админ сесия и сегашната парола. Новата парола
// се записва като хеш в config.php, атомарно, с резервно копие.

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure'   => !empty($_SERVER['HTTPS']),
]);

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['mover_auth']) || time() - (int) ($_SESSION['mover_auth_time'] ?? 0) > 8 * 3600) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Not authenticated']));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'POST only']));
}

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    exit(json_encode(['ok' => false, 'error' => 'Admin not configured']));
}
$config = require $configFile;
$correctHash = $config['password_hash'] ?? '';

$input = json_decode(file_get_contents('php://input'), true);
$current = is_array($input) ? (string) ($input['current'] ?? '') : '';
$next    = is_array($input) ? (string) ($input['next'] ?? '') : '';

if ($current === '' || !password_verify($current, $correctHash)) {
    http_response_code(401);
    exit(json_encode(['ok' => false, 'error' => 'Wrong current password']));
}

if (strlen($next) < 10) {
    http_response_code(422);
    exit(json_encode(['ok' => false, 'error' => 'Password too short']));
}

$newHash = password_hash($next, PASSWORD_DEFAULT);
$content = "<?php\nreturn [\n    'password_hash' => '" . $newHash . "',\n];\n";

// Резервно копие на стария config извън уеб корена, ако е възможно.
$backupDir = dirname(__DIR__, 2) . '/mover-backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0700, true);
}
if (is_dir($backupDir) && is_writable($backupDir)) {
    @copy($configFile, $backupDir . '/config-' . date('Ymd-His') . '.php');
}

// Атомарен запис: временен файл + преименуване.
$tmp = $configFile . '.tmp-' . bin2hex(random_bytes(4));
if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $configFile)) {
    @unlink($tmp);
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'Write failed']));
}
@chmod($configFile, 0644);

session_regenerate_id(true);
$_SESSION['mover_auth_time'] = time();

echo json_encode(['ok' => true]);
