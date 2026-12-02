<?php
declare(strict_types=1);

/** Две страницы («Вакансии», «Ленты»), POST-действия и один адрес только для чтения (/vacancies.json). Без авторизации: наружу не публиковать, только за своим прокси с авторизацией или VPN. */
final class Web
{
    private const LIMIT = 500;
    private const TZ = 'Europe/Moscow';

    /**
     * Маршрут — по последнему сегменту пути, поэтому работает и на корне, и под префиксом (/jobs/…), срезает его прокси или нет.
     * Все ссылки и адреса действий относительные; страницы надо открывать со слэшем в конце префикса (/jobs/).
     * @return array{0:int,1:array<string,string>,2:string} статус, заголовки, тело
     */
    public static function handle(WebRepo $repo, Schedule $schedule, string $method, string $uri, array $post = [], array $server = [], ?DateTimeImmutable $now = null, int $descRetry = 300): array
    {
        $now ??= new DateTimeImmutable('now');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $route = basename($path);
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $json = $method === 'POST' && str_contains((string)($server['HTTP_ACCEPT'] ?? ''), 'application/json');
        try {
            if ($route === 'vacancies.json') {
                // Единственный адрес для чужих программ: только чтение, без ключей, любые методы кроме GET/HEAD — 405.
                $jsonHeaders = ['Content-Type' => 'application/json; charset=utf-8'];
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return [405, ['Allow' => 'GET, HEAD'] + $jsonHeaders, self::json(false, 'только чтение: разрешены GET и HEAD')];
                }
                try {
                    return [200, $jsonHeaders, self::vacanciesJson($repo, $query, $now, $descRetry)];
                } catch (Throwable) {
                    return [500, $jsonHeaders, self::json(false, 'ошибка при чтении базы')];
                }
            }
            if ($method === 'POST') {
                // Защита от чужих страниц в браузере владельца: форма с другого сайта несёт Sec-Fetch-Site: cross-site.
                // Origin с Host не сверяем: за обратным прокси Host может прийти адресом бэкенда.
                if (($server['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
                    return [403, [], $json ? self::json(false, 'запрос с чужого сайта') : 'запрос с чужого сайта'];
                }
                return self::post($repo, $route, $post, $json, $descRetry);
            }
            return match ($route) {
                '', 'jobs', 'index.php' => [200, [], self::vacancies($repo, $query, (string)parse_url($uri, PHP_URL_QUERY), $now, $descRetry)],
                'feeds' => [200, [], self::feeds($repo, $schedule, $now)],
                default => [404, [], self::page('Нет такой страницы', '<p>Нет такой страницы.</p>', '')],
            };
        } catch (Throwable $e) {
            if ($json) {
                return [500, [], self::json(false, $e->getMessage())];
            }
            return [500, [], self::page('Ошибка', '<p class="bad">Ошибка: ' . self::h($e->getMessage()) . '</p>', '')];
        }
    }

    private static function json(bool $ok, string $error = ''): string
    {
        return json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string,mixed> $data */
    private static function jsonData(array $data): string
    {
        return json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** payload — JSON одним полем (не массив формы: у PHP max_input_vars = 1000, длинный список молча обрежется). @return list<array>|null */
    private static function payload(array $p): ?array
    {
        $j = json_decode((string)($p['payload'] ?? ''), true);
        return is_array($j) && array_is_list($j) && count($j) <= 5000 ? $j : null;
    }

    /** Без JS — 303 на страницу (относительный адрес); с JS (Accept: application/json) — 200 {"ok":true}, любая ошибка — не 2xx. */
    private static function post(WebRepo $repo, string $route, array $p, bool $json, int $retry): array
    {
        $fail = fn(int $code, string $msg) => [$code, [], $json ? self::json(false, $msg) : $msg];
        $back = (string)($p['back'] ?? '');
        if (!preg_match('~^(\./|feeds)[?#\w=&%+.\[\]-]*$~u', $back)) {
            $back = './';
        }
        $extra = [];
        switch ($route) {
            case 'group-state':
                $ek = (string)($p['ek'] ?? '');
                $tk = (string)($p['tk'] ?? '');
                $state = (string)($p['state'] ?? '');
                if ($tk === '' || !in_array($state, WebRepo::STATES, true)) {
                    return $fail(400, 'нет ключа группы или неверное состояние');
                }
                $repo->setGroupState($ek, $tk, (string)($p['e'] ?? ''), (string)($p['t'] ?? ''), $state);
                break;
            case 'group-state-bulk':
                $items = self::payload($p);
                $state = (string)($p['state'] ?? '');
                if ($items === null || !in_array($state, ['hidden', 'normal'], true)) {
                    return $fail(400, 'нет списка групп или неверное состояние');
                }
                $groups = [];
                foreach ($items as $it) {
                    if (!is_array($it) || count($it) < 2 || !is_string($it[0]) || !is_string($it[1]) || $it[1] === '') {
                        return $fail(400, 'неверный элемент списка групп');
                    }
                    $groups[] = [$it[0], $it[1], (string)($it[2] ?? ''), (string)($it[3] ?? '')];
                }
                $extra = ['n' => $repo->setGroupStates($groups, $state)];
                break;
            case 'desc-request':
                if (!Desc::$enabled) {
                    return $fail(403, 'подтягивание описаний выключено (FETCH_DESCRIPTIONS=1 в .env включает)');
                }
                if (!$repo->requestDescription((int)($p['hh'] ?? 0))) {
                    return $fail(404, 'нет такой вакансии');
                }
                break;
            case 'desc-poll':
                $items = self::payload($p);
                if ($items === null) {
                    return $fail(400, 'нет списка групп');
                }
                $dm = Desc::byGroup($repo->descRows(), $retry);
                $want = [];
                foreach ($items as $i => $it) {
                    if (is_array($it) && count($it) >= 2 && ($dm[(string)$it[0] . "\0" . (string)$it[1]]['state'] ?? '') === 'ready') {
                        $want[$i] = (int)$dm[(string)$it[0] . "\0" . (string)$it[1]]['text_hh'];
                    }
                }
                $texts = $repo->descriptions(array_values($want));
                $ready = [];
                foreach ($want as $i => $hh) {
                    if (isset($texts[$hh]) && ($t = Desc::toText($texts[$hh])) !== '') {
                        $ready[(string)$i] = $t;
                    }
                }
                return [200, ['Content-Type' => 'application/json; charset=utf-8'], self::jsonData(['ready' => (object)$ready])];
            case 'feed-toggle':
                $repo->setFeedEnabled((int)($p['id'] ?? 0), ($p['to'] ?? '') === '1');
                $back = 'feeds';
                break;
            case 'rule-toggle':
                $repo->setRuleEnabled((int)($p['id'] ?? 0), ($p['to'] ?? '') === '1');
                $back = 'feeds#rules';
                break;
            default:
                return $fail(404, 'нет такого действия');
        }
        return $json ? [200, ['Content-Type' => 'application/json; charset=utf-8'], self::jsonData($extra)] : [303, ['Location' => $back], ''];
    }

    /**
     * Семьи лент для фильтра: корень = лента без parent_id (зеркало без with_salary), подмножества входят в его семью.
     * Подпись — все имена семьи, чтобы «аналитик» нашёлся и под «аналитик 2».
     * @return array<int,string> id корня → подпись
     */
    public static function families(array $feeds): array
    {
        $by = [];
        foreach ($feeds as $f) {
            $by[(int)($f['parent_id'] ?: $f['id'])][] = $f;
        }
        ksort($by);
        $out = [];
        foreach ($by as $root => $members) {
            $names = array_map(fn($m) => (string)$m['name'], $members);
            $own = null;
            foreach ($members as $m) {
                if ((int)$m['id'] === $root) {
                    $own = (string)$m['name'];
                }
            }
            $names = array_values(array_unique($names));
            $first = $own ?? $names[0];
            $rest = array_values(array_filter($names, fn($n) => $n !== $first));
            $out[$root] = $first . ($rest ? ' (+ ' . implode(', ', $rest) . ')' : '');
        }
        return $out;
    }

    /**
     * Отбор вакансий по параметрам адреса — общий для страницы и для /vacancies.json, чтобы они не расходились.
     * @return array<string,mixed>
     */
    private static function select(WebRepo $repo, array $q, DateTimeImmutable $now, int $retry): array
    {
        $tz = new DateTimeZone(self::TZ);
        $from = self::date($q['from'] ?? null, $tz) ?? (array_key_exists('from', $q) ? null : $now->setTimezone($tz)->setTime(0, 0)->modify('-7 days'));
        $to = self::date($q['to'] ?? null, $tz)?->modify('+1 day');
        $showHidden = !empty($q['hidden']);
        $onlyDesc = !empty($q['desc']);
        $min = max(0, (int)($q['min'] ?? 0));
        $limit = min(20000, max(500, (int)($q['limit'] ?? 500)));
        $fams = self::families($repo->feedStats());
        $fam = array_values(array_filter(array_map('intval', (array)($q['fam'] ?? [])), fn($i) => isset($fams[$i])));

        // Метки ставятся по всем правилам; «включено» значит «по умолчанию исключается». Галочки в адресе: x=1 + ex[].
        $rules = $repo->rules();
        $compiled = Rules::compile($rules, true);
        $allLabels = array_values(array_unique(array_column($rules, 'label')));
        $defaultEx = array_values(array_unique(array_column(array_filter($rules, fn($r) => $r['enabled']), 'label')));
        $ex = isset($q['x']) ? array_map('strval', (array)($q['ex'] ?? [])) : $defaultEx;

        $groups = Listing::group($repo->rowsBetween($from, $to, (bool)array_filter($compiled, fn($c) => $c['field'] === 'description')), $compiled);
        $states = $repo->groupStates();
        $dm = Desc::byGroup($repo->descRows(), $retry);
        foreach ($groups as &$g) {
            $k = $g['ek'] . "\0" . $g['tk'];
            // Скрыта только группа в состоянии hidden; «интересная» (и любое будущее состояние) остаётся в выдаче.
            $g['state'] = $states[$k] ?? 'normal';
            $g['manual'] = $g['state'] === 'hidden';
            $g['desc'] = $dm[$k] ?? ['state' => 'idle', 'text_hh' => null, 'req' => false, 'left' => 0];
        }
        unset($g);
        $pool = array_values(array_filter($groups, fn($g) => !$g['manual']));
        $manual = count($groups) - count($pool);
        $counts = Listing::labelCounts($pool);

        $visible = [];
        $hiddenByLabel = $hiddenByOther = 0;
        foreach ($groups as $g) {
            if ($g['manual'] && !$showHidden) {
                continue;
            }
            if (array_intersect($g['labels'], $ex)) {
                $hiddenByLabel++;
                continue;
            }
            if (($fam && !array_intersect(array_keys($g['family_ids']), $fam)) || $g['feeds'] < $min || ($onlyDesc && $g['desc']['state'] !== 'ready')) {
                $hiddenByOther++;
                continue;
            }
            $visible[] = $g;
        }
        $total = count($visible);
        $visible = array_slice($visible, 0, $limit);
        $texts = $repo->descriptions(array_values(array_filter(array_map(fn($g) => $g['desc']['state'] === 'ready' ? $g['desc']['text_hh'] : null, $visible))));
        return compact('from', 'showHidden', 'onlyDesc', 'min', 'limit', 'fams', 'fam', 'allLabels', 'ex', 'groups', 'counts', 'manual',
            'hiddenByLabel', 'hiddenByOther', 'total', 'visible', 'texts');
    }

    /** Те же отборы и порядок, что на странице «Вакансии» (параметры адреса те же); формат — в README. */
    private static function vacanciesJson(WebRepo $repo, array $q, DateTimeImmutable $now, int $retry): string
    {
        $s = self::select($repo, $q, $now, $retry);
        $iso = fn(int $ts) => gmdate('Y-m-d\TH:i:s\Z', $ts);
        $items = array_map(fn($g) => [
            'title' => $g['title'],
            'employer' => $g['employer'],
            'cities' => $g['cities'],
            'salaries' => $g['salaries'],
            'labels' => $g['labels'],
            'feeds' => $g['feeds'],
            'feed_names' => $g['feed_names'],
            'first_seen' => $iso($g['first_ts']),
            'last_new' => $iso($g['ts']),
            'state' => $g['state'],
            'description' => $g['desc']['state'] === 'ready' ? 'ready' : 'none',
            'vacancies' => array_map(fn($l) => ['hh_id' => (int)$l['hh_id'], 'city' => $l['city'], 'url' => preg_match('~^https?://~i', (string)$l['url']) ? $l['url'] : null], $g['links']),
        ], $s['visible']);
        return json_encode([
            'ok' => true,
            'period' => ['from' => $s['from']?->format('Y-m-d'), 'to' => ($q['to'] ?? '') !== '' ? (string)$q['to'] : null],
            'groups_in_period' => count($s['groups']),
            'total' => $s['total'],
            'shown' => count($s['visible']),
            'limit' => $s['limit'],
            'excluded_by_labels' => $s['hiddenByLabel'],
            'excluded_by_filters' => $s['hiddenByOther'],
            'hidden_manually' => $s['manual'],
            'excluded_labels' => $s['ex'],
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function vacancies(WebRepo $repo, array $q, string $rawQuery, DateTimeImmutable $now, int $retry): string
    {
        ['from' => $from, 'showHidden' => $showHidden, 'onlyDesc' => $onlyDesc, 'min' => $min, 'limit' => $limit, 'fams' => $fams, 'fam' => $fam,
            'allLabels' => $allLabels, 'ex' => $ex, 'groups' => $groups, 'counts' => $counts, 'manual' => $manual, 'hiddenByLabel' => $hiddenByLabel,
            'hiddenByOther' => $hiddenByOther, 'total' => $total, 'visible' => $visible, 'texts' => $texts] = self::select($repo, $q, $now, $retry);
        $h = '<form method="get" class="filters" id="f"><input type="hidden" name="x" value="1">';
        $h .= '<div>Период (по дате появления, МСК): с <input type="date" name="from" value="' . self::h($from?->format('Y-m-d') ?? '') . '"> по <input type="date" name="to" value="' . self::h($q['to'] ?? '') . '"></div>';
        $h .= '<div><details><summary>Ленты: ' . ($fam ? 'выбрано ' . count($fam) . ' из ' . count($fams) : 'все') . ' (семья = лента и её зеркало)</summary><div class="famlist">';
        foreach ($fams as $id => $name) {
            $h .= '<label><input type="checkbox" name="fam[]" value="' . $id . '"' . (in_array($id, $fam, true) ? ' checked' : '') . '> ' . self::h($name) . '</label>';
        }
        $h .= '</div></details></div><div class="labels">Исключить метки: ';
        foreach ($allLabels as $l) {
            $h .= '<label><input type="checkbox" name="ex[]" value="' . self::h($l) . '"' . (in_array($l, $ex, true) ? ' checked' : '') . '> '
                . self::h($l) . ' <b>' . ($counts[$l] ?? 0) . '</b></label> ';
        }
        $h .= '</div><div>Минимум семей лент: <input type="number" min="0" name="min" value="' . ($min ?: '') . '" placeholder="0" style="width:4em"> '
            . '<label><input type="checkbox" name="desc" value="1"' . ($onlyDesc ? ' checked' : '') . '> только с описанием</label> '
            . '<label><input type="checkbox" name="hidden" value="1"' . ($showHidden ? ' checked' : '') . '> показать скрытые <b id="manual-count">' . $manual . '</b></label></div>'
            . '<div><button>Применить</button> <a href="./">сбросить</a></div></form>';

        $more = $total - count($visible);
        $link = fn(int $l) => './?' . http_build_query(array_merge($q, ['limit' => $l]));
        $h .= '<p class="muted" id="count">Групп «работодатель + название» в периоде: ' . count($groups) . '. <b>Показано ' . count($visible) . ' ' . self::plural(count($visible), 'группа', 'группы', 'групп') . ' из ' . $total . '</b>'
            . ($more > 0 ? '. <a href="' . self::h($link($limit + 500)) . '">показать ещё 500</a> · <a href="' . self::h($link(20000)) . '">показать все</a>' : '')
            . '. Исключено метками: ' . $hiddenByLabel . '; другими фильтрами: ' . $hiddenByOther . '; скрыто вручную: ' . $manual
            . '. Сортировка: по числу семей лент, затем свежее выше. Цифры у меток — группы в периоде.</p>';
        $bar = '<div class="bulkbar"><button type="button" data-act="hide-all" data-more="' . $more . '">скрыть всё на экране</button></div>';
        $h .= '<div id="bulk" class="alert" hidden></div>';
        if ($visible) {
            $h .= $bar;
        }
        foreach ($visible as $g) {
            $h .= self::card($g, './' . ($rawQuery !== '' ? '?' . $rawQuery : ''), $onlyDesc, isset($g['desc']['text_hh'], $texts[$g['desc']['text_hh']]) ? Desc::toText($texts[$g['desc']['text_hh']]) : '');
        }
        if (!$visible) {
            $h .= '<p>Ничего не показано. Смени фильтры или расширь период.</p>';
        } else {
            $h .= $bar;
        }
        return self::page('Вакансии', $h, 'vac', $onlyDesc, $retry);
    }

    private static function plural(int $n, string $a, string $b, string $c): string
    {
        $m = $n % 100;
        $k = $n % 10;
        return ($m > 10 && $m < 20) ? $c : ($k === 1 ? $a : (($k > 1 && $k < 5) ? $b : $c));
    }

    private static function card(array $g, string $back, bool $open, string $text): string
    {
        $first = $g['links'][0];
        $d = $g['desc'];
        $h = '<div class="card' . ($g['manual'] ? ' dim' : '') . '" data-state="' . self::h($g['state']) . '" data-desc="' . $d['state'] . '" data-req="' . ($d['req'] ? '1' : '0') . '" data-left="' . $d['left'] . '"><div class="top">';
        $h .= '<a class="title" href="' . self::url($first['url']) . '" target="_blank" rel="noopener noreferrer">' . self::h($g['title']) . '</a>';
        $h .= '<span class="badge" title="число семей лент (лента и её зеркало — одна)">' . $g['feeds'] . ' лент</span></div>';
        $h .= '<div class="meta">' . self::h($g['employer'] !== '' ? $g['employer'] : '—') . ' · ' . self::h($g['salaries'] ? implode(' / ', $g['salaries']) : 'доход не указан') . '</div>';
        $h .= '<div class="meta">' . self::h(implode(', ', $g['cities'])) . ($g['n'] > 1 ? " · записей: {$g['n']}" : '') . '</div>';
        if ($g['labels']) {
            $h .= '<div class="meta tags">' . self::h(implode(', ', $g['labels'])) . '</div>';
        }
        if ($g['n'] > 1) {
            $h .= '<details><summary>ссылки на hh (' . $g['n'] . ')</summary><ul>';
            foreach ($g['links'] as $l) {
                $h .= '<li><a href="' . self::url($l['url']) . '" target="_blank" rel="noopener noreferrer">' . self::h($l['city'] ?: 'без города') . '</a> · ' . self::h((string)$l['hh_id']) . '</li>';
            }
            $h .= '</ul></details>';
        }
        $h .= '<div class="descbox">';
        if ($d['state'] === 'ready' && $text !== '') {
            $long = Desc::isLong($text);
            $h .= '<details class="desc"' . ($open ? ' open' : '') . '><summary>описание</summary><div class="dtext' . ($long ? ' clip' : '') . '">' . self::h($text) . '</div>'
                . ($long ? '<button type="button" data-act="more">показать целиком</button>' : '') . '</details>';
        }
        $h .= '</div><div class="btns"><form method="post" action="group-state" class="act" data-kind="group"><input type="hidden" name="ek" value="' . self::h($g['ek']) . '"><input type="hidden" name="tk" value="' . self::h($g['tk']) . '">'
            . '<input type="hidden" name="e" value="' . self::h($g['employer']) . '"><input type="hidden" name="t" value="' . self::h($g['title']) . '">'
            . '<input type="hidden" name="back" value="' . self::h($back) . '"><input type="hidden" name="state" value="' . ($g['manual'] ? 'normal' : 'hidden') . '">'
            . '<button>' . ($g['manual'] ? 'вернуть' : 'скрыть') . '</button></form>';
        if ($d['state'] !== 'ready' && Desc::$enabled) {
            $h .= '<form method="post" action="desc-request" class="act" data-kind="desc"><input type="hidden" name="hh" value="' . (int)$first['hh_id'] . '"><input type="hidden" name="back" value="' . self::h($back) . '">'
                . '<button' . ($d['state'] === 'loading' ? ' disabled' : '') . '>' . ($d['state'] === 'loading' ? 'загружается…' : 'подтянуть описание') . '</button></form>';
        }
        return $h . '</div></div>';
    }

    private static function feeds(WebRepo $repo, Schedule $schedule, DateTimeImmutable $now): string
    {
        $st = $repo->status();
        $h = '';
        $round = $st['last_round'];
        $age = $round ? $now->getTimestamp() - (int)strtotime((string)($round['finished_at'] ?? '')) : null;
        $limit = max($schedule->dayMinutes, $schedule->nightMinutes) * 60 * 2 + 300;
        $stale = $age === null || $age > $limit;
        if ($stale) {
            $h .= '<p class="alert">Сборщик, похоже, стоит: ' . ($age === null ? 'обходов ещё не было' : 'последний обход закончился ' . self::ago($age) . ' назад') . '.</p>';
        }
        $h .= '<h2>Ленты</h2><div class="wrap"><table><tr><th>#</th><th>Имя</th><th>Вкл</th><th>Вакансий</th><th>Уникальных</th><th>Последний заход</th><th>Потери</th><th>Ошибки</th><th>Пропуски</th></tr>';
        foreach ($repo->feedStats() as $f) {
            $h .= '<tr class="' . ($f['enabled'] ? '' : 'dim') . '"><td>' . $f['id'] . '</td><td>' . self::h($f['name'])
                . ($f['parent_id'] ? ' <span class="muted">(подмножество #' . $f['parent_id'] . ')</span>' : '')
                . ($f['disabled_reason'] ? '<br><span class="muted">' . self::h($f['disabled_reason']) . '</span>' : '') . '</td>'
                . '<td>' . self::toggle('feed-toggle', $f['id'], $f['enabled'], 'feed') . '</td><td>' . $f['total'] . '</td><td>' . $f['uniq'] . '</td><td>' . self::fmt($f['last_crawled_at']) . '</td>'
                . '<td>' . $f['losses'] . '</td><td>' . $f['errors'] . '</td><td>' . $f['skipped'] . '</td></tr>';
        }
        $h .= '</table></div><p class="muted">Уникальных — вакансии, которых не принесла ни одна другая лента. Потери — заходы «все элементы новые» (не первый заход, ≥ 20 элементов). Ошибки — заходы без ответа или с кодом не 200.</p>';

        $rules = $repo->rules();
        $rs = RuleStats::compute($repo->batches((bool)array_filter($rules, fn($r) => $r['field'] === 'description')), $rules);
        $h .= '<h2 id="rules">Правила-метки</h2><div class="wrap"><table><tr><th>Метка</th><th>Поле</th><th>Вкл</th><th>Вакансий</th><th>Групп</th></tr>';
        foreach ($rules as $r) {
            $c = $rs['rules'][$r['id']] ?? ['v' => 0, 'g' => 0];
            $h .= '<tr class="' . ($r['enabled'] ? '' : 'dim') . '"><td>' . self::h($r['label']) . '</td><td>' . self::h($r['field']) . '</td><td>'
                . self::toggle('rule-toggle', $r['id'], $r['enabled'], 'rule') . '</td><td>' . $c['v'] . '</td><td>' . $c['g'] . '</td></tr>';
        }
        $h .= '</table></div><p class="muted">Считается по всей базе (' . $rs['total'] . ' записей, ' . $rs['groups'] . ' групп), в том числе по выключенным правилам. Хоть под одну метку: '
            . $rs['any'] . ' записей, ' . $rs['any_groups'] . ' групп. Сами регулярки правятся файлом: <code>rules-import</code>.</p>';

        $d = $st['day'];
        $h .= '<h2>Состояние</h2><ul class="state">';
        $h .= '<li>Последний обход: ' . ($round ? self::fmt($round['finished_at'] ?? null) . ' (' . self::ago((int)$age) . ' назад)' : 'не было') . ($round && !empty($round['aborted']) ? ' <b class="bad">прерван: три ошибки подряд</b>' : '') . '</li>';
        if ($round) {
            $h .= '<li>В нём: лент обошли ' . (int)$round['feeds'] . ' из ' . $st['enabled_feeds'] . ' включённых, пропущено ' . (int)($round['skipped'] ?? 0) . ', с ошибкой ' . (int)$round['errors'] . ', новых вакансий ' . (int)$round['new_vacancies'] . '</li>';
        }
        $h .= '<li>За последние сутки: заходов ' . $d['runs'] . ', ошибок ' . $d['errors'] . ', потерь ' . $d['losses'] . ', пропусков ' . $d['skipped'] . ', новых вакансий ' . $st['new_vacancies_day'] . '</li>';
        $h .= '<li>В базе: вакансий ' . $st['vacancies'] . ', лент ' . $st['all_feeds'] . ' (включено ' . $st['enabled_feeds'] . ')</li></ul>';
        return self::page('Ленты', $h, 'feeds');
    }

    private static function toggle(string $action, int $id, bool $on, string $kind): string
    {
        return '<form method="post" action="' . $action . '" class="act" data-kind="' . $kind . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="to" value="' . ($on ? '0' : '1') . '">'
            . '<button class="' . ($on ? 'on' : 'off') . '" title="' . ($on ? 'выключить' : 'включить') . '">' . ($on ? 'вкл' : 'выкл') . '</button></form>';
    }

    private static function page(string $title, string $body, string $active, bool $descMode = false, int $retry = 300): string
    {
        $css = 'body{font:16px/1.4 system-ui,sans-serif;margin:0;padding:0 12px 40px;max-width:980px;margin:auto;color:#222}nav{padding:10px 0;border-bottom:1px solid #ccc;margin-bottom:12px}'
            . 'nav a{margin-right:16px;text-decoration:none;padding:4px 0;color:#06c}nav a.act{font-weight:bold;color:#000;border-bottom:2px solid #000}'
            . '.card a:visited{color:#8e24aa}.card{border:1px solid #ddd;border-radius:6px;padding:8px 10px;margin:8px 0}.card .top{display:flex;gap:8px;justify-content:space-between}.title{font-weight:600;overflow-wrap:anywhere}'
            . '.badge{white-space:nowrap;background:#eef;border-radius:10px;padding:0 8px;font-size:14px;align-self:flex-start}.meta{color:#444;font-size:14px;overflow-wrap:anywhere}.tags{color:#a50}'
            . '.muted{color:#666;font-size:14px}.dim{opacity:.55}.bad,.alert{color:#b00}.alert{border:1px solid #b00;padding:8px;border-radius:6px}'
            . '.filters>div{margin:6px 0}.labels label{display:inline-block;margin-right:12px;white-space:nowrap}'
            . 'form{margin:0}.card form{margin-top:6px}button{font:inherit;padding:2px 10px;cursor:pointer}button.on{background:#cfc}button.off{background:#fcc}'
            . '.wrap{overflow-x:auto}table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid #ddd;padding:4px 8px;text-align:left;vertical-align:top}th{font-size:13px;color:#555}'
            . 'input[type=date]{font:inherit}details{font-size:14px}h2{margin:24px 0 8px}[hidden]{display:none!important}.btns form{display:inline-block;margin:6px 8px 0 0}.descbox{margin-top:6px}.dtext{white-space:pre-line;overflow-wrap:anywhere;font-size:15px;margin:4px 0}.clip{max-height:21em;overflow:hidden}.bulkbar{margin:8px 0}#bulk{position:sticky;top:0;z-index:4;background:#fff;border-color:#080;color:#060}.famlist{columns:2 280px;padding:6px}.famlist label{display:block;font-size:14px}#err{position:sticky;top:0;z-index:5;background:#fff;margin:6px 0}#err button{margin-left:8px}.failed{outline:2px solid #b00}';
        return '<!doctype html><html lang="ru" data-retry="' . $retry . '" data-desc="' . ($descMode ? '1' : '0') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . self::h($title) . ' — jobs</title><style>' . $css . '</style><script>' . WebJs::JS . '</script></head><body>'
            . '<div id="err" class="alert" role="alert" hidden><button type="button" data-act="close-err">закрыть</button></div><nav><a href="./"' . ($active === 'vac' ? ' class="act"' : '') . '>Вакансии</a><a href="feeds"' . ($active === 'feeds' ? ' class="act"' : '') . '>Ленты</a></nav>' . $body . '</body></html>';
    }

    private static function date(?string $s, DateTimeZone $tz): ?DateTimeImmutable
    {
        if ($s === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s, $tz);
        return $d ?: null;
    }

    private static function fmt(?string $ts): string
    {
        if ($ts === null || $ts === '' || ($t = strtotime($ts)) === false) {
            return '—';
        }
        return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(self::TZ))->format('d.m H:i');
    }

    private static function ago(int $s): string
    {
        return $s < 90 ? "$s с" : ($s < 5400 ? intdiv($s, 60) . ' мин' : ($s < 172800 ? round($s / 3600, 1) . ' ч' : intdiv($s, 86400) . ' дн'));
    }

    /** Ссылки только http(s): всё остальное в href не пускаем. */
    private static function url(string $u): string
    {
        return self::h(preg_match('~^https?://~i', $u) ? $u : '#');
    }

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
