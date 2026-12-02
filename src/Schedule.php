<?php
declare(strict_types=1);

/** Дневной и ночной интервал обхода. Ночь задаётся по местному времени SCHEDULE_TZ (по умолчанию Москва). */
final class Schedule
{
    public function __construct(
        public readonly int $dayMinutes = 15,
        public readonly int $nightMinutes = 60,
        public readonly string $nightStart = '00:00',
        public readonly string $nightEnd = '07:00',
        public readonly string $tz = 'Europe/Moscow',
    ) {
        foreach ([$dayMinutes, $nightMinutes] as $m) {
            if ($m < 1) {
                throw new InvalidArgumentException('интервал должен быть не меньше 1 минуты');
            }
        }
        self::minutesOfDay($nightStart);
        self::minutesOfDay($nightEnd);
        new DateTimeZone($tz); // бросит исключение на неизвестной зоне
    }

    public static function fromEnv(array $env): self
    {
        return new self(
            (int)($env['INTERVAL_MINUTES'] ?? 15),
            (int)($env['NIGHT_INTERVAL_MINUTES'] ?? 60),
            (string)($env['NIGHT_START'] ?? '00:00'),
            (string)($env['NIGHT_END'] ?? '07:00'),
            (string)($env['SCHEDULE_TZ'] ?? 'Europe/Moscow'),
        );
    }

    public function isNight(DateTimeImmutable $now): bool
    {
        $s = self::minutesOfDay($this->nightStart);
        $e = self::minutesOfDay($this->nightEnd);
        if ($s === $e) {
            return false; // ночи нет
        }
        $local = $now->setTimezone(new DateTimeZone($this->tz));
        $m = (int)$local->format('G') * 60 + (int)$local->format('i');
        return $s < $e ? ($m >= $s && $m < $e) : ($m >= $s || $m < $e);
    }

    public function intervalSeconds(DateTimeImmutable $now): int
    {
        return ($this->isNight($now) ? $this->nightMinutes : $this->dayMinutes) * 60;
    }

    /**
     * Сколько ждать после обхода, начатого в $startedAt. Ночью не спим мимо утра:
     * если следующий заход по ночному интервалу пришёлся бы после конца ночи, просыпаемся ровно в её конец.
     */
    public function waitSeconds(DateTimeImmutable $startedAt, DateTimeImmutable $now): int
    {
        $target = $startedAt->getTimestamp() + $this->intervalSeconds($startedAt);
        if ($this->isNight($startedAt)) {
            $end = $this->nextLocalTime($startedAt, $this->nightEnd)->getTimestamp();
            $target = min($target, $end);
        }
        return max(1, $target - $now->getTimestamp());
    }

    private function nextLocalTime(DateTimeImmutable $after, string $hhmm): DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        $t = $after->setTimezone(new DateTimeZone($this->tz))->setTime($h, $m, 0);
        return $t > $after ? $t : $t->modify('+1 day');
    }

    private static function minutesOfDay(string $hhmm): int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $hhmm, $m)) {
            throw new InvalidArgumentException("время должно быть ЧЧ:ММ, а не «{$hhmm}»");
        }
        return (int)$m[1] * 60 + (int)$m[2];
    }
}
