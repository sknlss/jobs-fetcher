<?php
declare(strict_types=1);

/** Склейка вакансий в группы «работодатель + название» и ранжирование. Только в выдаче: в базе записи остаются отдельными. */
final class Listing
{
    /** Ключ группы: нормализованные пробелы, без учёта регистра. Тот же ключ хранится в group_state. */
    public static function key(?string $employer, ?string $title): array
    {
        return [mb_strtolower(Rules::normalize($employer)), mb_strtolower(Rules::normalize($title))];
    }

    /**
     * @param list<array> $rows id, hh_id, first_seen_at, title, employer, region, salary_text, url, family_ids (через запятую: COALESCE(parent_id, id) лент-попаданий),
     *                          feed_names (через \x1f, необязательно), raw_description (если есть правила по описанию)
     * @param list<array> $compiled результат Rules::compile
     * @return list<array> группы, отсортированные: больше лент — выше, при равенстве свежее выше
     */
    public static function group(array $rows, array $compiled): array
    {
        $groups = [];
        foreach ($rows as $r) {
            [$ek, $tk] = self::key($r['employer'] ?? null, $r['title'] ?? null);
            $k = $ek . "\0" . $tk;
            $g = &$groups[$k];
            $g ??= ['ek' => $ek, 'tk' => $tk, 'employer' => Rules::normalize($r['employer'] ?? ''), 'title' => Rules::normalize($r['title'] ?? ''),
                'cities' => [], 'salaries' => [], 'links' => [], 'family_ids' => [], 'feed_names' => [], 'labels' => [], 'ts' => 0, 'first_ts' => PHP_INT_MAX];
            $city = Rules::normalize($r['region'] ?? '');
            $g['cities'][$city !== '' ? $city : '—'] = true;
            $sal = Rules::normalize($r['salary_text'] ?? '');
            if ($sal !== '') {
                $g['salaries'][$sal] = true;
            }
            $g['links'][] = ['hh_id' => $r['hh_id'], 'city' => $city, 'url' => $r['url']];
            // Число лент считаем семьями (оригинал и его зеркало без with_salary — одна), иначе вакансия с вилкой
            // набирает вдвое больше «лент». Без family_ids не работаем: тихий откат на feed_ids вернул бы старое ранжирование.
            if (!array_key_exists('family_ids', $r)) {
                throw new InvalidArgumentException('в строке нет family_ids (семьи лент)');
            }
            foreach (array_filter(explode(',', (string)$r['family_ids']), 'strlen') as $f) {
                $g['family_ids'][(int)$f] = true;
            }
            $names = array_filter(explode("\x1f", (string)($r['feed_names'] ?? '')), 'strlen');
            foreach ($names as $nm) {
                $g['feed_names'][trim($nm)] = true;
            }
            $ts = (int)strtotime((string)($r['first_seen_at'] ?? '')) ?: 0;
            $g['ts'] = max($g['ts'], $ts);
            $g['first_ts'] = min($g['first_ts'], $ts);
            foreach (Rules::tags($compiled, $r) as $t) {
                $g['labels'][$t] = true;
            }
            unset($g);
        }
        $out = [];
        foreach ($groups as $g) {
            $g['cities'] = array_keys($g['cities']);
            sort($g['cities'], SORT_STRING | SORT_FLAG_CASE);
            $g['salaries'] = array_keys($g['salaries']);
            $g['feeds'] = count($g['family_ids']);
            $g['feed_names'] = array_keys($g['feed_names']);
            $g['labels'] = array_keys($g['labels']);
            sort($g['labels']);
            $g['n'] = count($g['links']);
            $out[] = $g;
        }
        usort($out, fn($a, $b) => [$b['feeds'], $b['ts'], $a['title']] <=> [$a['feeds'], $a['ts'], $b['title']]);
        return $out;
    }

    /** @param list<array> $groups @return array<string,int> метка => число групп, где она стоит (группа с двумя метками считается в обеих) */
    public static function labelCounts(array $groups): array
    {
        $c = [];
        foreach ($groups as $g) {
            foreach ($g['labels'] as $l) {
                $c[$l] = ($c[$l] ?? 0) + 1;
            }
        }
        arsort($c);
        return $c;
    }
}
