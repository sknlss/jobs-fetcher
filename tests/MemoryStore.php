<?php
declare(strict_types=1);

/** Хранилище в памяти с той же семантикой, что у PdoStore. Нужно только для проверок без Postgres. */
final class MemoryStore implements Store
{
    public array $feeds = [];      // id => [id,name,url,enabled,last_crawled_at]
    public array $vacancies = [];  // hh_id => строка (+ id, first_seen, last_seen)
    public array $hits = [];       // "feed:vac" => первый раз
    public array $runs = [];
    public int $clock = 0;
    private int $vacSeq = 0;
    private int $cursor = 0;

    public function enabledFeeds(): array
    {
        $out = [];
        foreach ($this->feeds as $f) {
            if ($f['enabled']) {
                $ok = false;
                foreach ($this->runs as $r) {
                    $ok = $ok || ($r['feed_id'] === $f['id'] && $r['http_status'] === 200 && $r['items_count'] !== null);
                }
                $out[] = $f + ['ever_ok' => $ok];
            }
        }
        return $out;
    }

    public array $state = [];

    public function allFeeds(): array
    {
        return array_values(array_map(fn($f) => ['id' => $f['id'], 'url' => $f['url'], 'parent_id' => $f['parent_id'] ?? null], $this->feeds));
    }

    public function setParent(int $feedId, ?int $parentId): void
    {
        $this->feeds[$feedId]['parent_id'] = $parentId;
    }

    public function recordSkip(int $feedId): void
    {
        $this->runs[] = ['feed_id' => $feedId, 'http_status' => null, 'items_count' => null, 'new_hits' => null,
            'new_vacancies' => null, 'all_new' => false, 'first_visit' => false, 'error' => null, 'skipped' => true];
    }

    public function setState(string $key, string $value): void
    {
        $this->state[$key] = $value;
    }

    public function findFeed(int $id): ?array
    {
        return $this->feeds[$id] ?? null;
    }

    public function feedNames(): array
    {
        return array_column($this->feeds, 'name');
    }

    public function addFeed(string $name, string $url): bool
    {
        foreach ($this->feeds as $f) {
            if ($f['url'] === $url) {
                return false;
            }
        }
        $id = count($this->feeds) + 1;
        $this->feeds[$id] = ['id' => $id, 'name' => $name, 'url' => $url, 'enabled' => true, 'last_crawled_at' => null, 'parent_id' => null];
        return true;
    }

    public function recordSuccess(int $feedId, int $status, int $itemsCount, array $records, ?string $note): array
    {
        $this->clock++;
        $first = true;
        foreach ($this->runs as $r) {
            if ($r['feed_id'] === $feedId && $r['http_status'] === 200 && $r['items_count'] !== null) {
                $first = false;
            }
        }
        $newHits = $newVac = 0;
        foreach ($records as $r) {
            if (!isset($this->vacancies[$r['hh_id']])) {
                $this->vacancies[$r['hh_id']] = $r + ['id' => ++$this->vacSeq, 'first_seen' => $this->clock, 'last_seen' => $this->clock];
                $newVac++;
            } else {
                $this->vacancies[$r['hh_id']]['last_seen'] = $this->clock;
            }
            $k = $feedId . ':' . $r['hh_id'];
            if (!isset($this->hits[$k])) {
                $this->hits[$k] = $this->clock;
                $newHits++;
            }
        }
        $allNew = $itemsCount > 0 && $newHits === $itemsCount;
        $this->runs[] = ['feed_id' => $feedId, 'http_status' => $status, 'items_count' => $itemsCount, 'new_hits' => $newHits,
            'new_vacancies' => $newVac, 'all_new' => $allNew, 'first_visit' => $first, 'error' => $note];
        $this->feeds[$feedId]['last_crawled_at'] = $this->clock;
        return ['new_hits' => $newHits, 'new_vacancies' => $newVac, 'all_new' => $allNew, 'first_visit' => $first];
    }

    public function recordFailure(int $feedId, int $status, string $error, bool $disable): void
    {
        $this->clock++;
        $this->runs[] = ['feed_id' => $feedId, 'http_status' => $status, 'items_count' => null, 'new_hits' => null,
            'new_vacancies' => null, 'all_new' => false, 'first_visit' => false, 'error' => $error];
        $this->feeds[$feedId]['last_crawled_at'] = $this->clock;
        if ($disable) {
            $this->feeds[$feedId]['enabled'] = false;
        }
    }

    public function newVacancies(bool $advance): array
    {
        $out = array_values(array_filter($this->vacancies, fn($v) => $v['id'] > $this->cursor));
        if ($advance && $out) {
            $this->cursor = max(array_column($out, 'id'));
        }
        return $out;
    }
}
