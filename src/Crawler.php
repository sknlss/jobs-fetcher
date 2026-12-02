<?php
declare(strict_types=1);

final class Crawler
{
    public const MAX_ATTEMPTS = 3;          // на 429
    public const MAX_CONSECUTIVE_ERRORS = 3; // подряд, и обход прекращается

    /** @var callable(int):void */
    private $sleep;
    /** @var callable(string):void */
    private $log;
    /** @var callable(string):array */
    private $itemsParser;

    /**
     * @param array{pause?:float,retry_base?:int} $cfg pause — секунд между запросами; retry_base — первая пауза на 429
     */
    public function __construct(
        private Store $store,
        private Http $http,
        private array $cfg = [],
        ?callable $sleep = null,
        ?callable $log = null,
        ?callable $itemsParser = null,
    ) {
        $this->sleep = $sleep ?? static fn(float $s) => usleep((int)($s * 1_000_000));
        $this->log = $log ?? static fn(string $m) => print(date('c') . ' ' . $m . "\n");
        $this->itemsParser = $itemsParser ?? [FeedParser::class, 'items'];
    }

    /** Один обход всех включённых лент. */
    public function round(): array
    {
        $started = date('c');
        $stats = ['feeds' => 0, 'ok' => 0, 'errors' => 0, 'skipped' => 0, 'new_hits' => 0, 'new_vacancies' => 0, 'aborted' => false];
        try {
            $stats['relinked'] = FeedLinker::sync($this->store);
        } catch (Throwable $e) {
            ($this->log)("связи лент не обновлены: {$e->getMessage()}");
        }
        $feeds = $this->store->enabledFeeds();
        // Родители раньше детей; внутри группы порядок по id сохраняется (usort в PHP 8 устойчив).
        usort($feeds, fn($a, $b) => ($a['parent_id'] !== null) <=> ($b['parent_id'] !== null));
        $newByFeed = []; // id ленты => новых попаданий в этом круге (только для успешных заходов)
        $consecutive = 0;
        $requested = false;
        foreach ($feeds as $feed) {
            $parent = $feed['parent_id'] ?? null;
            if ($parent !== null && ($feed['ever_ok'] ?? false) && ($newByFeed[$parent] ?? null) === 0) {
                try {
                    $this->store->recordSkip($feed['id']);
                    $stats['skipped']++;
                } catch (Throwable $e) {
                    ($this->log)("лента #{$feed['id']}: не удалось записать пропуск: {$e->getMessage()}");
                }
                continue; // ни паузы, ни счётчика ошибок
            }
            if ($requested) {
                ($this->sleep)($this->cfg['pause'] ?? 1.0);
            }
            $requested = true;
            $stats['feeds']++;
            try {
                $res = $this->visit($feed);
            } catch (Throwable $e) {
                // Сюда попадаем при сбое базы или неожиданном исключении: лента не должна ронять обход.
                ($this->log)("лента #{$feed['id']}: сбой {$e->getMessage()}");
                $res = null;
                try {
                    $this->store->recordFailure($feed['id'], 0, 'сбой: ' . $e->getMessage(), false);
                } catch (Throwable $e2) {
                    ($this->log)("не удалось записать сбой в журнал: {$e2->getMessage()}");
                }
            }
            if ($res !== null) {
                $stats['ok']++;
                $newByFeed[$feed['id']] = $res['new_hits'];
                $stats['new_hits'] += $res['new_hits'];
                $stats['new_vacancies'] += $res['new_vacancies'];
                $consecutive = 0;
                continue;
            }
            $stats['errors']++;
            if (++$consecutive >= self::MAX_CONSECUTIVE_ERRORS) {
                ($this->log)('три ошибки подряд — обход прекращён, следующий по расписанию');
                $stats['aborted'] = true;
                break;
            }
        }
        try {
            $this->store->setState('last_round', json_encode($stats + ['started_at' => $started, 'finished_at' => date('c')], JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            ($this->log)("не удалось записать состояние обхода: {$e->getMessage()}");
        }
        return $stats;
    }

    /** @return array|null результат recordSuccess или null при ошибке (она уже записана в runs) */
    private function visit(array $feed): ?array
    {
        $id = $feed['id'];
        $pause = (float)($this->cfg['retry_base'] ?? 10);
        for ($attempt = 1;; $attempt++) {
            $res = $this->http->get($feed['url']);
            if ($res['status'] !== 429 || $attempt >= self::MAX_ATTEMPTS) {
                break;
            }
            ($this->log)("лента #$id: 429, попытка $attempt, пауза {$pause} с");
            ($this->sleep)($pause);
            $pause *= 2;
        }
        $status = $res['status'];

        if ($status === 403) {
            $this->store->recordFailure($id, 403, 'HTTP 403, лента выключена до ручного вмешательства', true);
            ($this->log)("лента #$id: 403, выключена");
            return null;
        }
        if ($status !== 200) {
            $err = $status === 0 ? 'нет ответа: ' . ($res['error'] ?? '') : "HTTP $status";
            if ($status === 429) {
                $err .= ' после ' . self::MAX_ATTEMPTS . ' попыток';
            }
            $this->store->recordFailure($id, $status, $err, false);
            ($this->log)("лента #$id: $err");
            return null;
        }

        try {
            $items = ($this->itemsParser)($res['body']);
        } catch (Throwable $e) {
            $this->store->recordFailure($id, 200, 'разбор: ' . $e->getMessage(), false);
            ($this->log)("лента #$id: разбор: {$e->getMessage()}");
            return null;
        }
        $records = [];
        foreach ($items as $raw) {
            $r = FeedParser::record($raw);
            if ($r !== null) {
                $records[] = $r;
            }
        }
        $skipped = count($items) - count($records);
        $note = $skipped > 0 ? "пропущено элементов без id: $skipped" : null;
        $out = $this->store->recordSuccess($id, 200, count($items), $records, $note);
        ($this->log)(sprintf('лента #%d: элементов %d, новых в hits %d, новых вакансий %d%s', $id, count($items),
            $out['new_hits'], $out['new_vacancies'], $out['all_new'] ? ($out['first_visit'] ? ' [все новые, первый заход]' : ' [ВСЕ НОВЫЕ — возможна потеря]') : ''));
        return $out;
    }
}
