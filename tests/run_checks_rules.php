<?php
declare(strict_types=1);
// Правила-метки и склейка на образцах (80 записей из эталона reference_parse.py) и на заготовленных примерах.
// Запуск: см. docs/internals.md (эталон по умолчанию — tests/out/ref.jsonl)
require __DIR__ . '/../src/bootstrap.php';
$fails = 0;
$check = function (string $name, bool $ok, string $info = '') use (&$fails) {
    echo ($ok ? 'PASS ' : 'FAIL '), $name, $info !== '' ? "  [$info]" : '', "\n";
    $fails += $ok ? 0 : 1;
};
$parsed = Rules::parseFile((string)file_get_contents(__DIR__ . '/../rules.example.tsv'));
$check('пример правил: 9 строк, ошибок нет', count($parsed['rules']) === 9 && !$parsed['errors'], json_encode($parsed['errors'], JSON_UNESCAPED_UNICODE));
$off = array_column(array_filter($parsed['rules'], fn($r) => !$r['enabled']), 'label');
$check('в примере выключены ровно «1С», «ассистенты», «смм», «удалёнка»', $off === ['1С', 'ассистенты', 'смм', 'удалёнка'], implode(',', $off));
$all = Rules::compile(array_map(fn($r) => $r, $parsed['rules']));
$allOn = Rules::compile(array_map(fn($r) => ['enabled' => true] + $r, $parsed['rules']));
$tag = fn(string $title, string $emp = '', array $c = null) => Rules::tags($c ?? $allOn, ['title' => $title, 'employer' => $emp]);
$has = fn(string $t, string $label, string $emp = '') => in_array($label, $tag($t, $emp), true);

$pos = [
    ['Стажёр-аналитик', 'начинающие'], ['Стажер в отдел', 'начинающие'], ['Data Science Intern', 'начинающие'],
    ['Курьер', 'курьеры'], ['Грузчик на склад', 'курьеры'], ['Комплектовщик заказов', 'курьеры'],
    ['Оператор чата', 'колл-центр'], ['Специалист первой линии поддержки', 'колл-центр'],
    ['Работа вахтой', 'вахта'], ['Вахта 30/30', 'вахта'],
    ['Программист 1С', '1С'], ['Разработчик 1С-Битрикс', '1С'], ['1C:Предприятие', '1С'],
    ['Ассистент руководителя', 'ассистенты'], ['Секретарь', 'ассистенты'],
];
$bad = [];
foreach ($pos as [$t, $l]) {
    if (!$has($t, $l)) { $bad[] = "$t → нет «{$l}»"; }
}
$check('положительные примеры: ' . count($pos) . ' названий получают нужную метку', !$bad, implode('; ', $bad));

$neg = [
    ['Битрикс24 разработчик', '1С'], ['Разработчик Bitrix', '1С'], ['Internal tools developer', 'начинающие'],
    ['Операционный директор', 'колл-центр'], ['Аналитик данных', 'курьеры'], ['Менеджер проектов', 'ассистенты'],
    ['Разработчик Python', 'вахта'],
];
$bad = [];
foreach ($neg as [$t, $l]) {
    if ($has($t, $l)) { $bad[] = "$t → лишняя «{$l}»"; }
}
$check('отрицательные примеры: ' . count($neg) . ' названий метку НЕ получают (в т.ч. «Битрикс» без 1С)', !$bad, implode('; ', $bad));
$check('«агентства» смотрит поле «компания», а не название', $has('Менеджер', 'агентства', 'Кадровое агентство «Ромашка»') === true && $has('Кадровое агентство', 'агентства', 'Яндекс') === false);
$check('выключенные правила не работают', $tag('Ассистент руководителя', '', $all) === [] && $tag('Программист 1С', '', $all) === []);
$check('неразрывный пробел в названии не ломает регулярку с \\s+', $has("Специалист первой\u{00A0}линии", 'колл-центр'));
$check('правило по описанию смотрит raw_description', Rules::tags(Rules::compile([['label' => 'x', 'field' => 'description', 'pattern' => 'вахт', 'enabled' => true]]), ['title' => 'a', 'raw_description' => '<p>Вахта</p>']) === ['x']);

// парсер файла правил: файл отвергается целиком
$bad = Rules::parseFile("ok\ttitle\t1\tabc\nплохо\ttitle\t1\t(abc\nнет поля\tfoo\t1\tx\n\ttitle\t1\tx\nдва\tx\n");
$check('файл с плохими строками: ошибки на каждую, правила всё равно собраны (решает команда: импорт отклоняется целиком)', count($bad['errors']) === 3 && count($bad['rules']) === 2, json_encode($bad['errors'], JSON_UNESCAPED_UNICODE));
$d = Rules::parseFile("метка\t\t1\tabc");
$check('пустое поле = название', $d['rules'][0]['field'] === 'title' && !$d['errors']);
$d = Rules::parseFile("метка\tкомпания\tнет\ta~b");
$check('русские названия поля/флага, тильда в регулярке', $d['rules'][0]['field'] === 'employer' && $d['rules'][0]['enabled'] === false && Rules::tags(Rules::compile([['enabled' => true] + $d['rules'][0]]), ['employer' => 'a~b']) === ['метка']);
$dup = Rules::parseFile("m\ttitle\t1\ta\nm\ttitle\t1\tb");
$check('повтор пары метка+поле отвергается', count($dup['errors']) === 1);

// образцы: 80 записей
$refFile = $argv[1] ?? __DIR__ . '/out/ref.jsonl';
if (!is_file($refFile)) { fwrite(STDERR, "Нет эталона разбора $refFile. Создайте его на хосте: mkdir -p tests/out && python3 tests/reference_parse.py parse tests/samples > tests/out/ref.jsonl\n"); exit(2); }
$rows = array_map(fn($l) => json_decode($l, true), file($refFile));
$hits = [];
foreach ($rows as $r) {
    foreach (Rules::tags($allOn, $r) as $t) { $hits[$t][] = $r['title']; }
}
echo "\nПример правил (все включены) на 80 записях образцов:\n";
foreach ($hits as $t => $titles) { echo sprintf("  %-18s %d  (%s)\n", $t, count($titles), implode('; ', array_slice(array_unique($titles), 0, 3))); }
echo '  без меток: ' . (count($rows) - count(array_filter($rows, fn($r) => Rules::tags($allOn, $r)))) . "\n\n";

// склейка
$g = Listing::group(array_map(fn($r) => $r + ['id' => $r['hh_id'], 'first_seen_at' => '2026-10-21 10:00:00+00', 'family_ids' => '1'], $rows), $all);
$ids = [];
foreach ($g as $x) { foreach ($x['links'] as $l) { $ids[] = $l['hh_id']; } }
$check('склейка: ни одна запись не потеряна (80 строк = 79 hh_id: 900000196 есть в двух образцах)', count($ids) === count($rows), count($rows) . ' → ' . count($ids) . ' в ' . count($g) . ' группах');
$multi = array_filter($g, fn($x) => $x['n'] > 1);
$cityGroups = array_filter($g, fn($x) => count($x['cities']) > 1);
$check('склейка: группы с несколькими городами есть, города перечислены', count($cityGroups) > 0, count($cityGroups) . ' групп, например ' . reset($cityGroups)['title'] . ': ' . implode(', ', reset($cityGroups)['cities']));
$check('ключ нечувствителен к регистру и неразрывным пробелам', Listing::key("ООО\u{00A0}Ромашка ", "Менеджер  по ПРОДАЖАМ") === Listing::key('ооо ромашка', 'менеджер по продажам'));
$rowsF = [
    ['id' => 1, 'hh_id' => 1, 'first_seen_at' => '2026-10-21 10:00:00+00', 'title' => 'A', 'employer' => 'X', 'region' => 'Москва', 'url' => 'u1', 'family_ids' => '1'],
    ['id' => 2, 'hh_id' => 2, 'first_seen_at' => '2026-10-21 09:00:00+00', 'title' => 'B', 'employer' => 'X', 'region' => 'Сочи', 'url' => 'u2', 'family_ids' => '1,2,3,4,5'],
    ['id' => 3, 'hh_id' => 3, 'first_seen_at' => '2026-10-21 11:00:00+00', 'title' => 'C', 'employer' => 'X', 'region' => 'Омск', 'url' => 'u3', 'family_ids' => '1'],
    ['id' => 4, 'hh_id' => 4, 'first_seen_at' => '2026-10-21 08:00:00+00', 'title' => 'B', 'employer' => 'x', 'region' => 'Уфа', 'url' => 'u4', 'family_ids' => '2,6'],
];
$s = Listing::group($rowsF, []);
$check('сортировка: сначала больше лент (B: 1..6 = 6 лент), потом свежее (C раньше A)', array_column($s, 'title') === ['B', 'C', 'A'] && $s[0]['feeds'] === 6 && $s[0]['n'] === 2, json_encode(array_column($s, 'feeds')));

echo $fails === 0 ? "\nВСЕ ПРОВЕРКИ ПРАВИЛ ПРОЙДЕНЫ\n" : "\nПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
