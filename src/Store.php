<?php
declare(strict_types=1);

/** Всё, что сборщик делает с базой. Реализации: PdoStore (Postgres) и tests/MemoryStore. */
interface Store
{
    /**
     * Включённые ленты по порядку id.
     * ever_ok — был ли у ленты хоть один успешный заход (лента без истории не пропускается).
     * @return list<array{id:int,name:string,url:string,parent_id:?int,ever_ok:bool}>
     */
    public function enabledFeeds(): array;

    /** @return list<array{id:int,url:string,parent_id:?int}> все ленты, включая выключенные */
    public function allFeeds(): array;

    public function setParent(int $feedId, ?int $parentId): void;

    /** Строка в runs: заход пропущен, потому что родитель не принёс новых. */
    public function recordSkip(int $feedId): void;

    public function setState(string $key, string $value): void;

    /** @return array{id:int,name:string,url:string}|null */
    public function findFeed(int $id): ?array;

    /** @return list<string> */
    public function feedNames(): array;

    /** true, если лента добавлена; false, если такой адрес уже есть. */
    public function addFeed(string $name, string $url): bool;

    /**
     * Одна транзакция: вакансии, hits, строка в runs, last_crawled_at.
     * @param list<array> $records результат FeedParser::record()
     * @return array{new_hits:int,new_vacancies:int,all_new:bool,first_visit:bool}
     */
    public function recordSuccess(int $feedId, int $status, int $itemsCount, array $records, ?string $note): array;

    /** Строка в runs с ошибкой; $disable — выключить ленту (403). */
    public function recordFailure(int $feedId, int $status, string $error, bool $disable): void;

    /**
     * Вакансии с прошлого вызова. $advance — сдвинуть курсор.
     * @return list<array>
     */
    public function newVacancies(bool $advance): array;
}
