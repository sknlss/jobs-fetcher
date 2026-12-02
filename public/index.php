<?php
declare(strict_types=1);
// Точка входа встроенного сервера: php -S 0.0.0.0:80 public/index.php
require __DIR__ . '/../src/bootstrap.php';

$env = getenv() + $_ENV;
Desc::$enabled = Desc::fetchEnabled($env);
try {
    $schedule = Schedule::fromEnv($env);
} catch (Throwable) {
    $schedule = new Schedule();
}
try {
    $repo = PdoRepo::connect($env);
    [$status, $headers, $body] = Web::handle($repo, $schedule, $_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', $_POST, $_SERVER, null, Desc::retrySeconds($env));
} catch (Throwable $e) {
    if (basename((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) === 'vacancies.json') {
        [$status, $headers, $body] = [503, ['Content-Type' => 'application/json; charset=utf-8'], '{"ok":false,"error":"база недоступна"}'];
    } else {
        [$status, $headers, $body] = [503, [], 'База недоступна: ' . htmlspecialchars($e->getMessage())];
    }
}
http_response_code($status);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; base-uri 'none'");
foreach ($headers as $k => $v) {
    header("$k: $v");
}
echo $body;
