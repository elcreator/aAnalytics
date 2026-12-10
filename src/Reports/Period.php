<?php

namespace Elcreator\aAnalytics\Reports;

use Carbon\Carbon;
use DateTimeImmutable;

/**
 * An inclusive range of report days and the equally long range right before it (the comparison).
 * Days are in the PHP default timezone, like the rollups. Anything that is not a valid `Y-m-d`
 * falls back to the preset; ranges are capped so one page load never scans years of rollups.
 */
final class Period
{
    public const PRESETS = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90];

    public const DEFAULT = '30d';

    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $preset,
    ) {
    }

    /** @param string|null $preset one of PRESETS, or `custom` with `$from`/`$to` */
    public static function make(?string $preset = null, ?string $from = null, ?string $to = null, ?\DateTimeInterface $now = null): self
    {
        $today = self::day($now ?? Carbon::now());
        $from = self::valid($from);
        $to = self::valid($to);

        if ($preset === 'custom' || ($preset === null && ($from !== null || $to !== null))) {
            $to ??= $today;
            $from ??= min($to, $today);

            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }

            $to = min($to, $today);
            $from = min($from, $to);

            if (self::length($from, $to) > self::MAX_DAYS) {
                $from = self::shift($to, -(self::MAX_DAYS - 1));
            }

            return new self($from, $to, 'custom');
        }

        $preset = isset(self::PRESETS[$preset]) ? $preset : self::DEFAULT;

        return new self(self::shift($today, -(self::PRESETS[$preset] - 1)), $today, $preset);
    }

    public function days(): int
    {
        return self::length($this->from, $this->to);
    }

    /** The same number of days ending the day before `from`. */
    public function previous(): self
    {
        $to = self::shift($this->from, -1);

        return new self(self::shift($to, -($this->days() - 1)), $to, $this->preset);
    }

    /** @return list<string> every day of the range, in order */
    public function each(): array
    {
        $out = [];

        for ($day = $this->from; $day <= $this->to; $day = self::shift($day, 1)) {
            $out[] = $day;
        }

        return $out;
    }

    public static function valid(?string $day): ?string
    {
        if ($day === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $parsed !== false && $parsed->format('Y-m-d') === $day ? $day : null;
    }

    public static function day(\DateTimeInterface $now): string
    {
        return DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d');
    }

    private static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    private static function length(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) (new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->days + 1;
    }
}
