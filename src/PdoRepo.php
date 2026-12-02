<?php
declare(strict_types=1);

final class PdoRepo implements WebRepo
{
    private const ERR = "error IS NOT NULL AND (http_status IS DISTINCT FROM 200 OR items_count IS NULL)";
    private const LOSS = "all_new AND NOT first_visit AND items_count >= 20";

    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec("SET TIME ZONE 'UTC'");
    }

    /** Подключение без применения схемы: её применяют демон и команда migrate, не веб. */
    public static function connect(array $env): self
    {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $env['DB_HOST'] ?? 'db', $env['DB_PORT'] ?? '5432', $env['DB_NAME'] ?? 'jobs');
        return new self(new PDO($dsn, $env['DB_USER'] ?? '', $env['DB_PASSWORD'] ?? ''));
    }

    public function rules(): array
    {
        $rows = $this->db->query('SELECT id, label, field, pattern, enabled FROM rules ORDER BY id')->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['enabled'] = self::bool($r['enabled']);
        }
        return $rows;
    }

    public function importRules(array $rules): array
    {
        $ins = $upd = 0;
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'INSERT INTO rules (label, field, pattern, enabled) VALUES (?, ?, ?, ?)
                 ON CONFLICT (label, field) DO UPDATE SET pattern = EXCLUDED.pattern, enabled = EXCLUDED.enabled
                 RETURNING (xmax = 0) AS inserted'
            );
            foreach ($rules as $r) {
                $st->execute([$r['label'], $r['field'], $r['pattern'], $r['enabled'] ? 'true' : 'false']);
                self::bool($st->fetchColumn()) ? $ins++ : $upd++;
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['inserted' => $ins, 'updated' => $upd];
    }

    public function setRuleEnabled(int $id, bool $enabled): void
    {
        $this->db->prepare('UPDATE rules SET enabled = ? WHERE id = ?')->execute([$enabled ? 'true' : 'false', $id]);
    }

    private function select(bool $withDescription): string
    {
        return 'SELECT v.id, v.hh_id, v.first_seen_at, v.title, v.employer, v.region, v.salary_text, v.url,
                       (SELECT string_agg(h.feed_id::text, \',\') FROM hits h WHERE h.vacancy_id = v.id) AS feed_ids,
                       (SELECT string_agg(DISTINCT COALESCE(f.parent_id, f.id)::text, \',\') FROM hits h JOIN feeds f ON f.id = h.feed_id WHERE h.vacancy_id = v.id) AS family_ids'
            . ($withDescription ? ', v.raw_description' : '') . ' FROM vacancies v';
    }

    public function rowsBetween(?DateTimeImmutable $from, ?DateTimeImmutable $to, bool $withDescription): array
    {
        $st = $this->db->prepare($this->select($withDescription) . ' WHERE (?::timestamptz IS NULL OR v.first_seen_at >= ?::timestamptz)
            AND (?::timestamptz IS NULL OR v.first_seen_at < ?::timestamptz) ORDER BY v.id');
        $f = $from?->format('c');
        $t = $to?->format('c');
        $st->execute([$f, $f, $t, $t]);
        return $st->fetchAll();
    }

    public function batches(bool $withDescription): iterable
    {
        $last = 0;
        $st = $this->db->prepare($this->select($withDescription) . ' WHERE v.id > ? ORDER BY v.id LIMIT 2000');
        while (true) {
            $st->execute([$last]);
            $rows = $st->fetchAll();
            if (!$rows) {
                return;
            }
            $last = (int)end($rows)['id'];
            yield $rows;
        }
    }

    public function groupStates(): array
    {
        $out = [];
        foreach ($this->db->query("SELECT employer_key, title_key, state FROM group_state WHERE state <> 'normal'")->fetchAll() as $r) {
            $out[$r['employer_key'] . "\0" . $r['title_key']] = $r['state'];
        }
        return $out;
    }

    public function setGroupState(string $employerKey, string $titleKey, string $employer, string $title, string $state): void
    {
        if (!in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException("неизвестное состояние группы: $state");
        }
        if ($state === 'normal') {
            $this->db->prepare('DELETE FROM group_state WHERE employer_key = ? AND title_key = ?')->execute([$employerKey, $titleKey]);
            return;
        }
        $this->db->prepare(
            'INSERT INTO group_state (employer_key, title_key, state, employer, title) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (employer_key, title_key) DO UPDATE SET state = EXCLUDED.state, updated_at = now()'
        )->execute([$employerKey, $titleKey, $state, $employer, $title]);
    }

    public function setGroupStates(array $groups, string $state): int
    {
        if (!in_array($state, ['hidden', 'normal'], true)) {
            throw new InvalidArgumentException("массово можно только hidden или normal: $state");
        }
        $n = 0;
        $this->db->beginTransaction();
        try {
            $st = $state === 'hidden'
                ? $this->db->prepare("INSERT INTO group_state (employer_key, title_key, state, employer, title) VALUES (?, ?, 'hidden', ?, ?)
                    ON CONFLICT (employer_key, title_key) DO UPDATE SET state = 'hidden', updated_at = now() WHERE group_state.state = 'normal'")
                : $this->db->prepare("DELETE FROM group_state WHERE employer_key = ? AND title_key = ? AND state = 'hidden'");
            foreach ($groups as [$ek, $tk, $e, $t]) {
                $st->execute($state === 'hidden' ? [$ek, $tk, $e, $t] : [$ek, $tk]);
                $n += $st->rowCount();
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $n;
    }

    public function descRows(): array
    {
        $rows = $this->db->query(
            'SELECT hh_id, title, employer, (description IS NOT NULL) AS has,
                    extract(epoch FROM now() - desc_requested_at) AS age, extract(epoch FROM desc_requested_at)::text AS req
               FROM vacancies WHERE desc_requested_at IS NOT NULL OR description IS NOT NULL'
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['hh_id'] = (int)$r['hh_id'];
            $r['has'] = self::bool($r['has']);
            $r['age'] = $r['age'] === null ? null : (float)$r['age'];
        }
        return $rows;
    }

    public function requestDescription(int $hhId): bool
    {
        $st = $this->db->prepare('UPDATE vacancies SET desc_requested_at = now() WHERE hh_id = ? AND description IS NULL');
        $st->execute([$hhId]);
        if ($st->rowCount() > 0) {
            return true;
        }
        $ex = $this->db->prepare('SELECT 1 FROM vacancies WHERE hh_id = ?');
        $ex->execute([$hhId]);
        return (bool)$ex->fetchColumn();
    }

    public function descriptions(array $hhIds): array
    {
        if (!$hhIds) {
            return [];
        }
        $ids = implode(',', array_map('intval', $hhIds));
        $out = [];
        foreach ($this->db->query("SELECT hh_id, description FROM vacancies WHERE description IS NOT NULL AND hh_id IN ($ids)")->fetchAll() as $r) {
            $out[(int)$r['hh_id']] = $r['description'];
        }
        return $out;
    }

    public function saveDescription(int $hhId, string $description): void
    {
        if (trim($description) === '') {
            throw new InvalidArgumentException('пустое описание не сохраняю');
        }
        $this->db->prepare('UPDATE vacancies SET description = ? WHERE hh_id = ? AND description IS NULL')->execute([$description, $hhId]);
    }

    public function feedStats(): array
    {
        $rows = $this->db->query(
            'SELECT f.id, f.name, f.enabled, f.disabled_reason, f.parent_id, f.last_crawled_at,
                    COALESCE(h.total, 0) AS total, COALESCE(h.uniq, 0) AS uniq,
                    COALESCE(r.losses, 0) AS losses, COALESCE(r.errors, 0) AS errors, COALESCE(r.skipped, 0) AS skipped
               FROM feeds f
          LEFT JOIN (SELECT feed_id, count(*) AS total, count(*) FILTER (WHERE n = 1) AS uniq
                       FROM (SELECT feed_id, count(*) OVER (PARTITION BY vacancy_id) AS n FROM hits) x
                      GROUP BY feed_id) h ON h.feed_id = f.id
          LEFT JOIN (SELECT feed_id,
                            count(*) FILTER (WHERE ' . self::LOSS . ') AS losses,
                            count(*) FILTER (WHERE ' . self::ERR . ') AS errors,
                            count(*) FILTER (WHERE skipped) AS skipped
                       FROM runs GROUP BY feed_id) r ON r.feed_id = f.id
           ORDER BY f.id'
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['enabled'] = self::bool($r['enabled']);
            foreach (['total', 'uniq', 'losses', 'errors', 'skipped'] as $k) {
                $r[$k] = (int)$r[$k];
            }
        }
        return $rows;
    }

    public function setFeedEnabled(int $id, bool $enabled): void
    {
        $this->db->prepare('UPDATE feeds SET enabled = ?, disabled_reason = ? WHERE id = ?')
            ->execute([$enabled ? 'true' : 'false', $enabled ? null : 'выключена вручную через веб', $id]);
    }

    public function status(): array
    {
        $day = $this->db->query(
            "SELECT count(*) FILTER (WHERE NOT skipped) AS runs, count(*) FILTER (WHERE " . self::ERR . ") AS errors,
                    count(*) FILTER (WHERE " . self::LOSS . ") AS losses, count(*) FILTER (WHERE skipped) AS skipped
               FROM runs WHERE ran_at > now() - interval '24 hours'"
        )->fetch();
        $round = $this->db->query("SELECT value FROM state WHERE key = 'last_round'")->fetchColumn();
        return [
            'last_round' => $round ? json_decode((string)$round, true) : null,
            'day' => array_map('intval', $day),
            'new_vacancies_day' => (int)$this->db->query("SELECT count(*) FROM vacancies WHERE first_seen_at > now() - interval '24 hours'")->fetchColumn(),
            'enabled_feeds' => (int)$this->db->query('SELECT count(*) FROM feeds WHERE enabled')->fetchColumn(),
            'all_feeds' => (int)$this->db->query('SELECT count(*) FROM feeds')->fetchColumn(),
            'vacancies' => (int)$this->db->query('SELECT count(*) FROM vacancies')->fetchColumn(),
            'last_run_at' => $this->db->query('SELECT max(ran_at) FROM runs')->fetchColumn() ?: null,
        ];
    }

    private static function bool(mixed $v): bool
    {
        return in_array($v, [true, 't', 'true', 1, '1'], true);
    }
}
