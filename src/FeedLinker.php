<?php
declare(strict_types=1);

/**
 * Связь «родитель — подмножество» между лентами. Ребёнок отличается от родителя только
 * параметром label=with_salary: набор остальных параметров (с учётом повторов) совпадает.
 */
final class FeedLinker
{
    public const LABEL = 'label=with_salary';

    /** @param list<array{id:int,url:string}> $feeds @return array<int,?int> id ленты => id родителя */
    public static function parents(array $feeds): array
    {
        $byKey = [];
        foreach ($feeds as $f) {
            $byKey[self::key(self::params($f['url']))][] = $f['id'];
        }
        $out = [];
        foreach ($feeds as $f) {
            $out[$f['id']] = null;
            $params = self::params($f['url']);
            $i = array_search(self::LABEL, $params, true);
            if ($i === false) {
                continue;
            }
            unset($params[$i]);
            $cands = array_filter($byKey[self::key($params)] ?? [], fn($id) => $id !== $f['id']);
            if ($cands) {
                $out[$f['id']] = min($cands);
            }
        }
        return $out;
    }

    /** Приводит связи в базе в соответствие с адресами. @return int сколько лент изменилось */
    public static function sync(Store $store): int
    {
        $feeds = $store->allFeeds();
        $want = self::parents($feeds);
        $changed = 0;
        foreach ($feeds as $f) {
            if (($f['parent_id'] ?? null) !== $want[$f['id']]) {
                $store->setParent($f['id'], $want[$f['id']]);
                $changed++;
            }
        }
        return $changed;
    }

    /** @return list<string> */
    private static function params(string $url): array
    {
        $q = explode('?', $url, 2)[1] ?? '';
        return array_values(array_filter(explode('&', $q), fn($p) => $p !== ''));
    }

    private static function key(array $params): string
    {
        sort($params);
        return implode('&', $params);
    }
}
