<?php
declare(strict_types=1);

/**
 * Быстрый цикл подтягивания описаний. Очередь — это сами запросы в vacancies (desc_requested_at есть, description нет, возраст меньше порога).
 * Ошибок в базу не пишем: «уже пробовал этот запрос» помнится только в памяти процесса.
 */
final class DescFetcher
{
    /** @var array<int,string> hh_id → метка запроса, который уже пробовали */
    private array $tried = [];
    private float $pausedUntil = 0.0;
    private int $backoff429 = 0;

    /** @param callable(string):void|null $log */
    public function __construct(private WebRepo $repo, private Http $http, private int $retry, private float $pause = 2.0, private $log = null, private $sleep = 'usleep')
    {
    }

    /** Один шаг: взять самый старый запрос и сходить за ним. true — был запрос к hh (после него нужна пауза). */
    public function step(): bool
    {
        if (microtime(true) < $this->pausedUntil) {
            return false;
        }
        $rows = $this->repo->descRows();
        $ready = [];
        foreach (Desc::byGroup($rows, $this->retry) as $k => $g) {
            $ready[$k] = $g['state'] === 'ready';
        }
        $pending = array_filter($rows, fn($r) => !$r['has'] && $r['age'] !== null && $r['age'] < $this->retry && ($this->tried[$r['hh_id']] ?? null) !== (string)$r['req']);
        usort($pending, fn($a, $b) => $b['age'] <=> $a['age']);
        foreach ($pending as $r) {
            [$ek, $tk] = Listing::key($r['employer'], $r['title']);
            if ($ready[$ek . "\0" . $tk] ?? false) {
                continue; // у какой-то копии группы текст уже есть: повторно не ходим
            }
            $this->tried[$r['hh_id']] = (string)$r['req'];
            $res = $this->http->get('https://hh.ru/vacancy/' . $r['hh_id'], 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5', 8_000_000);
            if ($res['status'] === 403 && Desc::isForbiddenStub($res['body'])) {
                // Заглушка «вакансия недоступна»: ответ постоянный, это не блокировка. Пишем короткий текст — запрос выполнен.
                $this->repo->saveDescription((int)$r['hh_id'], Desc::CLOSED_TEXT);
                $this->say("описания: {$r['hh_id']} — вакансия закрыта (403 с заглушкой), записал пометку, иду дальше");
            } elseif ($res['status'] === 403) {
                $this->pausedUntil = microtime(true) + 1800; // неизвестный 403 = возможная блокировка: не повторять, пауза на всё подтягивание
                $this->say("описания: HTTP 403 на {$r['hh_id']}, не повторяю, подтягивание на паузе 30 мин");
            } elseif ($res['status'] === 429) {
                $this->backoff429++;
                unset($this->tried[$r['hh_id']]);
                if ($this->backoff429 > 3) {
                    $this->tried[$r['hh_id']] = (string)$r['req'];
                    $this->backoff429 = 0;
                    $this->say("описания: HTTP 429 три раза подряд, запрос {$r['hh_id']} бросаю");
                } else {
                    $this->pausedUntil = microtime(true) + 30 * (2 ** ($this->backoff429 - 1));
                    $this->say("описания: HTTP 429, пауза {$this->backoff429}-я с удвоением");
                }
            } elseif ($res['status'] !== 200) {
                $this->say("описания: {$r['hh_id']} — HTTP {$res['status']} {$res['error']}");
            } else {
                $this->backoff429 = 0;
                $text = Desc::extract($res['body']);
                if ($text === null) {
                    $this->say("описания: {$r['hh_id']} — в странице нет описания JobPosting, ничего не пишу");
                } else {
                    $this->repo->saveDescription((int)$r['hh_id'], $text);
                    $this->say("описания: {$r['hh_id']} получено, " . strlen($text) . ' байт');
                }
            }
            return true;
        }
        return false;
    }

    private function say(string $m): void
    {
        if ($this->log) {
            ($this->log)($m);
        }
    }
}
