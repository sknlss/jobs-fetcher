<?php
declare(strict_types=1);
// Проверки доработок v3 без Postgres: расписание, связи лент, пропуск подмножеств.
// Запуск: php tests/run_checks_v3.php
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/MemoryStore.php';

$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};
$msk = new DateTimeZone('Europe/Moscow');
$at = fn(string $t) => new DateTimeImmutable($t, $msk);

// --- расписание
$sc = new Schedule();
$cases = ['2026-10-20 23:59' => false, '2026-10-21 00:00' => true, '2026-10-21 06:50' => true, '2026-10-21 06:59' => true, '2026-10-21 07:00' => false, '2026-10-21 12:00' => false];
foreach ($cases as $t => $night) {
    $check("ночь в $t МСК = " . ($night ? 'да' : 'нет'), $sc->isNight($at($t)) === $night);
}
$check('день: интервал 900 с', $sc->intervalSeconds($at('2026-10-21 12:00')) === 900);
$check('ночь: интервал 3600 с', $sc->intervalSeconds($at('2026-10-21 03:00')) === 3600);
$check('время в UTC пересчитывается: 21:30 UTC = 00:30 МСК — ночь', $sc->isNight(new DateTimeImmutable('2026-10-20 21:30', new DateTimeZone('UTC'))));
$w = $sc->waitSeconds($at('2026-10-21 06:50'), $at('2026-10-21 06:50:20'));
$check('обход в 06:50 → просыпаемся в 07:00, а не в 07:50', $w === 580, "ждать $w с");
$check('обход в 03:00 (за 5 с) → через ровно час', $sc->waitSeconds($at('2026-10-21 03:00'), $at('2026-10-21 03:00:05')) === 3595);
$check('день: через 15 минут', $sc->waitSeconds($at('2026-10-21 12:00'), $at('2026-10-21 12:00:10')) === 890);
$check('обход дольше интервала → ждать минимум 1 с', $sc->waitSeconds($at('2026-10-21 12:00'), $at('2026-10-21 12:30')) === 1);
$wrap = new Schedule(15, 60, '22:00', '06:00');
$check('ночь через полночь 22:00–06:00: 23:00 да, 05:59 да, 06:00 нет, 21:59 нет',
    $wrap->isNight($at('2026-10-21 23:00')) && $wrap->isNight($at('2026-10-21 05:59')) && !$wrap->isNight($at('2026-10-21 06:00')) && !$wrap->isNight($at('2026-10-21 21:59')));
$check('ночь 22:00–06:00: обход в 23:30 → просыпаемся в 00:30 (час)', $wrap->waitSeconds($at('2026-10-21 23:30'), $at('2026-10-21 23:30')) === 3600);
$check('ночь 22:00–06:00: обход в 05:40 → в 06:00', $wrap->waitSeconds($at('2026-10-21 05:40'), $at('2026-10-21 05:40')) === 1200);
$env = Schedule::fromEnv(['INTERVAL_MINUTES' => '5', 'NIGHT_INTERVAL_MINUTES' => '30', 'NIGHT_START' => '01:00', 'NIGHT_END' => '08:30', 'SCHEDULE_TZ' => 'UTC']);
$check('настройки из окружения', $env->dayMinutes === 5 && $env->nightMinutes === 30 && $env->nightEnd === '08:30' && $env->tz === 'UTC');
$bad = 0;
foreach ([['NIGHT_START' => '25:00'], ['INTERVAL_MINUTES' => '0'], ['SCHEDULE_TZ' => 'Mars/Base'], ['NIGHT_END' => '7']] as $e) {
    try { Schedule::fromEnv($e); } catch (InvalidArgumentException|Exception) { $bad++; }
}
$check('неверные настройки бросают исключение (демон тогда берёт значения по умолчанию)', $bad === 4, "$bad из 4");

// --- связи лент по набору ссылок tests/fixtures/urls.txt: зеркала генерируем отбрасыванием label=with_salary
$lines = array_filter(array_map('trim', file(__DIR__ . '/fixtures/urls.txt')), fn($l) => $l !== '' && $l[0] !== '#');
$urls = array_map(fn($l) => UrlNormalizer::normalize($l), array_values($lines));
$withLabel = array_values(array_filter($urls, fn($u) => str_contains($u, 'label=with_salary')));
$feeds = [];
$id = 0;
foreach ($urls as $u) {
    $feeds[] = ['id' => ++$id, 'url' => $u];
}
$mirrorOf = [];
foreach ($withLabel as $u) {
    $m = preg_replace('/([?&])label=with_salary(&|$)/', '$1', $u, 1);
    $m = rtrim(str_replace('?&', '?', $m), '&');
    $feeds[] = ['id' => ++$id, 'url' => $m];
    $mirrorOf[$id] = array_search($u, $urls, true) + 1; // зеркало → оригинал (то есть ребёнок — оригинал!)
}
$par = FeedLinker::parents($feeds);
$children = array_filter($par, fn($p) => $p !== null);
$check('ссылок с with_salary = числу найденных пар (ребёнок — лента с ярлыком)', count($children) === count($withLabel), count($children) . ' из ' . count($withLabel));
$ok = true;
foreach ($mirrorOf as $mirrorId => $origId) {
    $ok = $ok && $par[$origId] === $mirrorId && $par[$mirrorId] === null;
}
$check('у каждого оригинала родитель — его зеркало без ярлыка; зеркала родителей не имеют', $ok);
$check('ленты без with_salary родителей не имеют', count(array_filter($par, fn($p) => $p === null)) === count($feeds) - count($withLabel));
$one = [['id' => 1, 'url' => 'https://hh.ru/search/vacancy/rss?text=a&label=with_salary&order_by=publication_time']];
$check('с ярлыком, но без пары → без родителя', FeedLinker::parents($one) === [1 => null]);
$twin = [['id' => 1, 'url' => 'https://hh.ru/search/vacancy/rss?text=a&label=not_from_agency&label=with_salary'],
    ['id' => 2, 'url' => 'https://hh.ru/search/vacancy/rss?label=not_from_agency&text=a'],
    ['id' => 3, 'url' => 'https://hh.ru/search/vacancy/rss?text=a']];
$check('порядок параметров не важен; ребёнок отличается ТОЛЬКО ярлыком (лента 3 не родитель)', FeedLinker::parents($twin) === [1 => 2, 2 => null, 3 => null]);

// --- пропуск подмножеств в обходе
$mkSt = function (array $feeds): MemoryStore {
    $st = new MemoryStore();
    foreach ($feeds as $u) { $st->addFeed("f", $u); }
    return $st;
};
$P = 'https://hh.ru/search/vacancy/rss?text=a&order_by=publication_time';
$C = 'https://hh.ru/search/vacancy/rss?text=a&label=with_salary&order_by=publication_time';
$items = fn(array $ids) => array_map(fn($i) => ['pubDate' => 'Tue, 20 Oct 2026 10:00:00 +0300', 'title' => "V$i", 'link' => "https://hh.ru/vacancy/$i", 'guid' => (string)$i, 'description' => 'x'], $ids);
$mkCrawler = function (MemoryStore $st, array $http, array &$sleeps, array &$visits) use ($items) {
    $httpObj = new class($http, $visits) extends Http {
        public function __construct(private array $map, private array &$visits) {}
        public function get(string $url, string $accept = "", int $maxBytes = 0): array {
            $this->visits[] = $url;
            return $this->map[$url] ?? ['status' => 0, 'body' => '', 'error' => 'нет заглушки'];
        }
    };
    $parser = fn(string $b) => json_decode($b, true);
    return new Crawler($st, $httpObj, ['pause' => 1.0, 'retry_base' => 10], function ($s) use (&$sleeps) { $sleeps[] = $s; }, fn($m) => null, $parser);
};
$ok200 = fn(array $it) => ['status' => 200, 'body' => json_encode($it), 'error' => null];
$sleeps = []; $visits = [];

// порядок: ребёнок добавлен первым (id 1), родитель вторым (id 2) → родитель всё равно обходится первым
$st = $mkSt([$C, $P]);
$cr = $mkCrawler($st, [$P => $ok200($items([1, 2])), $C => $ok200($items([1]))], $sleeps, $visits);
$cr->round();
$check('родитель обходится раньше ребёнка, даже если id у ребёнка меньше', $visits === [$P, $C], implode(' ', array_map(fn($u) => strlen($u), $visits)));
$check('связь проставлена автоматически', $st->feeds[1]['parent_id'] === 2 && $st->feeds[2]['parent_id'] === null);
$visits = []; $sleeps = [];
$st2 = $cr->round();
$check('второй круг: родитель 0 новых → ребёнок пропущен (запроса нет)', $visits === [$P] && $st2['skipped'] === 1, json_encode($st2));
$skipRows = array_filter($st->runs, fn($r) => ($r['skipped'] ?? false));
$check('пропуск записан в runs (skipped, без статуса и ошибки)', count($skipRows) === 1 && reset($skipRows)['feed_id'] === 1 && reset($skipRows)['error'] === null);
$check('у пропуска нет паузы: пауза нужна только между запросами (1 запрос → 0 пауз)', $sleeps === []);
$state = json_decode($st->state['last_round'], true);
$check('состояние последнего обхода записано (skipped=1, feeds=1)', $state['skipped'] === 1 && $state['feeds'] === 1 && isset($state['finished_at']));

// у родителя появилась новая → ребёнок обходится
$visits = [];
$cr = $mkCrawler($st, [$P => $ok200($items([1, 2, 3])), $C => $ok200($items([1]))], $sleeps, $visits);
$cr->round();
$check('родитель принёс новое → ребёнок обойдён', $visits === [$P, $C]);

// родитель с ошибкой → ребёнка не пропускать
$st = $mkSt([$P, $C]);
$visits = [];
$cr = $mkCrawler($st, [$P => $ok200($items([1])), $C => $ok200($items([1]))], $sleeps, $visits);
$cr->round();
$visits = [];
$cr = $mkCrawler($st, [$P => ['status' => 502, 'body' => '', 'error' => null], $C => $ok200($items([1]))], $sleeps, $visits);
$r = $cr->round();
$check('родитель ответил 502 → ребёнок обойдён', $visits === [$P, $C] && $r['skipped'] === 0);

// родитель выключен → ребёнка не пропускать
$st->feeds[1]['enabled'] = false;
$visits = [];
$cr = $mkCrawler($st, [$C => $ok200($items([1]))], $sleeps, $visits);
$cr->round();
$check('родитель выключен → ребёнок обойдён', $visits === [$C]);

// ребёнок без успешной истории не пропускается
$st = $mkSt([$P, $C]);
$st->recordSuccess(1, 200, 1, [], null); // у родителя история есть, у ребёнка нет
$visits = [];
$cr = $mkCrawler($st, [$P => $ok200($items([])), $C => $ok200($items([1]))], $sleeps, $visits);
$r = $cr->round();
$check('ребёнок ни разу не обходился → не пропускается, хотя у родителя 0 новых', $visits === [$P, $C] && $r['skipped'] === 0);

// пропуск идёт без запроса и без паузы; ошибка у ребёнка после него считается как обычно
$Pa = 'https://hh.ru/search/vacancy/rss?text=a&order_by=publication_time';
$Ca = 'https://hh.ru/search/vacancy/rss?text=a&label=with_salary&order_by=publication_time';
$Pb = 'https://hh.ru/search/vacancy/rss?text=b&order_by=publication_time';
$Cb = 'https://hh.ru/search/vacancy/rss?text=b&label=with_salary&order_by=publication_time';
$st = $mkSt([$Pa, $Ca, $Pb, $Cb]);
$visits = []; $sleeps = [];
$cr = $mkCrawler($st, [$Pa => $ok200($items([1])), $Ca => $ok200($items([1])), $Pb => $ok200($items([5])), $Cb => $ok200($items([5]))], $sleeps, $visits);
$cr->round();
$visits = []; $sleeps = [];
$cr = $mkCrawler($st, [$Pa => $ok200($items([1])), $Pb => $ok200($items([5, 6])), $Cb => ['status' => 502, 'body' => '', 'error' => null]], $sleeps, $visits);
$r = $cr->round();
$check('круг: Pa (0 новых) → Ca пропущен; Pb (новое) → Cb обойдён и дал 502', $r['skipped'] === 1 && $r['errors'] === 1 && $visits === [$Pa, $Pb, $Cb], json_encode($r));
$check('паузы: между тремя запросами ровно две', count($sleeps) === 2, json_encode($sleeps));

echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ v3 ПРОЙДЕНЫ\n" : "\nПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
