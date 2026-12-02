<?php
declare(strict_types=1);

/**
 * Правила-метки. Применяются при построении выдачи, в базе ничего не помечается.
 * Регулярки — PCRE (как в PHP), без разделителей; регистр не учитывается, юникод включён.
 */
final class Rules
{
    public const FIELDS = ['title' => 'title', 'название' => 'title', 'employer' => 'employer', 'компания' => 'employer',
        'description' => 'description', 'описание' => 'description'];

    /** Неразрывные и прочие юникод-пробелы → обычный пробел, повторы схлопнуть. Нужно и для правил, и для склейки. */
    public static function normalize(?string $s): string
    {
        return trim((string)preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', (string)$s));
    }

    /**
     * Файл правил: строки «метка ⇥ поле ⇥ вкл ⇥ регулярка» (разделитель — табуляция). Пустые строки и # пропускаются.
     * Строка из двух колонок «метка ⇥ регулярка» = поле «название», включено. Пустое поле = название.
     * @return array{rules:list<array{label:string,field:string,pattern:string,enabled:bool}>,errors:list<string>}
     */
    public static function parseFile(string $text): array
    {
        $rules = $errors = $seen = [];
        foreach (preg_split('/\R/u', $text) as $n => $line) {
            $line = rtrim($line, "\r\n");
            if (trim($line) === '' || ltrim($line)[0] === '#') {
                continue;
            }
            $cols = explode("\t", $line);
            $where = 'строка ' . ($n + 1);
            if (count($cols) === 2) {
                $cols = [$cols[0], 'title', '1', $cols[1]];
            }
            if (count($cols) !== 4) {
                $errors[] = "$where: нужно 4 колонки через табуляцию (метка, поле, вкл, регулярка), а их " . count($cols);
                continue;
            }
            [$label, $field, $on, $pattern] = array_map('trim', $cols);
            $field = $field === '' ? 'title' : (self::FIELDS[mb_strtolower($field)] ?? null);
            $enabled = match (mb_strtolower($on)) {
                '1', 'да', 'вкл', 'on', 'true', 'yes', '' => true,
                '0', 'нет', 'выкл', 'off', 'false', 'no' => false,
                default => null,
            };
            if ($label === '') {
                $errors[] = "$where: пустая метка";
            } elseif ($field === null) {
                $errors[] = "$where: неизвестное поле «{$cols[1]}» (title/employer/description или название/компания/описание)";
            } elseif ($enabled === null) {
                $errors[] = "$where: колонка «вкл» должна быть 1/0 или да/нет, а не «{$on}»";
            } elseif ($pattern === '') {
                $errors[] = "$where: пустая регулярка";
            } elseif (($bad = self::patternError($pattern)) !== null) {
                $errors[] = "$where: регулярка не компилируется ($bad)";
            } elseif (isset($seen["$label\0$field"])) {
                $errors[] = "$where: повтор пары метка+поле «{$label}» / $field (первая — строка {$seen["$label\0$field"]})";
            } else {
                $seen["$label\0$field"] = $n + 1;
                $rules[] = ['label' => $label, 'field' => $field, 'pattern' => $pattern, 'enabled' => $enabled];
            }
        }
        return ['rules' => $rules, 'errors' => $errors];
    }

    public static function patternError(string $pattern): ?string
    {
        $warning = null;
        set_error_handler(function (int $no, string $msg) use (&$warning): bool {
            $warning = preg_replace('/^preg_match\(\): /', '', $msg);
            return true;
        });
        try {
            $ok = preg_match(self::delimit($pattern), '');
        } finally {
            restore_error_handler();
        }
        return $ok === false ? ($warning ?? preg_last_error_msg()) : null;
    }

    /** @param list<array> $rows строки rules (label, field, pattern, enabled) @return list<array{id:?int,label:string,field:string,re:string}> */
    public static function compile(array $rows, bool $ignoreEnabled = false): array
    {
        $out = [];
        foreach ($rows as $r) {
            $enabled = $ignoreEnabled || in_array($r['enabled'], [true, 't', 'true', 1, '1'], true);
            if ($enabled && self::patternError($r['pattern']) === null) {
                $out[] = ['id' => isset($r['id']) ? (int)$r['id'] : null, 'label' => $r['label'], 'field' => $r['field'], 're' => self::delimit($r['pattern'])];
            }
        }
        return $out;
    }

    /** @param list<array{label:string,field:string,re:string}> $compiled @param array $row title/employer/raw_description @return list<string> метки */
    public static function tags(array $compiled, array $row): array
    {
        $text = ['title' => self::normalize($row['title'] ?? ''), 'employer' => self::normalize($row['employer'] ?? '')];
        $tags = [];
        foreach ($compiled as $r) {
            if (isset($tags[$r['label']])) {
                continue;
            }
            $value = $r['field'] === 'description' ? self::normalize($row['raw_description'] ?? '') : $text[$r['field']];
            if (preg_match($r['re'], $value) === 1) {
                $tags[$r['label']] = true;
            }
        }
        return array_keys($tags);
    }

    private static function delimit(string $pattern): string
    {
        return '~' . str_replace('~', '\~', $pattern) . '~iu';
    }
}
