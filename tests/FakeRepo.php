<?php
declare(strict_types=1);

/** WebRepo в памяти для проверок страниц без Postgres. Данные — 80 записей из образцов (jsonl от reference_parse.py). */
class FakeRepo implements WebRepo
{
    public array $rows = [];
    public array $rules = [];
    public array $states = [];
    public array $feeds = [];

    public function __construct(array $records, array $rules)
    {
        $i = 0;
        foreach ($records as $r) {
            $i++;
            $this->rows[] = ['id' => $i, 'hh_id' => $r['hh_id'], 'first_seen_at' => '2026-10-21 0' . ($i % 9) . ':00:00+00', 'title' => $r['title'], 'employer' => $r['employer'],
                'region' => $r['region'], 'salary_text' => $r['salary_text'], 'url' => $r['url'], 'feed_ids' => implode(',', range(1, 1 + $i % 6)), 'family_ids' => implode(',', array_unique(array_map(fn($f) => [2 => 1][$f] ?? $f, range(1, 1 + $i % 6))))];
        }
        foreach ($rules as $n => $r) {
            $this->rules[] = ['id' => $n + 1] + $r;
        }
        $this->feeds = [
            ['id' => 1, 'name' => 'аналитик', 'enabled' => true, 'disabled_reason' => null, 'parent_id' => null, 'last_crawled_at' => '2026-10-21 07:20:00+00', 'total' => 120, 'uniq' => 14, 'losses' => 2, 'errors' => 1, 'skipped' => 0],
            ['id' => 2, 'name' => 'аналитик 2', 'enabled' => true, 'disabled_reason' => null, 'parent_id' => 1, 'last_crawled_at' => '2026-10-21 07:05:00+00', 'total' => 80, 'uniq' => 0, 'losses' => 0, 'errors' => 0, 'skipped' => 311],
            ['id' => 3, 'name' => 'n8n <b>x</b>', 'enabled' => false, 'disabled_reason' => 'HTTP 403, лента выключена до ручного вмешательства', 'parent_id' => null, 'last_crawled_at' => null, 'total' => 0, 'uniq' => 0, 'losses' => 0, 'errors' => 1, 'skipped' => 0],
        ];
    }

    public function rules(): array { return $this->rules; }
    public function importRules(array $rules): array { return ['inserted' => 0, 'updated' => 0]; }
    public function setRuleEnabled(int $id, bool $enabled): void { $this->guard(); foreach ($this->rules as &$r) { if ($r['id'] === $id) { $r['enabled'] = $enabled; } } }
    public function rowsBetween(?DateTimeImmutable $from, ?DateTimeImmutable $to, bool $withDescription): array
    {
        return array_values(array_filter($this->rows, fn($r) => (!$from || strtotime($r['first_seen_at']) >= $from->getTimestamp()) && (!$to || strtotime($r['first_seen_at']) < $to->getTimestamp())));
    }
    public function batches(bool $withDescription): iterable { yield $this->rows; }
    public bool $fail = false; // имитация сбоя базы
    public function groupStates(): array { return $this->states; }
    public function setGroupState(string $employerKey, string $titleKey, string $employer, string $title, string $state): void
    {
        $this->guard();
        if (!in_array($state, self::STATES, true)) { throw new InvalidArgumentException("состояние: $state"); }
        $state === 'normal' ? $this->states = array_diff_key($this->states, [$employerKey . "\0" . $titleKey => 1]) : $this->states[$employerKey . "\0" . $titleKey] = $state;
    }
    public array $desc = [];      // hh_id => ['text'=>?string, 'age'=>?float]
    public function setGroupStates(array $groups, string $state): int
    {
        $this->guard();
        $n = 0;
        foreach ($groups as [$ek, $tk]) {
            $k = $ek . "\0" . $tk;
            if ($state === 'hidden' && ($this->states[$k] ?? 'normal') === 'normal') { $this->states[$k] = 'hidden'; $n++; }
            if ($state === 'normal' && ($this->states[$k] ?? '') === 'hidden') { unset($this->states[$k]); $n++; }
        }
        return $n;
    }
    public function descRows(): array
    {
        $out = [];
        foreach ($this->rows as $r) {
            $d = $this->desc[$r['hh_id']] ?? null;
            if ($d) { $out[] = ['hh_id' => $r['hh_id'], 'title' => $r['title'], 'employer' => $r['employer'], 'has' => ($d['text'] ?? null) !== null, 'age' => $d['age'] ?? null, 'req' => (string)($d['req'] ?? 1)]; }
        }
        return $out;
    }
    public function requestDescription(int $hhId): bool
    {
        $this->guard();
        foreach ($this->rows as $r) { if ($r['hh_id'] == $hhId) { if (($this->desc[$hhId]['text'] ?? null) === null) { $this->desc[$hhId] = ['text' => null, 'age' => 0.0, 'req' => microtime(true)]; } return true; } }
        return false;
    }
    public function descriptions(array $hhIds): array { $o = []; foreach ($hhIds as $i) { if (($this->desc[$i]['text'] ?? null) !== null) { $o[$i] = $this->desc[$i]['text']; } } return $o; }
    public function saveDescription(int $hhId, string $description): void { $this->desc[$hhId] = ['text' => $description, 'age' => $this->desc[$hhId]['age'] ?? null, 'req' => $this->desc[$hhId]['req'] ?? 1]; }
    private function guard(): void { if ($this->fail) { throw new RuntimeException('база недоступна'); } }
    public function feedStats(): array { return $this->feeds; }
    public function setFeedEnabled(int $id, bool $enabled): void { $this->guard(); foreach ($this->feeds as &$f) { if ($f['id'] === $id) { $f['enabled'] = $enabled; } } }
    public function status(): array
    {
        return ['last_round' => ['feeds' => 55, 'ok' => 54, 'errors' => 1, 'skipped' => 2, 'new_vacancies' => 7, 'aborted' => false, 'finished_at' => '2026-10-21T10:20:00+03:00'],
            'day' => ['runs' => 5000, 'errors' => 3, 'losses' => 1, 'skipped' => 900], 'new_vacancies_day' => 640, 'enabled_feeds' => 56, 'all_feeds' => 57, 'vacancies' => 1800, 'last_run_at' => '2026-10-21 07:20:00+00'];
    }
}
