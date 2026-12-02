<?php
declare(strict_types=1);
// Использование: php bin/cli.php <команда> — см. README.
require __DIR__ . '/../src/bootstrap.php';

const USAGE = <<<'TXT'
Команды:
  import <файл|->         залить ленты из файла со ссылками поиска (- = stdin)
  crawl                   обойти все включённые ленты один раз и выйти
  daemon                  обход сразу при старте, затем днём каждые INTERVAL_MINUTES, ночью каждые NIGHT_INTERVAL_MINUTES
  desc-daemon             быстрый цикл подтягивания описаний по запросам из веба (отдельный процесс)
  desc-once               один шаг того же цикла и выход (для ручной проверки)
  migrate                 применить schema.sql и выйти
  new [--peek] [--all]    новые вакансии с прошлого вызова, склеенные по «работодатель+название», без помеченных
                          (--peek не сдвигает курсор, --all не прячет помеченные)
  rules-import <файл> [--if-empty]   залить правила-метки (файл проверяется целиком, при ошибке не пишется ничего)
  rules-export            вывести правила в формате файла
  rules-stats             сколько вакансий под каждой меткой по всей базе
  window <id|ссылка>      замерить окно ленты (в базу ничего не пишет)

TXT;

$env = getenv() + $_ENV;
$schema = $env['SCHEMA_PATH'] ?? __DIR__ . '/../schema.sql';
$log = static function (string $m): void {
    fwrite(STDOUT, date('c') . ' ' . $m . "\n");
};
$userAgent = trim((string)($env['HTTP_USER_AGENT'] ?? ''));
$http = new Http($userAgent !== '' ? $userAgent : Http::DEFAULT_USER_AGENT);
$crawlerCfg = [
    'pause'      => (float)($env['REQUEST_PAUSE_SECONDS'] ?? 1),
    'retry_base' => (int)($env['RETRY_BASE_SECONDS'] ?? 10),
];

$cmd = $argv[1] ?? '';
try {
    switch ($cmd) {
        case 'import':
            $path = $argv[2] ?? '';
            $text = $path === '-' ? stream_get_contents(STDIN) : @file_get_contents($path);
            if ($path === '' || $text === false) {
                fwrite(STDERR, "нужен файл со ссылками или -\n");
                exit(2);
            }
            $store = PdoStore::connect($env, $schema);
            $res = FeedImporter::run($store, explode("\n", $text));
            $res['linked'] = FeedLinker::sync($store);
            echo "добавлено лент: {$res['added']}, уже были: {$res['skipped']}, связей родитель-подмножество изменено: {$res['linked']}, ошибок: " . count($res['errors']) . "\n";
            foreach ($res['errors'] as $e) {
                echo "  ошибка: $e\n";
            }
            exit($res['errors'] ? 1 : 0);

        case 'crawl':
            $stats = (new Crawler(PdoStore::connect($env, $schema), $http, $crawlerCfg))->round();
            echo json_encode($stats, JSON_UNESCAPED_UNICODE), "\n";
            exit($stats['aborted'] ? 1 : 0);

        case 'daemon':
            try {
                $schedule = Schedule::fromEnv($env);
            } catch (Throwable $e) {
                $log('неверные настройки расписания (' . $e->getMessage() . ') — беру значения по умолчанию');
                $schedule = new Schedule();
            }
            $log(sprintf('старт, день %d мин, ночь %d мин (%s–%s, %s)', $schedule->dayMinutes, $schedule->nightMinutes,
                $schedule->nightStart, $schedule->nightEnd, $schedule->tz));
            while (true) {
                $started = new DateTimeImmutable('now');
                $failed = false;
                try {
                    $store = PdoStore::connect($env, $schema); // каждый круг заново: оборванное соединение не залипает
                    $stats = (new Crawler($store, $http, $crawlerCfg, null, $log))->round();
                    $log('обход: ' . json_encode($stats, JSON_UNESCAPED_UNICODE));
                } catch (Throwable $e) {
                    // База недоступна или иной сбой: демон не падает, повторит через минуту.
                    $log('сбой обхода: ' . $e->getMessage());
                    $failed = true;
                }
                $wait = $schedule->waitSeconds($started, new DateTimeImmutable('now'));
                if ($failed) {
                    $wait = min($wait, 60); // не ждать полный интервал, если не достучались до базы
                }
                $log("следующий обход через $wait с (" . ($schedule->isNight(new DateTimeImmutable('now')) ? 'ночь' : 'день') . ')');
                sleep($wait);
            }

        case 'desc-daemon':
        case 'desc-once':
            $retry = Desc::retrySeconds($env);
            $poll = max(1, (int)($env['DESC_POLL_SECONDS'] ?? 3));
            $pause = max(1.0, (float)($env['DESC_PAUSE_SECONDS'] ?? 2));
            $once = $cmd === 'desc-once';
            if (!Desc::fetchEnabled($env)) {
                if ($once) {
                    echo "подтягивание описаний выключено (FETCH_DESCRIPTIONS)\n";
                    exit(0);
                }
                $log('описания: выключены (FETCH_DESCRIPTIONS не задан), к страницам вакансий не хожу');
                while (true) {
                    sleep(3600);
                }
            }
            $fetcher = null;
            $lastErr = '';
            $log("описания: старт, проверка раз в $poll с, пауза между запросами $pause с, срок запроса " . intdiv($retry, 60) . ' мин');
            while (true) {
                try {
                    // Схему здесь не применяем (её применяют демон и migrate); подключение переживает сбои, переподключаемся только после ошибки.
                    $fetcher ??= new DescFetcher(PdoRepo::connect($env), $http, $retry, $pause, $log);
                    $did = $fetcher->step();
                    $lastErr = '';
                } catch (Throwable $e) {
                    if ($e->getMessage() !== $lastErr) {
                        $log('описания: сбой — ' . $e->getMessage() . ' (повторю через минуту)');
                    }
                    $lastErr = $e->getMessage();
                    $fetcher = null;
                    $did = false;
                    if ($once) {
                        exit(1);
                    }
                    sleep(60);
                    continue;
                }
                if ($once) {
                    echo $did ? "был запрос к hh\n" : "очередь пуста\n";
                    exit(0);
                }
                $did ? usleep((int)($pause * 1_000_000)) : sleep($poll);
            }

        case 'migrate':
            PdoStore::connect($env, $schema);
            echo "схема применена\n";
            exit(0);

        case 'new':
            $store = PdoStore::connect($env, $schema);
            $repo = new PdoRepo($store->pdo());
            $compiled = Rules::compile($repo->rules());
            $rows = $store->newVacancies(!in_array('--peek', $argv, true));
            $groups = Listing::group($rows, $compiled);
            $showAll = in_array('--all', $argv, true);
            $states = $showAll ? [] : $repo->groupStates();
            $byLabel = [];
            $manual = $shown = 0;
            foreach ($groups as $g) {
                if (($states[$g['ek'] . "\0" . $g['tk']] ?? '') === 'hidden') {
                    $manual++;
                } elseif ($g['labels'] && !$showAll) {
                    foreach ($g['labels'] as $l) {
                        $byLabel[$l] = ($byLabel[$l] ?? 0) + 1;
                    }
                } else {
                    $shown++;
                    $when = (new DateTimeImmutable('@' . $g['first_ts']))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m H:i');
                    echo $when, ' | ', $g['title'], ' | ', ($g['employer'] ?: '—'), ' | ', implode(', ', $g['cities']), ' | ', ($g['salaries'] ? implode(' / ', $g['salaries']) : 'не указан'),
                        ' | ', implode(' ', array_column($g['links'], 'url')), ' | лент ', $g['feeds'], ': ', implode(', ', $g['feed_names']), "\n";
                }
            }
            arsort($byLabel);
            echo 'новых записей: ', count($rows), ', групп: ', count($groups), ', показано групп: ', $shown, "\n";
            echo 'скрыто (групп; у группы с несколькими метками — в каждой): ';
            echo $byLabel ? implode(', ', array_map(fn($l, $n) => "$l $n", array_keys($byLabel), $byLabel)) : 'ничего';
            echo $manual ? "; вручную $manual" : '', "\n";
            exit(0);

        case 'rules-import':
            $args = array_values(array_filter(array_slice($argv, 2), fn($a) => $a[0] !== '-'));
            $text = @file_get_contents($args[0] ?? '');
            if ($text === false) {
                fwrite(STDERR, "нужен файл с правилами\n");
                exit(2);
            }
            $parsed = Rules::parseFile($text);
            if ($parsed['errors']) {
                fwrite(STDERR, "файл отклонён целиком, в базу ничего не записано:\n  " . implode("\n  ", $parsed['errors']) . "\n");
                exit(1);
            }
            $repo = new PdoRepo(PdoStore::connect($env, $schema)->pdo());
            if (in_array('--if-empty', $argv, true) && $repo->rules()) {
                echo "правила уже есть, пропуск\n";
                exit(0);
            }
            $res = $repo->importRules($parsed['rules']);
            echo 'правил в файле: ' . count($parsed['rules']) . ", добавлено: {$res['inserted']}, обновлено: {$res['updated']}\n";
            exit(0);

        case 'rules-export':
            $repo = new PdoRepo(PdoStore::connect($env, $schema)->pdo());
            echo "# метка\tполе\tвкл\tрегулярка\n";
            foreach ($repo->rules() as $r) {
                echo "{$r['label']}\t{$r['field']}\t", $r['enabled'] ? 1 : 0, "\t{$r['pattern']}\n";
            }
            exit(0);

        case 'rules-stats':
            $repo = new PdoRepo(PdoStore::connect($env, $schema)->pdo());
            $rules = $repo->rules();
            $st = RuleStats::compute($repo->batches((bool)array_filter($rules, fn($r) => $r['field'] === 'description')), $rules);
            echo "всего вакансий: {$st['total']}, групп «работодатель+название»: {$st['groups']}\n(считается и по выключенным правилам)\n";
            foreach ($rules as $r) {
                printf("  %-20s %-12s %-5s вакансий %-6d групп %d\n", $r['label'], $r['field'], $r['enabled'] ? 'вкл' : 'выкл', $st['rules'][$r['id']]['v'], $st['rules'][$r['id']]['g']);
            }
            echo "по меткам (метка может состоять из нескольких правил):\n";
            foreach ($st['labels'] as $l => $c) {
                printf("  %-20s вакансий %-6d групп %d\n", $l, $c['v'], $c['g']);
            }
            echo "под любую метку: {$st['any']} вакансий, {$st['any_groups']} групп\n";
            exit(0);

        case 'window':
            $arg = $argv[2] ?? '';
            if (ctype_digit($arg)) {
                $feed = PdoStore::connect($env, $schema)->findFeed((int)$arg);
                if ($feed === null) {
                    fwrite(STDERR, "нет ленты #$arg\n");
                    exit(2);
                }
                $url = $feed['url'];
            } else {
                $url = UrlNormalizer::normalize($arg); // можно подать и ссылку обычного поиска
            }
            $res = $http->get($url);
            if ($res['status'] !== 200) {
                fwrite(STDERR, "HTTP {$res['status']} {$res['error']}\n");
                exit(1);
            }
            $items = FeedParser::items($res['body']);
            $recs = array_values(array_filter(array_map([FeedParser::class, 'record'], $items)));
            $w = FeedParser::window($recs, count($items));
            echo "лента: $url\nэлементов: {$w['count']}\n";
            if ($w['span_seconds'] === null) {
                echo "дат публикации нет, окно не посчитать\n";
                exit(0);
            }
            $h = $w['span_seconds'] / 3600;
            printf("самая свежая: %s\nсамая старая: %s\nокно: %s (%.2f ч)\n", $w['newest'], $w['oldest'], gmdate('H:i:s', (int)$w['span_seconds']) . ($h >= 24 ? sprintf(' + %d дн.', intdiv((int)$h, 24)) : ''), $h);
            printf("интервал не больше четверти окна: %d мин (меньше 5 мин — запрос слишком широкий, см. справочник hh-rss.md)\n", max(1, (int)floor($w['span_seconds'] / 4 / 60)));
            exit(0);

        default:
            fwrite(STDERR, USAGE);
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ошибка: ' . $e->getMessage() . "\n");
    exit(1);
}
