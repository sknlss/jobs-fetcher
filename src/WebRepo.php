<?php
declare(strict_types=1);

/** Всё, что нужно веб-страницам и командам правил от базы. Реализации: PdoRepo и tests/FakeRepo. */
interface WebRepo
{
    /** Состояния группы. Нет строки = normal. */
    public const STATES = ['normal', 'hidden', 'interesting'];

    /** @return list<array{id:int,label:string,field:string,pattern:string,enabled:bool}> */
    public function rules(): array;

    /** Upsert по (метка, поле): шаблон и флаг берутся из файла. @return array{inserted:int,updated:int} */
    public function importRules(array $rules): array;

    public function setRuleEnabled(int $id, bool $enabled): void;

    /** Вакансии, появившиеся в [from, to). Поля: см. Listing::group (feed_ids и family_ids обязательны). */
    public function rowsBetween(?DateTimeImmutable $from, ?DateTimeImmutable $to, bool $withDescription): array;

    /** Вся база порциями (для подсчёта по правилам). @return iterable<list<array>> */
    public function batches(bool $withDescription): iterable;

    /** Группы с заданным состоянием (нет в списке = обычная). @return array<string,string> "employer_key\0title_key" => 'hidden'|'interesting' */
    public function groupStates(): array;

    /** state: normal (строка удаляется) | hidden | interesting. */
    public function setGroupState(string $employerKey, string $titleKey, string $employer, string $title, string $state): void;

    /** @return list<array> id,name,enabled,disabled_reason,parent_id,last_crawled_at,total,uniq,losses,errors,skipped */
    public function feedStats(): array;

    public function setFeedEnabled(int $id, bool $enabled): void;

    /** @return array{last_round:?array,day:array,new_vacancies_day:int,enabled_feeds:int,all_feeds:int,vacancies:int,last_run_at:?string} */
    public function status(): array;

    /** Массово: hidden — только группы, которые сейчас обычные; normal — только те, что сейчас hidden (interesting не трогаем). @param list<array{0:string,1:string,2:string,3:string}> $groups [ek, tk, employer, title] @return int сколько изменено */
    public function setGroupStates(array $groups, string $state): int;

    /** Записи, по которым был запрос описания или уже есть текст (по всей базе, не по периоду). age — секунд с запроса (по часам базы), req — метка запроса. @return list<array{hh_id:int,title:?string,employer:?string,has:bool,age:?float,req:?string}> */
    public function descRows(): array;

    /** Проставить время запроса (только если текста у записи нет). false — такой hh_id не найден. */
    public function requestDescription(int $hhId): bool;

    /** @param list<int> $hhIds @return array<int,string> hh_id → текст описания (как лежит: HTML из JobPosting) */
    public function descriptions(array $hhIds): array;

    /** Сохранить описание (непустое) в запись. */
    public function saveDescription(int $hhId, string $description): void;
}
