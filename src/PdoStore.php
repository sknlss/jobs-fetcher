<?php
declare(strict_types=1);

final class PdoStore implements Store
{
    private function __construct(private PDO $db)
    {
    }

    public static function connect(array $env, string $schemaPath): self
    {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $env['DB_HOST'] ?? 'db', $env['DB_PORT'] ?? '5432', $env['DB_NAME'] ?? 'jobs');
        $db = new PDO($dsn, $env['DB_USER'] ?? '', $env['DB_PASSWORD'] ?? '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // Схема применяется при каждом подключении; advisory-lock — чтобы демон и ручная команда не столкнулись.
        $db->query('SELECT pg_advisory_lock(35001)');
        try {
            $db->exec((string)file_get_contents($schemaPath));
        } finally {
            $db->query('SELECT pg_advisory_unlock(35001)');
        }
        return new self($db);
    }

    public function pdo(): PDO
    {
        return $this->db;
    }

    public function enabledFeeds(): array
    {
        $rows = $this->db->query(
            'SELECT f.id, f.name, f.url, f.parent_id,
                    EXISTS (SELECT 1 FROM runs r WHERE r.feed_id = f.id AND r.http_status = 200 AND r.items_count IS NOT NULL) AS ever_ok
               FROM feeds f WHERE f.enabled ORDER BY f.id'
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['parent_id'] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
            $r['ever_ok'] = self::truthy($r['ever_ok']);
        }
        return $rows;
    }

    public function allFeeds(): array
    {
        $rows = $this->db->query('SELECT id, url, parent_id FROM feeds ORDER BY id')->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['parent_id'] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        }
        return $rows;
    }

    public function setParent(int $feedId, ?int $parentId): void
    {
        $this->db->prepare('UPDATE feeds SET parent_id = ? WHERE id = ?')->execute([$parentId, $feedId]);
    }

    public function recordSkip(int $feedId): void
    {
        $this->db->prepare('INSERT INTO runs (feed_id, skipped) VALUES (?, true)')->execute([$feedId]);
    }

    public function setState(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO state (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value')
            ->execute([$key, $value]);
    }

    public function findFeed(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, name, url FROM feeds WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function feedNames(): array
    {
        return $this->db->query('SELECT name FROM feeds')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function addFeed(string $name, string $url): bool
    {
        $st = $this->db->prepare('INSERT INTO feeds (name, url) VALUES (?, ?) ON CONFLICT (url) DO NOTHING');
        $st->execute([$name, $url]);
        return $st->rowCount() === 1;
    }

    public function recordSuccess(int $feedId, int $status, int $itemsCount, array $records, ?string $note): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT EXISTS (SELECT 1 FROM runs WHERE feed_id = ? AND http_status = 200 AND items_count IS NOT NULL)");
            $st->execute([$feedId]);
            $firstVisit = !self::truthy($st->fetchColumn());

            // У известной вакансии двигается только last_seen_at. (xmax = 0) — признак «строка вставлена, а не обновлена».
            $upsert = $this->db->prepare(
                'INSERT INTO vacancies (hh_id, published_at, created_on, title, employer, region, salary_text, url, raw_description)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (hh_id) DO UPDATE SET last_seen_at = now()
                 RETURNING id, (xmax = 0) AS inserted'
            );
            $hit = $this->db->prepare('INSERT INTO hits (feed_id, vacancy_id) VALUES (?, ?) ON CONFLICT DO NOTHING');

            $newHits = $newVac = 0;
            foreach ($records as $r) {
                $upsert->execute([
                    $r['hh_id'], $r['pub_date'], $r['created_on'], self::clean($r['title']), self::clean($r['employer']),
                    self::clean($r['region']), self::clean($r['salary_text']), $r['url'], self::clean($r['raw_description']),
                ]);
                $row = $upsert->fetch();
                if (self::truthy($row['inserted'])) {
                    $newVac++;
                }
                $hit->execute([$feedId, $row['id']]);
                $newHits += $hit->rowCount();
            }

            $allNew = $itemsCount > 0 && $newHits === $itemsCount;
            $this->db->prepare(
                'INSERT INTO runs (feed_id, http_status, items_count, new_hits, new_vacancies, all_new, first_visit, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$feedId, $status, $itemsCount, $newHits, $newVac, $allNew ? 'true' : 'false', $firstVisit ? 'true' : 'false', $note]);
            $this->db->prepare('UPDATE feeds SET last_crawled_at = now() WHERE id = ?')->execute([$feedId]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return ['new_hits' => $newHits, 'new_vacancies' => $newVac, 'all_new' => $allNew, 'first_visit' => $firstVisit];
    }

    public function recordFailure(int $feedId, int $status, string $error, bool $disable): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO runs (feed_id, http_status, error) VALUES (?, ?, ?)')->execute([$feedId, $status, $error]);
            $this->db->prepare('UPDATE feeds SET last_crawled_at = now() WHERE id = ?')->execute([$feedId]);
            if ($disable) {
                $this->db->prepare('UPDATE feeds SET enabled = false, disabled_reason = ? WHERE id = ?')->execute([$error, $feedId]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function newVacancies(bool $advance): array
    {
        $st = $this->db->query("SELECT value FROM state WHERE key = 'new_cursor'");
        $cursor = (int)($st->fetchColumn() ?: 0);
        $st = $this->db->prepare(
            "SELECT v.id, v.hh_id, v.first_seen_at, v.published_at, v.title, v.employer, v.region, v.salary_text, v.url, v.raw_description,
                    (SELECT string_agg(h.feed_id::text, ',' ORDER BY h.feed_id) FROM hits h WHERE h.vacancy_id = v.id) AS feed_ids,
                    (SELECT string_agg(DISTINCT COALESCE(f.parent_id, f.id)::text, ',') FROM hits h JOIN feeds f ON f.id = h.feed_id WHERE h.vacancy_id = v.id) AS family_ids,
                    (SELECT string_agg(f.name, E'\\x1f' ORDER BY f.id) FROM hits h JOIN feeds f ON f.id = h.feed_id WHERE h.vacancy_id = v.id) AS feed_names
               FROM vacancies v WHERE v.id > ? ORDER BY v.id"
        );
        $st->execute([$cursor]);
        $rows = $st->fetchAll();
        if ($advance && $rows) {
            $this->db->prepare(
                "INSERT INTO state (key, value) VALUES ('new_cursor', ?) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value"
            )->execute([(string)max(array_column($rows, 'id'))]);
        }
        return $rows;
    }

    /** boolean из pdo_pgsql бывает bool или 't'/'f' в зависимости от версии. */
    private static function truthy(mixed $v): bool
    {
        return in_array($v, [true, 't', 'true', 1, '1'], true);
    }

    /** Postgres не принимает NUL-байты в text. */
    private static function clean(?string $s): ?string
    {
        return $s === null ? null : str_replace("\0", '', $s);
    }
}
