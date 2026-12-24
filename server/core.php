<?php
declare(strict_types=1);

function config(): array {
    static $config;
    if ($config) return $config;
    // Optional private server environment file. It is never served by either router.
    $file = dirname(__DIR__) . '/.env';
    if (is_file($file)) {
        foreach (parse_ini_file($file, false, INI_SCANNER_RAW) ?: [] as $key => $value) {
            if (getenv($key) === false) putenv("$key=$value");
        }
    }
    $base = rtrim(getenv('APP_BASE_PATH') ?: '', '/');
    $origin = rtrim(getenv('APP_ORIGIN') ?: 'http://localhost:3000', '/');
    $production = getenv('APP_ENV') === 'production';
    if ($production && !str_starts_with($origin, 'https://')) throw new RuntimeException('Production requires an HTTPS APP_ORIGIN.');
    $filename = getenv('DATABASE_PATH') ?: dirname(__DIR__) . '/var/imarketing.sqlite';
    $absolute = str_starts_with($filename, '/') || (strlen($filename) > 2 && ctype_alpha($filename[0]) && $filename[1] === ':');
    if (!$absolute) $filename = dirname(__DIR__) . '/' . $filename;
    return $config = ['base' => $base, 'origin' => $origin, 'production' => $production, 'database' => $filename];
}
function db(): PDO {
    static $db;
    if ($db) return $db;
    $path = config()['database'];
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations(name TEXT PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
        if (one('SELECT name FROM schema_migrations WHERE name=?', [basename($file)])) continue;
        tx(function () use ($db, $file) { $db->exec(file_get_contents($file)); run('INSERT INTO schema_migrations(name) VALUES(?)', [basename($file)]); });
    }
    return $db;
}
function run(string $sql, array $values = []): PDOStatement { $q = db()->prepare($sql); $q->execute($values); return $q; }
function one(string $sql, array $values = []): ?array { return run($sql, $values)->fetch() ?: null; }
function all(string $sql, array $values = []): array { return run($sql, $values)->fetchAll(); }
function tx(callable $fn): mixed {
    db()->exec('BEGIN IMMEDIATE');
    try { $result = $fn(); db()->exec('COMMIT'); return $result; }
    catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
}
final class ApiError extends RuntimeException {
    public function __construct(public int $status, string $message, public array $fields = []) { parent::__construct($message); }
}
function fail(int $status, string $message, array $fields = []): never { throw new ApiError($status, $message, $fields); }
function respond(mixed $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}
function body(): array {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) fail(415, 'Use application/json.');
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2000000) fail(413, 'The request is too large.');
    $input = file_get_contents('php://input', false, null, 0, 2000001);
    if (strlen($input) > 2000000) fail(413, 'The request is too large.');
    try { $data = json_decode($input, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException) { fail(400, 'Invalid JSON.'); }
    if (!is_array($data) || array_is_list($data) && $data !== []) fail(400, 'Expected a JSON object.');
    return $data;
}
function secure_headers(): void {
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin'); header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store');
    if (config()['production']) header('Strict-Transport-Security: max-age=31536000');
}
function random_token(): string { return bin2hex(random_bytes(32)); }
function session_user(): ?array {
    $token = $_COOKIE['imarketing_session'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    return one('SELECT s.*,u.username FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.expires_at>?', [hash('sha256', $token), time()]);
}
function session_cookie(string $token, bool $expire = false): void {
    setcookie('imarketing_session', $token, ['expires' => $expire ? time()-3600 : time()+28800, 'path' => (config()['base'] ?: '') . '/', 'secure' => config()['production'], 'httponly' => true, 'samesite' => 'Strict']);
}
function origin_check(): void {
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== config()['origin']) fail(403, 'This request must come from the application.');
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] === 'cross-site') fail(403, 'Cross-site request blocked.');
}
function require_admin(bool $write = false): array {
    $session = session_user();
    if (!$session) fail(401, 'Please sign in to continue.');
    if ($write) {
        origin_check();
        if (!hash_equals($session['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail(403, 'Your security token is invalid. Refresh and try again.');
    }
    return $session;
}
function password_ok(mixed $password): bool { return is_string($password) && strlen($password) >= 12 && strlen($password) <= 72; }
function bootstrap_admin(): void {
    if (one('SELECT id FROM users LIMIT 1')) throw new RuntimeException('An admin already exists. Use the dashboard to change the password.');
    $username = getenv('ADMIN_USERNAME') ?: '';
    $password = getenv('ADMIN_INITIAL_PASSWORD') ?: '';
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username) || !password_ok($password)) throw new RuntimeException('Set private ADMIN_USERNAME (3–50 characters) and ADMIN_INITIAL_PASSWORD (12–72 bytes) environment variables.');
    run('INSERT INTO users(username,password_hash) VALUES(?,?)', [$username, password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])]);
}
function rate_limit(string $username): void {
    tx(function () use ($username) {
        $now = time(); $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        run('DELETE FROM login_attempts WHERE attempted_at<?', [$now-900]);
        $counts = one('SELECT SUM(CASE WHEN ip=? THEN 1 ELSE 0 END) AS by_ip,SUM(CASE WHEN username=? THEN 1 ELSE 0 END) AS by_name FROM login_attempts WHERE attempted_at>=?', [$ip, strtolower($username), $now-900]);
        if ((int)$counts['by_ip'] >= 10 || (int)$counts['by_name'] >= 20) { header('Retry-After: 900'); fail(429, 'Too many attempts. Try again in 15 minutes.'); }
        run('INSERT INTO login_attempts(ip,username,attempted_at) VALUES(?,?,?)', [$ip, strtolower($username), $now]);
    });
}
