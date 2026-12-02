<?php
declare(strict_types=1);
// PHP-двойник reference_parse.py: тот же вывод, сверка командой diff.
//   php tests/php_parse.php parse  tests/samples        (нужен simplexml — есть в образе php:8.3-cli)
//   php tests/php_parse.php parse  --raw raw.json       (без xml: сырые элементы из reference_parse.py dump-raw)
//   php tests/php_parse.php window tests/samples | urls tests/fixtures/urls.txt
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/MemoryStore.php';

$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;
$dumps = static function (array $o) use ($flags): string {
    ksort($o);
    return json_encode($o, $flags | JSON_THROW_ON_ERROR);
};

$args = array_slice($argv, 1);
$mode = $args[0] ?? '';

if ($mode === 'urls') {
    $store = new MemoryStore();
    $res = FeedImporter::run($store, explode("\n", file_get_contents($args[1])));
    foreach ($store->feeds as $f) {
        echo $dumps(['name' => $f['name'], 'url' => $f['url']]), "\n";
    }
    foreach ($res['errors'] as $e) {
        echo $dumps(['error' => $e]), "\n";
    }
    exit(0);
}

// $feeds: имя файла => список сырых элементов
$feeds = [];
if (($args[1] ?? '') === '--raw') {
    $feeds = json_decode(file_get_contents($args[2]), true, 512, JSON_THROW_ON_ERROR);
} else {
    $files = glob(rtrim($args[1], '/') . '/feed-*.xml');
    sort($files);
    foreach ($files as $f) {
        $feeds[basename($f)] = FeedParser::items(file_get_contents($f));
    }
}
ksort($feeds);
foreach ($feeds as $file => $items) {
    $recs = array_values(array_filter(array_map([FeedParser::class, 'record'], $items)));
    if ($mode === 'parse') {
        foreach ($recs as $i => $r) {
            echo $dumps(['file' => $file, 'idx' => $i] + $r), "\n";
        }
    } elseif ($mode === 'window') {
        echo $dumps(['file' => $file] + FeedParser::window($recs, count($items))), "\n";
    } else {
        fwrite(STDERR, "режимы: parse | window | urls\n");
        exit(2);
    }
}
