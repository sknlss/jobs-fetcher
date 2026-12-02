<?php
declare(strict_types=1);
// Страницы на FakeRepo: проверки + статические html для просмотра глазами (tests/out/*.html).
// Запуск: см. docs/internals.md (эталон по умолчанию — tests/out/ref.jsonl)
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/FakeRepo.php';
$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};
$refFile = $argv[1] ?? __DIR__ . '/out/ref.jsonl';
if (!is_file($refFile)) { fwrite(STDERR, "Нет эталона разбора $refFile. Создайте его на хосте: mkdir -p tests/out && python3 tests/reference_parse.py parse tests/samples > tests/out/ref.jsonl\n"); exit(2); }
$records = array_map(fn($l) => json_decode($l, true), file($refFile));
$records[0]['title'] = 'Аналитик <script>alert(1)</script>';
$records[0]['url'] = 'javascript:alert(1)';
$parsed = Rules::parseFile((string)file_get_contents(__DIR__ . '/../rules.example.tsv'));
$repo = new FakeRepo($records, $parsed['rules']);
$sc = new Schedule();
$now = new DateTimeImmutable('2026-10-21 10:25:00', new DateTimeZone('Europe/Moscow'));
$get = fn(string $uri) => Web::handle($repo, $sc, 'GET', $uri, [], [], $now);
$post = fn(string $uri, array $p, array $srv = []) => Web::handle($repo, $sc, 'POST', $uri, $p, $srv, $now);

[$s, , $html] = $get('/?from=');
$check('главная отдаёт 200', $s === 200 && str_contains($html, 'Вакансии'));
$check('XSS: <script> в названии экранирован', !str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;'));
$check('ссылка javascript: не попадает в href', !str_contains($html, 'javascript:'));
preg_match_all('/class="card/', $html, $m);
preg_match_all('/hh\.ru\/vacancy\/(\d+)/', $html, $ids);
$shownIds = count(array_unique($ids[1]));
$check('по умолчанию помеченные метками спрятаны, непомеченные видны', $m[0] && !str_contains($html, 'Младший контент-маркетолог') && str_contains($html, 'Системный администратор'));
[, , $all] = $get('/?from=&' . http_build_query(['x' => 1]));
preg_match_all('/hh\.ru\/vacancy\/(\d+)/', $all, $ids2);
$check('включили метки → помеченные появились, все ссылки на месте', str_contains($all, 'Младший контент-маркетолог') && count(array_unique($ids2[1])) > $shownIds, "$shownIds → " . count(array_unique($ids2[1])));
$check('в строке: лент, города, ссылки группы (details)', str_contains($all, ' лент</span>') && str_contains($all, '<details>'));
$check('у каждой карточки кнопка «скрыть»', substr_count($all, '>скрыть</button>') === substr_count($all, 'class="card'));

// скрытие: группа целиком
$g = Listing::group($repo->rows, []);
$multi = array_values(array_filter($g, fn($x) => $x['n'] > 1))[0];
$key = $multi['ek'] . "\0" . $multi['tk'];
$P = ['ek' => $multi['ek'], 'tk' => $multi['tk'], 'e' => $multi['employer'], 't' => $multi['title']];
$r = $post('/group-state', $P + ['state' => 'hidden', 'back' => './?from=&show%5B%5D=x']);
$check('без JS: POST group-state → 303, Location относительный, состояние hidden записано', $r[0] === 303 && $r[1]['Location'] === './?from=&show%5B%5D=x' && ($repo->states[$key] ?? '') === 'hidden');
[, , $after] = $get('/?from=');
$gone = true;
foreach ($multi['links'] as $l) { $gone = $gone && !str_contains($after, 'vacancy/' . $l['hh_id'] . '"'); }
$check('скрытая группа исчезла целиком: ни одной из ' . $multi['n'] . ' ссылок записей в выдаче', $gone);
$check('счётчик скрытых вручную показан', str_contains($after, 'id="manual-count">1</b>'));
[, , $withHidden] = $get('/?from=&hidden=1&' . http_build_query(['x' => 1]));
$check('«показать скрытые» возвращает группу с кнопкой «вернуть» (state=normal в форме), приглушённую', str_contains($withHidden, '>вернуть</button>') && str_contains($withHidden, self_h($multi['title'])) && str_contains($withHidden, 'class="card dim" data-state="hidden"'));
$check('cross-site отвергается (и в JSON-режиме)', $post('/group-state', $P + ['state' => 'normal'], ['HTTP_SEC_FETCH_SITE' => 'cross-site'])[0] === 403 && $post('/group-state', $P + ['state' => 'normal'], ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ACCEPT' => 'application/json'])[0] === 403 && count($repo->states) === 1);
$check('свой сайт (same-origin) проходит', $post('/group-state', ['ek' => 'a', 'tk' => 'b', 'state' => 'hidden'], ['HTTP_SEC_FETCH_SITE' => 'same-origin'])[0] === 303);
$r = $post('/group-state', ['ek' => 'a', 'tk' => 'c', 'state' => 'hidden', 'back' => '//evil.example/']);
$check('back вида //хост, абсолютный и с / в начале отбрасывается → ./', $r[1]['Location'] === './' && $post('/group-state', ['ek' => 'a', 'tk' => 'c', 'state' => 'hidden', 'back' => 'https://evil.example/'])[1]['Location'] === './' && $post('/group-state', ['ek' => 'a', 'tk' => 'c', 'state' => 'hidden', 'back' => '/feeds'])[1]['Location'] === './');
$r = $post('/group-state', $P + ['state' => 'normal']);
$check('state=normal снимает отметку (строка удалена)', $r[0] === 303 && !isset($repo->states[$key]));
$check('неверное состояние → 400, ничего не записано', $post('/group-state', $P + ['state' => 'bogus'])[0] === 400 && !isset($repo->states[$key]));

// состояние «интересная»: структура держит, в выдаче видна, скрытой не считается
$post('/group-state', $P + ['state' => 'interesting']);
[, , $vi] = $get('/?from=');
$check('interesting сохраняется, группа видна и не входит в счётчик скрытых', ($repo->states[$key] ?? '') === 'interesting' && str_contains($vi, self_h($multi['title'])) && str_contains($vi, 'id="manual-count">0</b>') && str_contains($vi, 'data-state="interesting"'));
$check('кнопки «интересно» в интерфейсе нет', !str_contains($vi, 'интересно<') && !str_contains($vi, '>интересная<'));
$post('/group-state', $P + ['state' => 'normal']);

// JSON-режим (fetch): 200 {"ok":true}, сбой — не 2xx и {"ok":false}
$J = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
$r = $post('/group-state', $P + ['state' => 'hidden'], $J);
$check('JSON: 200 и {"ok":true}, состояние записано', $r[0] === 200 && json_decode($r[2], true) === ['ok' => true] && ($repo->states[$key] ?? '') === 'hidden' && str_starts_with($r[1]['Content-Type'] ?? '', 'application/json'));
$repo->fail = true;
$r = $post('/group-state', $P + ['state' => 'normal'], $J);
$check('JSON: база упала → 500 и {"ok":false,"error":…}', $r[0] === 500 && (json_decode($r[2], true)['ok'] ?? null) === false && !empty(json_decode($r[2], true)['error']));
$r = $post('/feed-toggle', ['id' => 1, 'to' => '0'], $J);
$check('JSON: сбой переключателя ленты тоже не 2xx', $r[0] === 500 && (json_decode($r[2], true)['ok'] ?? null) === false);
$r = $post('/rule-toggle', ['id' => 1, 'to' => '0'], $J);
$check('JSON: сбой переключателя правила тоже не 2xx', $r[0] === 500);
$repo->fail = false;
$check('JSON: неверное состояние → 400 с JSON', $post('/group-state', $P + ['state' => 'x'], $J)[0] === 400 && (json_decode($post('/group-state', $P + ['state' => 'x'], $J)[2], true)['ok'] ?? null) === false);
$post('/group-state', $P + ['state' => 'normal'], $J);
$check('JSON: возврат (normal) снимает отметку', !isset($repo->states[$key]));

// страницы под префиксом и все адреса относительные
$check('под префиксом /jobs/ и /jobs/feeds те же страницы', $get('/jobs/?from=')[0] === 200 && $get('/jobs/feeds')[0] === 200 && str_contains($get('/jobs/feeds')[2], 'Правила-метки'));
[, , $fp0] = $get('/feeds');
$abs = [];
foreach ([$all, $fp0] as $page) { preg_match_all('~(?:href|action)="(/[^"]*)"~', $page, $mm); $abs = array_merge($abs, $mm[1]); }
$check('в href/action нет абсолютных путей (работает под любым префиксом)', $abs === [], implode(',', array_unique($abs)));
$check('форма скрытия: action относительный, у каждой карточки форма и JS', substr_count($all, 'action="group-state"') === substr_count($all, 'class="card') && str_contains($all, '<script>') && str_contains($all, "fetch(url"));
$check('баннер ошибки на месте и не пропадает сам', str_contains($all, 'id="err"') && !str_contains($all, 'setTimeout(function () { banner'));
$check('внешних ресурсов нет (http в src/link/@import)', !preg_match('~(src|<link[^>]+href)="https?:~', $all) && !str_contains($all, '@import'));
$idx = (string)file_get_contents(__DIR__ . '/../public/index.php');
$check("CSP разрешает fetch только на свой адрес (connect-src 'self') и ничего внешнего", str_contains($idx, "connect-src 'self'") && str_contains($idx, "default-src 'none'"));

// число лент = семьи: оригинал (2) и зеркало (1) — одна
$mk = fn($id, $fam) => ['id' => $id, 'hh_id' => $id, 'first_seen_at' => '2026-10-21 10:00:00+00', 'title' => "T$id", 'employer' => 'E', 'region' => 'Москва', 'url' => 'u', 'feed_ids' => '1,2', 'family_ids' => $fam];
$fam = Listing::group([$mk(1, '1'), $mk(2, '1,5')], []);
$byTitle = array_column($fam, 'feeds', 'title');
$check('вакансия в родителе и ребёнке (одна семья) — 1 лента; в семье и в чужой ленте — 2', $byTitle['T1'] === 1 && $byTitle['T2'] === 2, json_encode($byTitle));
$check('Listing без family_ids отказывается работать (нет тихого отката на feed_ids)', (function () {
    try { Listing::group([['id' => 1, 'hh_id' => 1, 'title' => 'a', 'employer' => 'b', 'feed_ids' => '1,2', 'url' => 'u']], []); return false; } catch (InvalidArgumentException) { return true; }
})());
$check('в выдаче сумма лент семейная: зеркало не удваивает', max(array_column(Listing::group($repo->rows, []), 'feeds')) <= 5);

// фильтр по дате появления
[, , $d1] = $get('/?from=2026-10-22');
$check('фильтр «с 22.10»: данных нет → пусто', str_contains($d1, 'Ничего не показано'));
[, , $d2] = $get('/?from=2026-10-21&to=2026-10-21');
$check('фильтр «21.10»: данные есть', str_contains($d2, 'class="card'));

// ленты
[$s, , $fp] = $get('/feeds');
$check('страница лент: 200, таблица, правила, состояние', $s === 200 && str_contains($fp, '<h2>Ленты</h2>') && str_contains($fp, 'Правила-метки') && str_contains($fp, '<h2>Состояние</h2>'));
$check('состояние внизу страницы лент (после таблицы правил)', strpos($fp, '<h2>Состояние</h2>') > strpos($fp, 'Правила-метки'));
$check('в строке ленты: подмножество, причина выключения, имя экранировано', str_contains($fp, 'подмножество #1') && str_contains($fp, 'HTTP 403') && str_contains($fp, 'n8n &lt;b&gt;x'));
$check('сборщик свежий (обход 10:20, сейчас 10:25) → тревоги нет', !str_contains($fp, 'Сборщик, похоже'));
$late = Web::handle($repo, $sc, 'GET', '/feeds', [], [], new DateTimeImmutable('2026-10-21 14:00', new DateTimeZone('Europe/Moscow')));
$check('обхода не было 3,5 часа → тревога «сборщик стоит»', str_contains($late[2], 'Сборщик, похоже'));
$post('/feed-toggle', ['id' => 3, 'to' => '1']);
$post('/rule-toggle', ['id' => 9, 'to' => '1']);
$check('переключатели: лента 3 включена, правило 9 включено', $repo->feeds[2]['enabled'] === true && $repo->rules[8]['enabled'] === true);
$check('счётчики правил посчитаны («начинающие» ≥ 1 в таблице правил)', (bool)preg_match('~начинающие</td><td>title</td>.*?<td>(\d+)</td><td>(\d+)</td>~s', $fp, $mm) && (int)$mm[1] >= 4, json_encode($mm ?? []));
$check('404 и неизвестный POST', $get('/nope')[0] === 404 && $post('/zzz', [])[0] === 404);

// JSON-адрес: те же отборы, что в интерфейсе, и только чтение
$jget = fn(string $q) => Web::handle($repo, $sc, 'GET', '/vacancies.json' . $q, [], [], $now);
$htmlTitles = fn(string $h) => array_map(fn($t) => html_entity_decode($t, ENT_QUOTES), preg_match_all('~class="title" href="[^"]*"[^>]*>(.*?)</a>~s', $h, $mm) ? $mm[1] : []);
$qs = ['?from=', '?from=&x=1', '?from=&hidden=1', '?from=&min=2', '?from=&limit=5', '?from=&x=1&' . http_build_query(['ex' => ['смм']]), '?from=&' . http_build_query(['fam' => [1]]), '?from=2026-10-22', '?from=&desc=1'];
$bad = [];
foreach ($qs as $q) {
    [$js, $jh, $jb] = $jget($q);
    $j = json_decode($jb, true);
    $page = $get('/' . $q)[2];
    $same = $js === 200 && is_array($j) && $j['ok'] === true && array_column($j['items'], 'title') === $htmlTitles($page);
    preg_match('~Показано (\d+) [^ ]+ из (\d+)~u', $page, $pm);
    $same = $same && (int)($pm[1] ?? -1) === $j['shown'] && (int)($pm[2] ?? -1) === $j['total'];
    if (!$same) { $bad[] = $q; }
}
$check('JSON: порядок и состав групп, «показано N из M» совпадают со страницей на ' . count($qs) . ' наборах параметров', !$bad, implode(' | ', $bad));
[$js, $jh, $jb] = $jget('?from=');
$j = json_decode($jb, true);
$check('JSON: Content-Type, ключи группы, ссылки только http(s)', str_starts_with($jh['Content-Type'], 'application/json') && count($j['items']) > 0
    && array_keys($j['items'][0]) === ['title', 'employer', 'cities', 'salaries', 'labels', 'feeds', 'feed_names', 'first_seen', 'last_new', 'state', 'description', 'vacancies']
    && !str_contains($jb, 'javascript:'), implode(',', array_keys($j['items'][0] ?? [])));
$before = [$repo->states, $repo->feeds, $repo->rules];
$codes = [];
foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $mth) {
    $r = Web::handle($repo, $sc, $mth, '/vacancies.json', ['state' => 'hidden', 'tk' => 'x', 'id' => 1, 'to' => '0'], [], $now);
    $codes[] = $r[0] . ($r[1]['Allow'] ?? '');
}
$check('JSON: POST/PUT/PATCH/DELETE → 405, состояние не изменилось', $codes === array_fill(0, 4, '405GET, HEAD') && $before === [$repo->states, $repo->feeds, $repo->rules], implode(',', $codes));
$check('JSON: HEAD разрешён', Web::handle($repo, $sc, 'HEAD', '/vacancies.json', [], [], $now)[0] === 200);
$check('JSON: под префиксом /jobs/ работает так же', Web::handle($repo, $sc, 'GET', '/jobs/vacancies.json?from=', [], [], $now)[0] === 200);

$broken = new class([], []) extends FakeRepo { public function feedStats(): array { throw new RuntimeException('boom'); } };
$rb = Web::handle($broken, $sc, 'GET', '/vacancies.json', [], [], $now);
$check('JSON: сбой базы на GET → 500 и JSON, а не HTML', $rb[0] === 500 && json_decode($rb[2], true)['ok'] === false && str_starts_with($rb[1]['Content-Type'], 'application/json') && !str_contains($rb[2], 'boom'));

@mkdir(__DIR__ . '/out');
file_put_contents(__DIR__ . '/out/vacancies.html', $all);
file_put_contents(__DIR__ . '/out/feeds.html', $fp);
echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ САЙТА ПРОЙДЕНЫ\n" : "\nПРОВАЛЕНО: $fails\n";
function self_h(string $s): string { return Web::h($s); }
exit($fails === 0 ? 0 : 1);
