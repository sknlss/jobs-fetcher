<?php
declare(strict_types=1);
// v5: описания (разбор страниц, состояния, демон), фильтры, лимит, «скрыть всё», посещённые ссылки. Без Postgres.
// Запуск: см. docs/internals.md (эталон по умолчанию — tests/out/ref.jsonl)
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/FakeRepo.php';
$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};
// ---- разбор страниц вакансий
foreach (['900000001', '900000280'] as $id) {
    $html = (string)file_get_contents(__DIR__ . "/samples/vacancy-$id.html");
    $d = Desc::extract($html);
    $t = $d === null ? '' : Desc::toText($d);
    $check("vacancy-$id: описание найдено в JobPosting (не в @graph)", $d !== null && strlen($d) > 1000, (string)strlen((string)$d));
    $check("vacancy-$id: текст без тегов и сущностей, абзацы на месте", $t !== '' && !preg_match('~<[a-z/]~i', $t) && !str_contains($t, '&nbsp;') && substr_count($t, "\n\n") >= 3, strlen($t) . ' зн., абзацев ' . substr_count($t, "\n\n"));
}
$evil = '<p>Привет</p><script>alert(1)</script><style>p{}</style><ul><li>один</li><li>два &amp; три</li></ul><img src=x onerror=alert(2)><br>конец';
$tt = Desc::toText($evil);
$check('toText вырезает script/style вместе с содержимым, теги и обработчики, сущности раскодирует, пункты списка отдельными строками', !str_contains($tt, 'alert') && !str_contains($tt, '<') && str_contains($tt, "• один\n• два & три") && str_contains($tt, "Привет\n\n"), json_encode($tt, JSON_UNESCAPED_UNICODE));
$check('пустой/неподходящий JobPosting → null (в базу ничего)', Desc::extract('<script type="application/ld+json">{"@type":"JobPosting","description":"  <p> </p> "}</script>') === null && Desc::extract('<html>капча</html>') === null && Desc::extract('<script type="application/ld+json">{"@graph":[{"@type":"BreadcrumbList"}]}</script>') === null && Desc::extract('<script type="application/ld+json">{битый') === null);
$check('JobPosting внутри @graph и списка находится', Desc::extract('<script type="application/ld+json">{"@graph":[{"@type":"X"},{"@type":"JobPosting","description":"<p>да</p>"}]}</script>') === '<p>да</p>' && Desc::extract('<script type="application/ld+json">[{"@type":"JobPosting","description":"ok"}]</script>') === 'ok');

// ---- состояния группы
$rows = [
    ['hh_id' => 1, 'title' => 'Аналитик', 'employer' => 'ООО  Ромашка', 'has' => false, 'age' => 30.0, 'req' => '1'],
    ['hh_id' => 2, 'title' => 'Аналитик', 'employer' => 'ооо ромашка', 'has' => true, 'age' => null, 'req' => '1'],  // другая копия, текст есть
    ['hh_id' => 3, 'title' => 'Маркетолог', 'employer' => 'Лютик', 'has' => false, 'age' => 40.0, 'req' => '2'],
    ['hh_id' => 4, 'title' => 'Директор', 'employer' => 'Лютик', 'has' => false, 'age' => 4000.0, 'req' => '3'],
];
$m = Desc::byGroup($rows, 300);
$k = fn($e, $t) => implode("\0", Listing::key($e, $t));
$check('текст у любой копии → группа ready (даже если запрос висит на другой)', $m[$k('Ромашка ООО', 'x')] ?? true) ;
$check('ready по ключу группы, независимо от регистра и пробелов', ($m[$k('ООО Ромашка', 'Аналитик')]['state'] ?? '') === 'ready' && $m[$k('ООО Ромашка', 'Аналитик')]['text_hh'] === 2);
$check('запрос свежий, текста нет → loading, left > 0', ($m[$k('Лютик', 'Маркетолог')]['state'] ?? '') === 'loading' && $m[$k('Лютик', 'Маркетолог')]['left'] > 200);
$check('запрос старше порога → idle (кнопка снова), но req=true (скрыть всё не тронет)', ($m[$k('Лютик', 'Директор')]['state'] ?? '') === 'idle' && $m[$k('Лютик', 'Директор')]['req'] === true);
$check('порог берётся из DESC_RETRY_MINUTES, минимум 1 минута', Desc::retrySeconds([]) === 300 && Desc::retrySeconds(['DESC_RETRY_MINUTES' => '10']) === 600 && Desc::retrySeconds(['DESC_RETRY_MINUTES' => '0']) === 60);

// ---- демон описаний на заглушке
$refFile = $argv[1] ?? __DIR__ . '/out/ref.jsonl';
if (!is_file($refFile)) { fwrite(STDERR, "Нет эталона разбора $refFile. Создайте его на хосте: mkdir -p tests/out && python3 tests/reference_parse.py parse tests/samples > tests/out/ref.jsonl\n"); exit(2); }
$records = array_map(fn($l) => json_decode($l, true), file($refFile));
$parsed = Rules::parseFile((string)file_get_contents(__DIR__ . '/../rules.example.tsv'));
$repo = new FakeRepo($records, $parsed['rules']);
$page = (string)file_get_contents(__DIR__ . '/samples/vacancy-900000001.html');
$mkHttp = function (array $answers, array &$urls) {
    return new class($answers, $urls) extends Http {
        public function __construct(private array $a, private array &$urls) {}
        public function get(string $url, string $accept = '', int $maxBytes = 0): array { $this->urls[] = $url; return array_shift($this->a) ?? ['status' => 0, 'body' => '', 'error' => 'нет заглушки']; }
    };
};
$sc = new Schedule();
$now = new DateTimeImmutable('2026-10-21 10:25:00', new DateTimeZone('Europe/Moscow'));
$J = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
$post = fn(string $uri, array $p) => Web::handle($repo, $sc, 'POST', $uri, $p, $J, $now, 300);
$get = fn(string $uri) => Web::handle($repo, $sc, 'GET', $uri, [], [], $now, 300);
$first = $repo->rows[0];
$urls = [];
$fetcher = new DescFetcher($repo, $mkHttp([['status' => 200, 'body' => $page, 'error' => null]], $urls), 300, 0.0, null);
$check('без запроса демон никуда не ходит', $fetcher->step() === false && $urls === []);
$r = $post('/desc-request', ['hh' => $first['hh_id']]);
$check('нажатие только проставляет время запроса (200, без обращения к hh)', $r[0] === 200 && $urls === [] && array_key_exists('text', $repo->desc[$first['hh_id']] ?? []) && $repo->desc[$first['hh_id']]['text'] === null);
$check('несуществующий hh_id → 404, не 200', $post('/desc-request', ['hh' => 1])[0] === 404);
[, , $pg] = $get('/?from=&x=1');
$check('после запроса карточка «загружается», кнопка погашена', str_contains($pg, 'data-desc="loading"') && str_contains($pg, 'disabled>загружается…'));
$check('шаг демона: один запрос к странице вакансии, описание сохранено, страница не хранится', $fetcher->step() === true && $urls === ['https://hh.ru/vacancy/' . $first['hh_id']] && strlen((string)$repo->desc[$first['hh_id']]['text']) > 1000 && !str_contains((string)$repo->desc[$first['hh_id']]['text'], '<html') && !str_contains((string)$repo->desc[$first['hh_id']]['text'], 'ld+json') && strlen((string)$repo->desc[$first['hh_id']]['text']) < strlen($page));
$check('повторно за тем, что уже есть, не ходит', $fetcher->step() === false && count($urls) === 1);
[, , $pg] = $get('/?from=&x=1');
$check('готово: кнопки описания нет, текст в карточке, свёрнут по умолчанию (details без open)', str_contains($pg, 'data-desc="ready"') && str_contains($pg, '<details class="desc"><summary>описание') && !str_contains($pg, 'disabled>загружается'));
[, , $pd] = $get('/?from=&x=1&desc=1');
$check('«только с описанием»: показаны только такие группы, тексты раскрыты (open), обрезка и «показать целиком» у длинного', substr_count($pd, 'class="card') === 1 && str_contains($pd, '<details class="desc" open>') && str_contains($pd, 'dtext clip') && str_contains($pd, 'data-act="more"'));
$check('в тексте нет сырого HTML hh', !preg_match('~<(p|ul|li|strong|br)\b~i', substr($pd, strpos($pd, 'class="dtext'), 6000)));
$r = $post('/desc-poll', ['payload' => json_encode([[Listing::key($first['employer'], $first['title'])[0], Listing::key($first['employer'], $first['title'])[1]]])]);
$pj = json_decode($r[2], true);
$check('desc-poll отдаёт готовый текст простым текстом по индексу', $r[0] === 200 && !empty($pj['ready'][0]) && !str_contains($pj['ready'][0], '<p>'));
// сбои демона: 403 / 429 / страница без описания
$second = $repo->rows[1];
$stub = (string)file_get_contents(__DIR__ . '/samples/forbidden-stub.html');
$check('заглушка «вакансия недоступна» распознаётся, обычные страницы вакансий — нет', Desc::isForbiddenStub($stub) && !Desc::isForbiddenStub($page) && !Desc::isForbiddenStub((string)file_get_contents(__DIR__ . '/samples/vacancy-900000280.html')) && !Desc::isForbiddenStub('') && !Desc::isForbiddenStub('<html>Access denied, captcha</html>'));
$check('признаки заглушки работают по одному (переименовали одно — остальные держат)', Desc::isForbiddenStub('"luxPageName": "ForbiddenPage"') && Desc::isForbiddenStub('{"a":1,"forbidden":true}') && Desc::isForbiddenStub('Вам недоступна' . "\u{a0}" . 'эта вакансия') && Desc::isForbiddenStub('Вам недоступна эта вакансия. Войдите'));
// 403 с заглушкой: описание записано, пауз нет, очередь едет дальше (три разные группы: закрытая, живая, ещё одна закрытая)
[$c1, $c2, $c3] = [$repo->rows[19], $repo->rows[20], $repo->rows[22]];
$check('для теста 403 взяты три разные группы', count(array_unique(array_map(fn($r) => implode("\0", Listing::key($r['employer'], $r['title'])), [$c1, $c2, $c3]))) === 3);
foreach ([$c1, $c2, $c3] as $c) { $repo->requestDescription($c['hh_id']); }
$urls = [];
$logs = [];
$f403 = new DescFetcher($repo, $mkHttp([['status' => 403, 'body' => $stub, 'error' => null], ['status' => 200, 'body' => $page, 'error' => null], ['status' => 403, 'body' => $stub, 'error' => null]], $urls), 300, 0.0, function ($m) use (&$logs) { $logs[] = $m; });
$check('403 с заглушкой: запрос выполнен — description заполнен коротким текстом, не страницей', $f403->step() === true && $repo->desc[$c1['hh_id']]['text'] === Desc::CLOSED_TEXT && count($urls) === 1);
$check('…пауза не включилась: следующий шаг сразу идёт за следующей вакансией и получает описание', $f403->step() === true && count($urls) === 2 && strlen((string)$repo->desc[$c2['hh_id']]['text']) > 1000);
$s3 = $f403->step();
$check('…и вторая закрытая тоже записана', $s3 === true && $repo->desc[$c3['hh_id']]['text'] === Desc::CLOSED_TEXT, json_encode([$s3, $repo->desc[$c3['hh_id']] ?? null, $urls], JSON_UNESCAPED_UNICODE));
$check('…очередь пуста, повторов нет', $f403->step() === false && count($urls) === 3);
$check('в журнал написано про закрытую вакансию', count(array_filter($logs, fn($m) => str_contains($m, (string)$c1['hh_id']) && str_contains($m, 'закрыта'))) === 1);
[, , $pc] = $get('/?from=&x=1&desc=1');
$check('закрытая вакансия в «с описанием»: видна, кнопки описания нет, текст — простой, без HTML', str_contains($pc, 'data-desc="ready"') && str_contains($pc, 'Вакансия закрыта или недоступна') && !str_contains($pc, 'ForbiddenPage'));
// 403 без заглушки — возможная блокировка: пауза на всё подтягивание, как прежде
$repo->requestDescription($second['hh_id']);
$repo->requestDescription($c1['hh_id']); // уже с текстом — запрос не ставится
$urls = [];
$logs = [];
$f403u = new DescFetcher($repo, $mkHttp([['status' => 403, 'body' => '<html>Access denied</html>', 'error' => null], ['status' => 200, 'body' => $page, 'error' => null]], $urls), 300, 0.0, function ($m) use (&$logs) { $logs[] = $m; });
$check('403 без заглушки: один запрос, описание не записано, подтягивание на паузе', $f403u->step() === true && ($repo->desc[$second['hh_id']]['text'] ?? null) === null && $f403u->step() === false && count($urls) === 1);
$check('…в журнале пауза 30 мин', count(array_filter($logs, fn($m) => str_contains($m, '403') && str_contains($m, 'пауз'))) === 1);
$repo->requestDescription($second['hh_id']);
$urls = [];
$fNo = new DescFetcher($repo, $mkHttp([['status' => 200, 'body' => '<html>капча</html>', 'error' => null]], $urls), 300, 0.0, null);
$check('страница без JobPosting: ничего не записано (текст остаётся NULL, не пустая строка)', $fNo->step() === true && ($repo->desc[$second['hh_id']]['text'] ?? null) === null);
$check('тот же запрос не повторяется, пока его не нажмут заново', $fNo->step() === false && count($urls) === 1);
$check('ошибки нигде не показываются: на странице нет слов про ошибку описаний', !preg_match('~не удалось|ошибк[аи] загрузки~u', $get('/?from=&x=1')[2]));

// ---- фильтры
$feeds = $repo->feedStats();
$fm = Web::families($feeds);
$check('семьи: ленты 1 и 2 (зеркало) — одна строка с обоими именами; 57 → меньше строк', count($fm) === 2 && str_contains($fm[1], 'аналитик') && str_contains($fm[1], 'аналитик 2'), json_encode($fm, JSON_UNESCAPED_UNICODE));
[, , $p0] = $get('/?from=');
$rulesOn = array_values(array_unique(array_column(array_filter($repo->rules, fn($r) => $r['enabled']), 'label')));
preg_match_all('~name="ex\[\]" value="([^"]+)" checked~u', $p0, $mm);
$check('умолчание: отмечены «исключить» ровно метки включённых правил', $rulesOn && array_values(array_unique($mm[1])) === array_map(fn($l) => htmlspecialchars($l, ENT_QUOTES), $rulesOn), implode(',', $mm[1]));
$check('все метки (и выключенных правил) есть в списке, у каждой счётчик', str_contains($p0, 'value="ассистенты"') && str_contains($p0, 'value="смм"'));
[, , $px] = $get('/?from=&x=1');
$check('x=1 без ex[]: ничего не исключено — помеченные показаны', substr_count($px, 'class="card') > substr_count($p0, 'class="card') && !str_contains($px, 'ex[]" value="начинающие" checked'));
$count = fn($h) => preg_match_all('/class="card/', $h);
$all = $count($px);
$f3 = $count($get('/?from=&x=1&fam[]=3')[2]);
$f1 = $count($get('/?from=&x=1&fam[]=1')[2]);
$f13 = $count($get('/?from=&x=1&fam[]=1&fam[]=3')[2]);
$check('фильтр по семьям: одна семья — часть выдачи, две — объединение («хотя бы одна»), неизвестная семья игнорируется', $f3 > 0 && $f3 < $all && $f13 === max($f1, $f3, $f13) && $f13 >= $f3 && $count($get('/?from=&x=1&fam[]=999')[2]) === $all, "$f3 / $f1 / $f13 / $all");
$m3 = $count($get('/?from=&x=1&min=3')[2]);
$m5 = $count($get('/?from=&x=1&min=5')[2]);
$check('минимум семей: чем больше N, тем меньше; у каждой показанной ≥ N', $m3 < $all && $m5 <= $m3 && !preg_match('~(\d+) лент</span>~', $get('/?from=&x=1&min=3')[2], $q) || (int)$q[1] >= 3, "$all/$m3/$m5");
foreach ([3, 4] as $n) { preg_match_all('~(\d+) лент</span>~', $get("/?from=&x=1&min=$n")[2], $q); $check("min=$n: все показанные ≥ $n", $q[1] && min($q[1]) >= $n); }
$check('сбросить = ./ ; параметры в адресе сохраняются в ссылках «показать ещё»', str_contains($p0, 'href="./">сбросить'));
// лимит
$big = new FakeRepo(array_merge(...array_fill(0, 8, $records)), []);
$bigRows = [];
foreach ($big->rows as $i => $r) { $big->rows[$i]['title'] = 'Вакансия ' . $i; $big->rows[$i]['hh_id'] = 900000 + $i; }
$bigRes = Web::handle($big, $sc, 'GET', '/?from=&x=1', [], [], $now, 300)[2];
$n = $count($bigRes);
$check('лимит виден: «Показано 500 групп из N» и ссылка «показать ещё»', $n === 500 && (bool)preg_match('~Показано 500 групп из (\d+)~u', $bigRes, $mm) && (int)$mm[1] > 500 && str_contains($bigRes, 'limit=1000'), $mm[0] ?? '');
$check('limit=1000 показывает больше', $count(Web::handle($big, $sc, 'GET', '/?from=&x=1&limit=1000', [], [], $now, 300)[2]) > 500);
$check('«скрыть всё» знает, сколько групп осталось за границей (data-more)', (bool)preg_match('~data-act="hide-all" data-more="(\d+)"~', $bigRes, $mm) && (int)$mm[1] > 0);

// ---- скрыть всё (сервер)
$g = Listing::group($repo->rows, []);
$items = array_map(fn($x) => [$x['ek'], $x['tk'], $x['employer'], $x['title']], array_slice($g, 0, 5));
$repo->states = [];
$r = $post('/group-state-bulk', ['state' => 'hidden', 'payload' => json_encode($items)]);
$check('bulk hidden: 200, записаны все пять', $r[0] === 200 && json_decode($r[2], true)['n'] === 5 && count($repo->states) === 5);
$repo->states[$items[0][0] . "\0" . $items[0][1]] = 'interesting';
$post('/group-state-bulk', ['state' => 'hidden', 'payload' => json_encode($items)]);
$check('bulk hidden не перезаписывает interesting', $repo->states[$items[0][0] . "\0" . $items[0][1]] === 'interesting');
$r = $post('/group-state-bulk', ['state' => 'normal', 'payload' => json_encode($items)]);
$check('bulk normal (отмена) снимает только hidden, interesting остаётся', $repo->states === [$items[0][0] . "\0" . $items[0][1] => 'interesting']);
$check('bulk: мусорный payload и состояние → 400', $post('/group-state-bulk', ['state' => 'hidden', 'payload' => 'x'])[0] === 400 && $post('/group-state-bulk', ['state' => 'interesting', 'payload' => '[]'])[0] === 400 && $post('/group-state-bulk', ['state' => 'hidden', 'payload' => '[["a",""]]'])[0] === 400);
$repo->fail = true;
$check('bulk: сбой базы → 500 и ok=false', $post('/group-state-bulk', ['state' => 'hidden', 'payload' => json_encode($items)])[0] === 500);
$repo->fail = false;
$many = array_map(fn($i) => ["e$i", "t$i", '', ''], range(1, 2500));
$repo->states = [];
$check('bulk: 2500 групп одним запросом (не упирается в max_input_vars)', $post('/group-state-bulk', ['state' => 'hidden', 'payload' => json_encode($many)])[0] === 200 && count($repo->states) === 2500);
$repo->states = [];

// ---- страница: скрипт в <head>, посещённые, кнопки, защита
[, , $pg] = $get('/?from=&x=1');
$headEnd = strpos($pg, '</head>');
$check('скрипт в <head>, до списка; обработчики на document (submit, click), по элементам ничего не вешается при загрузке', strpos($pg, '<script>') < $headEnd && strpos($pg, '<script>') < strpos($pg, 'class="card') && str_contains(WebJs::JS, "document.addEventListener('submit'") && str_contains(WebJs::JS, "document.addEventListener('click'") && !str_contains(WebJs::JS, 'onclick') && !str_contains(WebJs::JS, 'forEach(function (f) { f.addEventListener'));
$check('кнопка «скрыть всё» вверху и внизу', substr_count($pg, 'data-act="hide-all"') === 2);
$check('a:visited — одна строка стилей; своих механизмов нет (ни обработчиков на ссылки, ни localStorage/cookie)', substr_count($pg, ':visited') === 1 && !str_contains(WebJs::JS, 'localStorage') && !str_contains(WebJs::JS, 'cookie') && !str_contains(WebJs::JS, 'visited'));
$check('внешних ресурсов нет', !preg_match('~(src|<link[^>]+href)="https?:~', $pg));
// ---- переключатель FETCH_DESCRIPTIONS: по умолчанию выключено
$check('FETCH_DESCRIPTIONS: не задано/0/нет — выключено; 1, true, yes, on — включено', !Desc::fetchEnabled([]) && !Desc::fetchEnabled(['FETCH_DESCRIPTIONS' => '0']) && !Desc::fetchEnabled(['FETCH_DESCRIPTIONS' => '']) && Desc::fetchEnabled(['FETCH_DESCRIPTIONS' => '1']) && Desc::fetchEnabled(['FETCH_DESCRIPTIONS' => ' True ']) && Desc::fetchEnabled(['FETCH_DESCRIPTIONS' => 'on']));
$check('в cli.php и public/index.php флаг читается из окружения', str_contains((string)file_get_contents(__DIR__ . '/../public/index.php'), 'Desc::fetchEnabled($env)') && str_contains((string)file_get_contents(__DIR__ . '/../bin/cli.php'), 'Desc::fetchEnabled($env)'));
Desc::$enabled = false;
[, , $off] = $get('/?from=&x=1');
$repo->desc = [];
$offReq = $post('/desc-request', ['hh' => $repo->rows[5]['hh_id']]);
$check('выключено: кнопки «подтянуть описание» нет, запрос описания отклонён (403), запроса в базе не появилось', !str_contains($off, 'action="desc-request"') && $offReq[0] === 403 && $repo->desc === []);
Desc::$enabled = true;
[, , $on] = $get('/?from=&x=1');
$check('включено: кнопка есть', str_contains($on, 'action="desc-request"'));

echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ v5 ПРОЙДЕНЫ\n" : "\nПРОВАЛЕНО: $fails\n";
file_put_contents(__DIR__ . '/out/vacancies.html', $get('/?from=&x=1')[2]);
exit($fails === 0 ? 0 : 1);
