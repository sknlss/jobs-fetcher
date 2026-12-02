<?php
declare(strict_types=1);

/** Полные описания вакансий: разбор страницы hh, превращение в безопасный текст, состояние группы. Без обращений к базе и сети. */
final class Desc
{
    /**
     * Включено ли подтягивание описаний со страниц вакансий (переменная FETCH_DESCRIPTIONS, по умолчанию выключено).
     * Веб читает статический флаг: public/index.php выставляет его из окружения; в тестах по умолчанию true.
     */
    public static bool $enabled = true;

    public static function fetchEnabled(array $env): bool
    {
        return in_array(strtolower(trim((string)($env['FETCH_DESCRIPTIONS'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
    }

    /** Сколько секунд запрос «ждёт подгрузки»; потом считаем, что не вышло, и кнопка снова активна. Один источник для веба и демона. */
    public static function retrySeconds(array $env): int
    {
        return max(60, (int)($env['DESC_RETRY_MINUTES'] ?? 5) * 60);
    }

    /** Текст, который кладём в description закрытой вакансии: запрос считается выполненным, кнопка гаснет. */
    public const CLOSED_TEXT = 'Вакансия закрыта или недоступна без входа: hh отдаёт заглушку «Вам недоступна эта вакансия» (HTTP 403).';

    /**
     * 403 — заглушка «вакансия недоступна» (постоянный ответ), а не блокировка нас?
     * Признаки взяты из настоящего ответа hh (22.10.2026), по структуре, а не по тексту вёрстки:
     *  1) в глобальных переменных страницы "luxPageName": "ForbiddenPage" — имя страницы-заглушки;
     *  2) в состоянии страницы "forbidden":true;
     *  3) запасной — сама фраза «Вам недоступна эта вакансия» (на случай, если переименуют 1 и 2).
     * Хватает любого одного. Нет ни одного — это неизвестный 403, считаем возможной блокировкой.
     * На нормальных страницах вакансии (tests/samples/vacancy-*.html) ни одного признака нет.
     */
    public static function isForbiddenStub(string $body): bool
    {
        $body = str_replace('&nbsp;', ' ', $body);
        return preg_match('~"luxPageName"\s*:\s*"ForbiddenPage"~', $body) === 1
            || preg_match('~"forbidden"\s*:\s*true~', $body) === 1
            || preg_match('~Вам\s+недоступна\s+эта\s+вакансия~u', $body) === 1;
    }

    /**
     * Описание из блока ld+json со схемой JobPosting. Страницу дальше не храним.
     * null — блока нет, описание пустое или страница не та (капча, архив): в базу ничего не пишем, никогда не пустую строку.
     */
    public static function extract(string $html): ?string
    {
        $pos = 0;
        while (($a = stripos($html, '<script', $pos)) !== false) {
            $end = strpos($html, '>', $a);
            $close = $end === false ? false : stripos($html, '</script>', $end);
            if ($end === false || $close === false) {
                return null;
            }
            $pos = $close + 9;
            if (stripos(substr($html, $a, $end - $a), 'ld+json') === false) {
                continue;
            }
            $json = json_decode(trim(substr($html, $end + 1, $close - $end - 1)), true);
            foreach (self::nodes($json) as $node) {
                if (($node['@type'] ?? null) === 'JobPosting' && is_string($node['description'] ?? null)) {
                    $d = trim($node['description']);
                    if (self::toText($d) !== '') {
                        return $d;
                    }
                }
            }
        }
        return null;
    }

    /** @return list<array> узлы документа: сам объект, элементы списка, @graph */
    private static function nodes(mixed $j): array
    {
        if (!is_array($j)) {
            return [];
        }
        if (array_is_list($j)) {
            return array_merge(...array_map([self::class, 'nodes'], $j) ?: [[]]);
        }
        return array_merge([$j], self::nodes($j['@graph'] ?? null));
    }

    /** HTML описания → простой текст с абзацами. Результат выводить только через экранирование (h() / textContent). */
    public static function toText(string $html): string
    {
        $t = preg_replace('~<(script|style)\b.*?</\1\s*>~is', '', $html) ?? '';
        $t = preg_replace('~<li\b[^>]*>~i', "\n• ", $t) ?? '';
        $t = preg_replace('~</(p|div|ul|ol|h[1-6]|tr|table|blockquote)\s*>~i', "\n\n", $t) ?? '';
        $t = preg_replace('~<br\s*/?>~i', "\n", $t) ?? '';
        $t = preg_replace('~</li\s*>~i', '', $t) ?? '';
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]/u', ' ', $t) ?? '';
        $t = preg_replace('/[^\S\n]+/u', ' ', $t) ?? '';
        $t = preg_replace('/ ?\n ?/', "\n", $t) ?? '';
        $t = preg_replace('/\n{3,}/', "\n\n", $t) ?? '';
        return trim($t);
    }

    /** Длинный текст показывается обрезанным (~15 строк) с кнопкой «показать целиком». Та же эвристика в JS. */
    public static function isLong(string $text): bool
    {
        return strlen($text) > 1200 || substr_count($text, "\n") >= 15;
    }

    /**
     * Состояние описания по группам. Считается по всей базе, не по периоду на экране: текст мог прийти на копию вне окна дат.
     * @param list<array{hh_id:int,title:?string,employer:?string,has:bool,age:?float}> $rows записи с запросом или текстом (WebRepo::descRows)
     * @return array<string,array{state:string,text_hh:?int,req:bool,left:int}> ключ группы → ready | loading | idle
     *         (req — запрос когда-либо был: такую группу «скрыть всё» не трогает)
     */
    public static function byGroup(array $rows, int $retry): array
    {
        $out = [];
        foreach ($rows as $r) {
            [$ek, $tk] = Listing::key($r['employer'], $r['title']);
            $g = &$out[$ek . "\0" . $tk];
            $g ??= ['state' => 'idle', 'text_hh' => null, 'req' => false, 'left' => 0];
            $g['req'] = true;
            if ($r['has']) {
                $g['state'] = 'ready';
                $g['text_hh'] ??= (int)$r['hh_id'];
            } elseif ($g['state'] !== 'ready' && $r['age'] !== null && $r['age'] < $retry) {
                $g['state'] = 'loading';
                $g['left'] = max($g['left'], (int)ceil($retry - $r['age']));
            }
            unset($g);
        }
        return $out;
    }
}
