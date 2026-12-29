<?php
// Mover Admin — вход с парола.
// Хешът на паролата НЕ стои в този файл. Генерира се при инсталация
// в config.php (виж README). Без config.php входът е изключен.

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure'   => !empty($_SERVER['HTTPS']),
]);

header('Content-Type: application/json; charset=utf-8');

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    exit(json_encode(['ok' => false, 'error' => 'Admin not configured']));
}
$config = require $configFile;
$correctHash = $config['password_hash'] ?? '';
if ($correctHash === '') {
    http_response_code(503);
    exit(json_encode(['ok' => false, 'error' => 'Admin not configured']));
}

// Защита срещу многократни опити: 5 грешни опита -> 15 минути заключване
// за този IP адрес. Броячът се пази във файл извън уеб корена, ако е възможно.
$lockDir = dirname(__DIR__, 2) . '/.mover-locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0700, true);
}
if (!is_dir($lockDir) || !is_writable($lockDir)) {
    $lockDir = sys_get_temp_dir();
}
$lockFile = $lockDir . '/mover_login_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown') . '.json';

$now = time();
$state = ['fails' => 0, 'locked_until' => 0];
if (is_file($lockFile)) {
    $decoded = json_decode((string) file_get_contents($lockFile), true);
    if (is_array($decoded)) {
        $state = array_merge($state, $decoded);
    }
}

if ($state['locked_until'] > $now) {
    http_response_code(429);
    exit(json_encode(['ok' => false, 'error' => 'Too many attempts. Try again later.']));
}

$input = json_decode(file_get_contents('php://input'), true);
$pass = is_array($input) ? (string) ($input['pass'] ?? '') : '';

if ($pass !== '' && password_verify($pass, $correctHash)) {
    @unlink($lockFile);
    session_regenerate_id(true);
    $_SESSION['mover_auth'] = true;
    $_SESSION['mover_auth_time'] = $now;
    echo json_encode(['ok' => true]);
    exit;
}

$state['fails']++;
if ($state['fails'] >= 5) {
    $state['locked_until'] = $now + 900; // 15 минути
    $state['fails'] = 0;
}
file_put_contents($lockFile, json_encode($state), LOCK_EX);

http_response_code(401);
echo json_encode(['ok' => false]);
