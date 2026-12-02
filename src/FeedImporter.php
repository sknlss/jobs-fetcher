<?php
declare(strict_types=1);

final class FeedImporter
{
    /**
     * @param list<string> $lines строки файла (пустые, с \r и комментарии # пропускаются)
     * @return array{added:int,skipped:int,errors:list<string>}
     */
    public static function run(Store $store, array $lines): array
    {
        $names = array_fill_keys($store->feedNames(), true);
        $added = $skipped = 0;
        $errors = [];
        foreach ($lines as $line) {
            $line = trim($line, " \t\r\n");
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            try {
                $url = UrlNormalizer::normalize($line);
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
                continue;
            }
            $base = $name = UrlNormalizer::feedName($url);
            for ($n = 2; isset($names[$name]); $n++) {
                $name = $base . ' ' . $n;
            }
            if ($store->addFeed($name, $url)) {
                $names[$name] = true;
                $added++;
            } else {
                $skipped++;
            }
        }
        return ['added' => $added, 'skipped' => $skipped, 'errors' => $errors];
    }
}
