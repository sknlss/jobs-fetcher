<?php
// Тестовый HTTP-сервер для run_checks.php: php -S 127.0.0.1:PORT tests/router.php
$state = sys_get_temp_dir() . '/hhtest-' . getenv('HHTEST_TAG');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents("$state.ua", ($_SERVER['HTTP_USER_AGENT'] ?? '-') . "\n", FILE_APPEND);
file_put_contents("$state.log", $path . "\n", FILE_APPEND);
$n = (int)@file_get_contents("$state.cnt" . md5($path)) + 1;
file_put_contents("$state.cnt" . md5($path), (string)$n);
$samples = __DIR__ . '/samples/';

if (preg_match('~^/feed/(\d)$~', $path, $m)) {
    $f = glob($samples . "feed-{$m[1]}-*.xml")[0];
    header('Content-Type: application/rss+xml; charset=utf-8');
    readfile($f);
} elseif ($path === '/403') {
    http_response_code(403);
    echo '{"errors":[{"type":"forbidden"}]}';
} elseif ($path === '/429-twice') {          // две 429, потом нормальная лента
    if ($n <= 2) { http_response_code(429); echo 'slow down'; } else { readfile(glob($samples . 'feed-1-*.xml')[0]); }
} elseif ($path === '/429-always') {
    http_response_code(429);
} elseif ($path === '/500') {
    http_response_code(500);
} elseif ($path === '/html') {
    echo '<html><body>captcha</body></html>';
} elseif ($path === '/swap') {               // первый раз feed-1, потом feed-3
    readfile(glob($samples . ($n === 1 ? 'feed-1-*.xml' : 'feed-3-*.xml'))[0]);
} elseif ($path === '/noid') {               // 2 элемента, у одного нет id
    echo '<rss><channel><item><pubDate>2026-10-16T10:00:00.000+03:00</pubDate><title>A</title><link>https://hh.ru/vacancy/1</link><guid>https://hh.ru/vacancy/1</guid><description><![CDATA[<p>Вакансия компании: X</p>]]></description></item><item><title>B</title><link>https://hh.ru/other</link></item></channel></rss>';
} else {
    http_response_code(404);
}
