<?php
declare(strict_types=1);

/** Сколько вакансий (записей) и групп «работодатель + название» попало под каждую метку и каждое правило — по всей базе. */
final class RuleStats
{
    /**
     * @param iterable<list<array>> $batches
     * @param list<array> $rules строки rules (в подсчёте участвуют и выключенные)
     * @return array{rules:array<int,array{v:int,g:int}>,labels:array<string,array{v:int,g:int}>,total:int,any:int,any_groups:int,groups:int}
     */
    public static function compute(iterable $batches, array $rules): array
    {
        $compiled = Rules::compile($rules, true);
        $perRule = $perLabel = $labelGroups = $ruleGroups = [];
        $total = $any = 0;
        $anyGroups = $groups = [];
        foreach ($batches as $rows) {
            foreach ($rows as $row) {
                $total++;
                [$ek, $tk] = Listing::key($row['employer'] ?? null, $row['title'] ?? null);
                $gk = $ek . "\0" . $tk;
                $groups[$gk] = true;
                $labels = [];
                foreach ($compiled as $c) {
                    if (Rules::tags([$c], $row)) {
                        $perRule[$c['id']] = ($perRule[$c['id']] ?? 0) + 1;
                        $ruleGroups[$c['id']][$gk] = true;
                        $labels[$c['label']] = true;
                    }
                }
                foreach (array_keys($labels) as $l) {
                    $perLabel[$l] = ($perLabel[$l] ?? 0) + 1;
                    $labelGroups[$l][$gk] = true;
                }
                if ($labels) {
                    $any++;
                    $anyGroups[$gk] = true;
                }
            }
        }
        $out = ['rules' => [], 'labels' => [], 'total' => $total, 'any' => $any, 'any_groups' => count($anyGroups), 'groups' => count($groups)];
        foreach ($rules as $r) {
            $out['rules'][(int)$r['id']] = ['v' => $perRule[(int)$r['id']] ?? 0, 'g' => count($ruleGroups[(int)$r['id']] ?? [])];
            $out['labels'][$r['label']] ??= ['v' => $perLabel[$r['label']] ?? 0, 'g' => count($labelGroups[$r['label']] ?? [])];
        }
        return $out;
    }
}
