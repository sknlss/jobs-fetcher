<?php
declare(strict_types=1);

/**
 * Два слоя, чтобы большую часть можно было проверять без расширения xml:
 *  1) items()  — XML → «сырые» элементы (simplexml);
 *  2) record() — сырой элемент → поля вакансии (только регулярки).
 * Для пробелов везде явный набор [ \t\r\n]: NBSP и U+202F в суммах не трогаем.
 */
final class FeedParser
{
    private const WS = " \t\r\n";

    /**
     * @return list<array{pubDate:string,title:string,link:string,guid:string,description:string}>
     * @throws RuntimeException если пришёл не RSS (например, HTML с капчей)
     */
    public static function items(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string(ltrim($xml, "\xEF\xBB\xBF" . self::WS), 'SimpleXMLElement', LIBXML_NONET);
            if ($doc === false || !isset($doc->channel)) {
                $err = libxml_get_last_error();
                throw new RuntimeException('ответ не RSS' . ($err ? ': ' . trim($err->message) : ': нет <channel>'));
            }
            $out = [];
            foreach ($doc->channel->item as $it) {
                $out[] = [
                    'pubDate'     => (string)$it->pubDate,
                    'title'       => (string)$it->title,
                    'link'        => (string)$it->link,
                    'guid'        => (string)$it->guid,
                    'description' => (string)$it->description, // CDATA как есть
                ];
            }
            return $out;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * Поля вакансии из сырого элемента; null, если нет идентификатора.
     * Отсутствующее поле — null, а не 0 и не пустая строка.
     *
     * @param array{pubDate:string,title:string,link:string,guid:string,description:string} $raw
     */
    public static function record(array $raw): ?array
    {
        $link = trim($raw['link'], self::WS);
        $guid = trim($raw['guid'], self::WS);
        if (preg_match('~/vacancy/(\d+)~', $link, $m) || preg_match('~/vacancy/(\d+)~', $guid, $m)) {
            $hhId = (int)$m[1];
        } else {
            return null;
        }
        $desc = $raw['description'];
        $pub = self::pubDate(trim($raw['pubDate'], self::WS));
        return [
            'hh_id'           => $hhId,
            'pub_date'        => $pub === null ? null : $pub->format('Y-m-d\TH:i:s.vP'),
            'pub_utc'         => $pub === null ? null : $pub->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'created_on'      => self::createdOn(self::label($desc, 'Создана')),
            'title'           => trim($raw['title'], self::WS),
            'employer'        => self::label($desc, 'Вакансия компании'),
            'region'          => self::label($desc, 'Регион'),
            'salary_text'     => self::label($desc, 'Предполагаемый уровень месячного дохода'),
            'url'             => $link !== '' ? $link : $guid,
            'raw_description' => $desc,
        ];
    }

    /** Значение абзаца «<p>Метка: значение</p>». Теги внутри убираем, сущности не декодируем. */
    public static function label(string $desc, string $label): ?string
    {
        $re = '~<p>[ \t\r\n]*' . preg_quote($label, '~') . ':[ \t\r\n]*(.*?)[ \t\r\n]*</p>~su';
        if (!preg_match($re, $desc, $m)) {
            return null;
        }
        $v = trim(preg_replace('~<[^>]+>~u', '', $m[1]), self::WS);
        return $v === '' ? null : $v;
    }

    private static function createdOn(?string $s): ?string
    {
        if ($s !== null && preg_match('~(\d{2})\.(\d{2})\.(\d{4})~', $s, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
            return "$m[3]-$m[2]-$m[1]";
        }
        return null;
    }

    private static function pubDate(string $s): ?DateTimeImmutable
    {
        if ($s === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($s);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Окно ленты: самая свежая и самая старая публикация, разница в секундах.
     * @param list<array> $records результат record()
     * @return array{count:int,dated:int,newest:?string,oldest:?string,span_seconds:?float}
     */
    public static function window(array $records, int $itemsCount): array
    {
        $ms = [];
        foreach ($records as $r) {
            if ($r['pub_utc'] !== null) {
                $d = new DateTimeImmutable($r['pub_utc']);
                $ms[] = (int)$d->format('U') * 1000 + (int)$d->format('v');
            }
        }
        if (!$ms) {
            return ['count' => $itemsCount, 'dated' => 0, 'newest' => null, 'oldest' => null, 'span_seconds' => null];
        }
        $fmt = static fn(int $t): string => gmdate('Y-m-d\TH:i:s', intdiv($t, 1000)) . sprintf('.%03dZ', $t % 1000);
        return [
            'count' => $itemsCount, 'dated' => count($ms),
            'newest' => $fmt(max($ms)), 'oldest' => $fmt(min($ms)),
            'span_seconds' => (max($ms) - min($ms)) / 1000,
        ];
    }
}
