<?php
declare(strict_types=1);

/** GET без расширения curl: file_get_contents + stream context. */
class Http
{
    /** Нейтральное имя без адреса; контакт задаётся переменной HTTP_USER_AGENT (см. README). */
    public const DEFAULT_USER_AGENT = 'jobs-fetcher/1.0';

    public function __construct(
        private string $userAgent = self::DEFAULT_USER_AGENT,
        private int $timeout = 30,
    ) {
    }

    /** @return array{status:int,body:string,error:?string} status 0 — ответа не было (DNS, таймаут, битый адрес) */
    public function get(string $url, string $accept = 'application/rss+xml, application/xml, text/xml;q=0.9, */*;q=0.5', int $maxBytes = 0): array
    {
        $ctx = stream_context_create(['http' => [
            'method'          => 'GET',
            'header'          => "User-Agent: {$this->userAgent}\r\nAccept: $accept\r\n",
            'timeout'         => $this->timeout,
            'ignore_errors'   => true, // тело и код 4xx/5xx читаем, а не получаем false
            'follow_location' => 1,
            'max_redirects'   => 3,
        ]]);
        $http_response_header = null;
        error_clear_last();
        $lock = self::lock();
        try {
            $body = $maxBytes > 0 ? @file_get_contents($url, false, $ctx, 0, $maxBytes) : @file_get_contents($url, false, $ctx);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        $status = 0;
        // После редиректа в заголовках несколько «HTTP/…» — нужна последняя.
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int)$m[1];
            }
        }
        if ($body === false || $status === 0) {
            $err = error_get_last()['message'] ?? 'нет ответа';
            return ['status' => 0, 'body' => '', 'error' => $err];
        }
        return ['status' => $status, 'body' => $body, 'error' => null];
    }

    /**
     * Общий замок на время самого запроса: обход лент и подтягивание описаний (два процесса) не бьют в hh одновременно.
     * Fail-open: не открылся или не взялся за минуту — запрос идёт без замка, сбор из-за замка не встанет.
     * @return resource|null
     */
    private static function lock()
    {
        $f = @fopen(sys_get_temp_dir() . '/hh-http.lock', 'c');
        if (!$f) {
            return null;
        }
        for ($i = 0; $i < 600; $i++) {
            if (flock($f, LOCK_EX | LOCK_NB)) {
                return $f;
            }
            usleep(100_000);
        }
        fclose($f);
        return null;
    }
}
