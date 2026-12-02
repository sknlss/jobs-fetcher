<?php
declare(strict_types=1);

/**
 * Приводит ссылку обычного поиска hh к адресу RSS-ленты.
 *
 * Строку запроса НЕ разбираем в массив: parse_str/http_build_query съедают
 * повторяющиеся параметры (search_field, label) и перекодируют значения.
 * Режем по «&», решаем по имени до «=», значения оставляем байт в байт.
 */
final class UrlNormalizer
{
    public const JUNK = ['hhtmFrom', 'hhtmFromLabel', 'hhtmSource', 'hhtmSourceLabel', 'L_save_area', 'enable_snippets'];
    public const BASE = 'https://hh.ru/search/vacancy/rss';

    /** @throws InvalidArgumentException */
    public static function normalize(string $line): string
    {
        $s = trim($line, " \t\r\n");
        if (!preg_match('~^https?://([^/?#]+)(/[^?#]*)?(?:\?([^#]*))?(?:#.*)?$~', $s, $m)) {
            throw new InvalidArgumentException('не похоже на ссылку: ' . $s);
        }
        $host = strtolower($m[1]);
        if (!preg_match('~^(?:[a-z0-9-]+\.)*hh\.ru$~', $host)) {
            throw new InvalidArgumentException('хост не hh.ru: ' . $host);
        }
        $path = rtrim($m[2] ?? '', '/');
        if ($path !== '/search/vacancy' && $path !== '/search/vacancy/rss') {
            throw new InvalidArgumentException('путь не /search/vacancy: ' . $path);
        }

        $parts = [];
        $hasOrder = false;
        foreach (explode('&', $m[3] ?? '') as $part) {
            if ($part === '') {
                continue;
            }
            $key = explode('=', $part, 2)[0];
            if (in_array($key, self::JUNK, true)) {
                continue;
            }
            if ($key === 'order_by') {
                $hasOrder = true;
            }
            // Кириллицу и пробелы, если они попали в ссылку сырыми, кодируем побайтно;
            // уже закодированное (%XX) не трогаем.
            $parts[] = preg_replace_callback(
                '/[^\x21-\x7E]/',
                static fn(array $b): string => sprintf('%%%02X', ord($b[0])),
                $part
            );
        }
        if (!$hasOrder) {
            $parts[] = 'order_by=publication_time';
        }
        return self::BASE . '?' . implode('&', $parts);
    }

    /** Имя ленты из параметра text (первое вхождение), раскодированное. */
    public static function feedName(string $feedUrl): string
    {
        $query = explode('?', $feedUrl, 2)[1] ?? '';
        foreach (explode('&', $query) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            if ($k === 'text') {
                $name = urldecode($v);
                if (!mb_check_encoding($name, 'UTF-8')) {
                    break;
                }
                $name = trim($name, " \t\r\n");
                return $name !== '' ? $name : 'без текста';
            }
        }
        return 'без текста';
    }
}
