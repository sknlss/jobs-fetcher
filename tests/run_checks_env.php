<?php
declare(strict_types=1);
// Каждая переменная окружения, которую читает код, описана в .env.example, а те, что должны доехать до контейнера, есть в compose.yml.
// Запуск: php tests/run_checks_env.php
$root = dirname(__DIR__);
$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};
$used = [];
foreach (['src', 'bin', 'public'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!str_ends_with((string)$f, '.php')) { continue; }
        $code = (string)file_get_contents((string)$f);
        preg_match_all('~\$env\[\'([A-Z][A-Z0-9_]+)\'\]|getenv\(\'([A-Z][A-Z0-9_]+)\'\)~', $code, $m);
        foreach (array_merge($m[1], $m[2]) as $v) { if ($v !== '') { $used[$v] = true; } }
    }
}
$example = (string)file_get_contents("$root/.env.example");
$compose = (string)file_get_contents("$root/compose.yml");
$internal = ['SCHEMA_PATH'];   // служебная: описана в .env.example отдельной строкой, в контейнер не передаётся
$missEx = array_filter(array_keys($used), fn($v) => !preg_match('~^(#\s*)?' . $v . '=~m', $example) && !str_contains($example, $v));
$check('все переменные из кода (' . count($used) . ') упомянуты в .env.example', !$missEx, implode(', ', $missEx));
$missC = array_filter(array_keys($used), fn($v) => !in_array($v, $internal, true) && !str_contains($compose, "$v:"));
$check('все они (кроме служебных) передаются контейнеру в compose.yml', !$missC, implode(', ', $missC));
$check('WEB_PORT есть в .env.example значением (не комментарием) и читается compose.yml', (bool)preg_match('~^WEB_PORT=8080$~m', $example) && str_contains($compose, '${WEB_PORT:-8080}'));
$check('FETCH_DESCRIPTIONS по умолчанию выключена и в compose.yml, и в примере', str_contains($compose, '${FETCH_DESCRIPTIONS:-0}') && (bool)preg_match('~^# FETCH_DESCRIPTIONS=0$~m', $example));
echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ ПЕРЕМЕННЫХ ПРОЙДЕНЫ\n" : "\nПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
