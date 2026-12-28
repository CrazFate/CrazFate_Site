<?php
// Единая точка API для таблицы лидеров «Мир CrazFate» (PHP 7.4+, MySQL)
// Подключай игру и этот файл с одного домена по HTTPS.
declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';

$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowed = trim((string)$cfg['allowed_origin'], '/');
if ($allowed !== '' && $origin !== '' && hash_equals($allowed, $origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    exit;
}

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
// Обрезка строки по символам, а не по байтам (работает и без расширения mbstring)
function cutUtf8(string $s, int $n): string {
    if (function_exists('mb_substr')) return mb_substr($s, 0, $n, 'UTF-8');
    return preg_match('/^.{0,' . $n . '}/us', $s, $m) ? $m[0] : '';
}
function fail(string $msg, int $code = 400): void {
    out(['ok' => false, 'error' => $msg], $code);
}
function body(): array {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw ?: '', true);
    return is_array($d) ? $d : [];
}
function http_get(string $url): ?string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'CrazFate/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $r = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($r !== false && $code === 200) ? (string)$r : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: CrazFate/1.0\r\n"]]);
    $r = @file_get_contents($url, false, $ctx);
    return $r !== false ? $r : null;
}
// Сервер сам проверяет ID-токен через официальный tokeninfo Google:
// подпись, аудиторию и срок действия проверяет Google, мы — aud/iss/sub/exp.
function google_verify(string $token, string $clientId): ?array {
    if ($token === '' || strlen($token) > 4096 || $clientId === '') return null;
    $raw = http_get('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($token));
    if ($raw === null) return null;
    $p = json_decode($raw, true);
    if (!is_array($p) || empty($p['sub'])) return null;
    $iss = (string)($p['iss'] ?? '');
    if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') return null;
    if ((string)($p['aud'] ?? '') !== $clientId) return null;
    if ((int)($p['exp'] ?? 0) < time()) return null;
    return $p;
}

// Публичная конфигурация для клиента: Client ID отдаём с сервера, вводить вручную в игре не нужно.
// Работает даже до подключения к БД, чтобы игра могла показать кнопку Google или понятный статус.
if (($_GET['action'] ?? '') === 'config') {
    out(['ok' => true, 'client_id' => trim((string)$cfg['google_client_id'])]);
}

$checkSecret = static function () use ($cfg): string {
    $s = (string)$cfg['secret'];
    if (strlen($s) < 16 || $s === 'CHANGE_ME_TO_A_LONG_RANDOM_STRING') {
        fail('Задай случайный secret (32+ символа) в server/config.php', 500);
    }
    return $s;
};

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$selfOrigin = ($https ? 'https://' : 'http://') . $host;
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'secure' => $https,
    'samesite' => ($origin !== '' && $origin !== $selfOrigin) ? 'None' : 'Lax',
]);
session_start();

try {
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=' . $cfg['db_charset'];
    $db = new PDO($dsn, (string)$cfg['db_user'], (string)$cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    fail('Нет связи с базой данных', 503);
}

$uid = (int)($_SESSION['uid'] ?? 0);
$requireUid = static function () use ($uid): int {
    if ($uid <= 0) fail('Сначала войди через Google', 401);
    return $uid;
};
$action = (string)($_GET['action'] ?? '');

switch ($action) {
    case 'auth': {
        $p = google_verify((string)(body()['credential'] ?? ''), (string)$cfg['google_client_id']);
        if ($p === null) fail('Google не подтвердил аккаунт', 401);
        $sub = (string)$p['sub'];
        $name = cutUtf8(trim((string)($p['name'] ?? '')), 20);
        if ($name === '') $name = 'Игрок';
        $picture = cutUtf8((string)($p['picture'] ?? ''), 400);
        // Существующий ник не перезаписываем при повторном входе: игрок мог сменить его в игре
        $st = $db->prepare('INSERT INTO cf_users (sub, name, picture) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE picture = VALUES(picture)');
        $st->execute([$sub, $name, $picture]);
        $st = $db->prepare('SELECT id, name, picture FROM cf_users WHERE sub = ?');
        $st->execute([$sub]);
        $u = $st->fetch() ?: null;
        if (!$u) fail('Не удалось создать пользователя', 500);
        $id = (int)$u['id'];
        $_SESSION['uid'] = $id;
        $_SESSION['name'] = (string)$u['name'];
        out(['ok' => true, 'user' => ['id' => $id, 'name' => (string)$u['name'], 'picture' => (string)$u['picture']]]);
    }
    case 'nick': {
        $id = $requireUid();
        $raw = (string)(body()['nick'] ?? '');
        $clean = preg_replace('/[\x00-\x1F\x7F<>\/\\\\]+/u', '', $raw);
        $raw = trim((string)($clean ?? $raw));
        $name = cutUtf8($raw, 20);
        if ($name === '') fail('Ник не может быть пустым');
        $st = $db->prepare('UPDATE cf_users SET name = ? WHERE id = ?');
        $st->execute([$name, $id]);
        $_SESSION['name'] = $name;
        out(['ok' => true, 'name' => $name]);
    }
    case 'me': {
        if ($uid <= 0) out(['ok' => true, 'user' => null]);
        $st = $db->prepare('SELECT id, name, picture FROM cf_users WHERE id = ?');
        $st->execute([$uid]);
        out(['ok' => true, 'user' => $st->fetch() ?: null]);
    }
    case 'logout': {
        $_SESSION = [];
        session_destroy();
        out(['ok' => true]);
    }
    // Сервер выдаёт одноразовый «номер банки», который можно засчитать только один раз
    case 'challenge': {
        $secret = $checkSecret();
        $id = $requireUid();
        $nonce = bin2hex(random_bytes(16));
        $exp = time() + (int)$cfg['challenge_ttl'];
        $sig = hash_hmac('sha256', $nonce . '|' . $id . '|' . $exp, $secret);
        out(['ok' => true, 'nonce' => $nonce, 'token' => $exp . '|' . $sig]);
    }
    case 'event': {
        $secret = $checkSecret();
        $id = $requireUid();
        $b = body();
        $nonce = (string)($b['nonce'] ?? '');
        $token = (string)($b['token'] ?? '');
        $kind = (string)($b['kind'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $nonce)) fail('Некорректный код банки');
        if ($kind !== 'crush' && $kind !== 'boom') fail('Некорректный тип события');
        $t = explode('|', $token);
        if (count($t) !== 2) fail('Некорректный токен');
        $exp = (int)$t[0];
        if ($exp < time()) fail('Время токена истекло, обнови банку', 401);
        $want = hash_hmac('sha256', $nonce . '|' . $id . '|' . $exp, $secret);
        if (!hash_equals($want, $t[1])) fail('Подпись не совпала', 403);

        $now = (int)round(microtime(true) * 1000);
        $st = $db->prepare('SELECT created_ms FROM cf_events WHERE user_id = ? ORDER BY created_ms DESC LIMIT 1');
        $st->execute([$id]);
        $last = (int)$st->fetchColumn();
        if ($now - $last < (int)$cfg['min_interval_ms']) fail('Слишком быстро', 429);
        $st = $db->prepare('SELECT COUNT(*) FROM cf_events WHERE user_id = ? AND created_ms > ?');
        $st->execute([$id, $now - 60000]);
        if ((int)$st->fetchColumn() >= (int)$cfg['max_per_minute']) fail('Лимит событий в минуту', 429);

        try {
            $st = $db->prepare('INSERT INTO cf_events (user_id, nonce, kind, created_ms) VALUES (?, ?, ?, ?)');
            $st->execute([$id, $nonce, $kind, $now]);
        } catch (PDOException $e) {
            if (strpos((string)$e->getCode(), '23000') === 0) fail('Это событие уже учтено', 409);
            throw $e;
        }
        $st = $db->prepare('INSERT INTO cf_scores (user_id, done, boom) VALUES (?, 1, ?)
            ON DUPLICATE KEY UPDATE done = done + 1, boom = boom + VALUES(boom)');
        $st->execute([$id, $kind === 'boom' ? 1 : 0]);
        out(['ok' => true]);
    }
    case 'leaderboard': {
        $rows = $db->query('SELECT u.id, u.name, u.picture, s.done, s.boom
            FROM cf_scores s JOIN cf_users u ON u.id = s.user_id
            ORDER BY s.done DESC, s.boom DESC, s.updated_at ASC LIMIT 50')->fetchAll();
        out(['ok' => true, 'me' => $uid, 'rows' => $rows]);
    }
    default:
        fail('Неизвестное действие');
}
