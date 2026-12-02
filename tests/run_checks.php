<?php
declare(strict_types=1);
// Проверки без Postgres и без расширения xml: MemoryStore + настоящий Http против локального php -S.
// Разбор XML здесь подменён тестовым регэкспом (боевой — simplexml — в этом окружении не запускается).
// Запуск: php tests/run_checks.php
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/MemoryStore.php';

$tag = bin2hex(random_bytes(4));
$port = random_int(20000, 40000);
putenv("HHTEST_TAG=$tag");
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($proc, $tag) {
    proc_terminate($proc);
    array_map('unlink', glob(sys_get_temp_dir() . "/hhtest-$tag*"));
});
usleep(500000);
$base = "http://127.0.0.1:$port";

$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};

$testParser = function (string $xml): array {   // только для тестов
    if (!str_contains($xml, '<channel>')) {
        throw new RuntimeException('ответ не RSS');
    }
    preg_match_all('~<item>(.*?)</item>~s', $xml, $items);
    $tag = fn(string $s, string $t) => preg_match("~<{$t}[^>]*>(.*?)</{$t}>~s", $s, $m)
        ? preg_replace('~^<!\[CDATA\[(.*)\]\]>$~s', '$1', $m[1]) : '';
    return array_map(fn($i) => ['pubDate' => $tag($i, 'pubDate'), 'title' => $tag($i, 'title'), 'link' => $tag($i, 'link'),
        'guid' => $tag($i, 'guid'), 'description' => $tag($i, 'description')], $items[1]);
};
$sleeps = [];
$mk = function (array $paths) use ($base, $testParser, &$sleeps): array {
    $store = new MemoryStore();
    foreach ($paths as $p) {
        $store->addFeed("f$p", str_starts_with($p, 'http') ? $p : $base . $p);
    }
    $sleeps = [];
    $c = new Crawler($store, new Http(), ['pause' => 1.0, 'retry_base' => 10], function ($s) use (&$sleeps) { $sleeps[] = $s; }, fn($m) => null, $testParser);
    return [$store, $c];
};
$feedPaths = ['/feed/1', '/feed/2', '/feed/3', '/feed/4'];

// 1. все четыре образца: по 20 элементов
[$s, $c] = $mk($feedPaths);
$st = $c->round();
$check('1  четыре ленты разобраны, по 20 элементов в журнале', $st['ok'] === 4 && array_column($s->runs, 'items_count') === [20, 20, 20, 20], json_encode($st));
$check('1b вакансий в базе 79 (одна общая у лент 1 и 2), hits 80', count($s->vacancies) === 79 && count($s->hits) === 80, count($s->vacancies) . '/' . count($s->hits));
$check('7  пересечение: общая вакансия одна, hits по ней два', count(array_filter(array_keys($s->hits), fn($k) => str_ends_with($k, ':900000196'))) === 2);
$titles = array_column(array_filter($s->vacancies, fn($v) => true), 'title');
$f1 = array_filter($s->vacancies, fn($v) => isset($s->hits['1:' . $v['hh_id']]));
$check('2  feed-1: 20 разных hh_id при повторяющихся названиях, никто никого не затёр', count($f1) === 20 && count(array_unique(array_column($f1, 'title'))) < 20,
    'уникальных названий ' . count(array_unique(array_column($f1, 'title'))));
$f3 = array_filter($s->vacancies, fn($v) => isset($s->hits['3:' . $v['hh_id']]));
$check('3  feed-3: у всех 20 доход «не указан» строкой, не NULL и не 0', count($f3) === 20 && count(array_filter($f3, fn($v) => $v['salary_text'] === 'не указан')) === 20);
$cur = array_unique(array_map(fn($v) => mb_substr($v['salary_text'], -1), $s->vacancies));
$check('4  строки дохода сохранены как есть: и ₽, и $, и «не указан» (по всем образцам)', in_array('$', $cur, true) && in_array('₽', $cur, true) && count(array_filter($s->vacancies, fn($v) => $v['salary_text'] === 'от 2 000 $' || $v['salary_text'] === 'от 2' . "\u{00A0}" . '000 $' || str_contains($v['salary_text'], '$'))) === 8, json_encode(array_values($cur), JSON_UNESCAPED_UNICODE));
$check('1c сырое описание хранится целиком', str_starts_with(reset($s->vacancies)['raw_description'], '<p>Вакансия компании:'));
$check('1d первый заход: first_visit и all_new, как и ожидалось', $s->runs[0]['first_visit'] && $s->runs[0]['all_new']);
$ua = trim(explode("\n", file_get_contents(sys_get_temp_dir() . "/hhtest-$tag.ua"))[0]);
$check('12 User-Agent по умолчанию — нейтральное имя без адреса', $ua === 'jobs-fetcher/1.0' && !str_contains($ua, '@'), $ua);
(new Http('custom-agent/2 (contact@example.invalid)'))->get($base . '/feed/1');
$uas = array_values(array_filter(explode("\n", (string)file_get_contents(sys_get_temp_dir() . "/hhtest-$tag.ua"))));
$check('12b заданный User-Agent уходит в запрос как есть', end($uas) === 'custom-agent/2 (contact@example.invalid)', (string)end($uas));
$check('12c cli.php без HTTP_USER_AGENT стартует с дефолтом (читаем из кода)', str_contains((string)file_get_contents(__DIR__ . '/../bin/cli.php'), "Http::DEFAULT_USER_AGENT"));
$check('1e пауза между запросами: 3 паузы по 1 с на 4 ленты', $sleeps === [1.0, 1.0, 1.0], json_encode($sleeps));

// 6. повторный обход
$before = array_column($s->vacancies, 'last_seen', 'hh_id');
$st = $c->round();
$after = array_column($s->vacancies, 'last_seen', 'hh_id');
$check('6  повтор: новых 0, дублей нет', $st['new_hits'] === 0 && $st['new_vacancies'] === 0 && count($s->vacancies) === 79 && count($s->hits) === 80);
$check('6b повтор: last_seen обновился у всех', count(array_filter($after, fn($t, $k) => $t > $before[$k], ARRAY_FILTER_USE_BOTH)) === 79);
$check('6c повтор: first_seen не двигался', max(array_column($s->vacancies, 'first_seen')) <= 4);
$r = array_slice($s->runs, 4);
$check('6d  в журнале второго обхода all_new=false и new_hits=0', !in_array(true, array_column($r, 'all_new'), true) && array_sum(array_column($r, 'new_hits')) === 0);

// 15. «показать новые»
$n1 = $s->newVacancies(true); $n2 = $s->newVacancies(true);
$check('15 «новые»: первый вызов 79, второй 0', count($n1) === 79 && count($n2) === 0);

// 8. битый адрес
[$s, $c] = $mk(['http://nonexistent.invalid/feed', '/feed/1', '/feed/2']);
$st = $c->round();
$check('8  битый адрес: обход не упал, остальные обойдены', $st['ok'] === 2 && $st['errors'] === 1 && !$st['aborted'] && $s->runs[0]['http_status'] === 0 && $s->runs[0]['error'] !== null, $s->runs[0]['error'] ?? '');

// 403: не повторять, выключить
[$s, $c] = $mk(['/403', '/feed/1']);
$st = $c->round();
$hits403 = (int)@file_get_contents(sys_get_temp_dir() . "/hhtest-$tag.cnt" . md5('/403'));
$check('9  403: один запрос, лента выключена, в журнале 403, остальные обойдены', $hits403 === 1 && !$s->feeds[1]['enabled'] && $s->runs[0]['http_status'] === 403 && $st['ok'] === 1);
$st = $c->round();
$check('9b выключенная лента больше не обходится', $st['feeds'] === 1);

// 429
[$s, $c] = $mk(['/429-twice']);
$st = $c->round();
$check('10 429 дважды, потом успех: паузы 10 и 20 с', $st['ok'] === 1 && $sleeps === [10.0, 20.0], json_encode($sleeps));
[$s, $c] = $mk(['/429-always']);
$st = $c->round();
$n429 = (int)file_get_contents(sys_get_temp_dir() . "/hhtest-$tag.cnt" . md5('/429-always'));
$check('10b 429 всегда: ровно 3 попытки, ошибка в журнале', $n429 === 3 && $st['errors'] === 1 && $s->runs[0]['http_status'] === 429, $s->runs[0]['error']);

// три ошибки подряд
[$s, $c] = $mk(['/500?a=1', '/500?a=2', '/500?a=3', '/feed/1', '/feed/2']);
$st = $c->round();
$check('11 три ошибки подряд: обход прекращён, 4-я и 5-я не тронуты', $st['aborted'] && count($s->runs) === 3 && $st['feeds'] === 3);
[$s, $c] = $mk(['/500?a=1', '/500?a=2', '/feed/1', '/500?a=3', '/500?a=4', '/feed/2']);
$st = $c->round();
$check('11b ошибки не подряд счёт не копят', !$st['aborted'] && $st['ok'] === 2 && $st['errors'] === 4);

// HTML вместо ленты
[$s, $c] = $mk(['/html']);
$st = $c->round();
$check('13 200 с HTML: ошибка разбора в журнале, ничего не записано', $st['errors'] === 1 && count($s->vacancies) === 0 && str_starts_with($s->runs[0]['error'], 'разбор'));

// детектор потерь
[$s, $c] = $mk(['/swap']);
$c->round(); $c->round();
$check('14 детектор: второй заход, все 20 новые для ленты → all_new, не first_visit', $s->runs[1]['all_new'] && !$s->runs[1]['first_visit'] && $s->runs[1]['new_hits'] === 20);

// элемент без id
[$s, $c] = $mk(['/noid']);
$c->round();
$check('16 элемент без id пропущен, запись об этом в журнале', count($s->vacancies) === 1 && $s->runs[0]['items_count'] === 2 && str_contains((string)$s->runs[0]['error'], 'без id'));

echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "\nПРОВАЛОВ: $fails\n";
exit($fails === 0 ? 0 : 1);
