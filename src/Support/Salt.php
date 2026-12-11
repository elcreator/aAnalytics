<?php

namespace Elcreator\aAnalytics\Support;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The daily secret behind the visitor hash. One random 32-byte salt per day in `aa_salts`;
 * every older one is deleted on rotation, so a stored hash can neither be recomputed from an IP
 * nor linked to the same visitor on another day.
 *
 * "Day" is the PHP default timezone (the site's), so visitor-days line up with the report days.
 * Today's salt is created on first use if `aa:salt` has not run yet: one INSERT per day.
 */
final class Salt
{
    public const TABLE = 'aa_salts';

    public const BYTES = 32;

    /** @var array<string, string> day => salt; at most one entry */
    private static array $memo = [];

    public static function day(?DateTimeInterface $now = null): string
    {
        $now ??= Carbon::now();

        return DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d');
    }

    /** Today's salt; created when missing. Never an older day's salt and never a constant. */
    public static function current(?DateTimeInterface $now = null): string
    {
        $day = self::day($now);

        if (isset(self::$memo[$day])) {
            return self::$memo[$day];
        }

        $salt = self::read($day);

        if ($salt === null) {
            self::rotate($now);
            $salt = self::read($day);
        }

        if ($salt === null) {
            throw new \RuntimeException('aAnalytics could not create the salt for ' . $day . '.');
        }

        self::$memo = [$day => $salt];

        return $salt;
    }

    /**
     * Make sure today's salt exists and delete every older one. Idempotent, so the scheduler can
     * run it hourly and a missed midnight costs nothing.
     *
     * @return array{day: string, created: bool, deleted: int}
     */
    public static function rotate(?DateTimeInterface $now = null): array
    {
        $day = self::day($now);

        // insertOrIgnore, then re-read: two processes racing on the first hit agree on one salt.
        $created = DB::table(self::TABLE)->insertOrIgnore(['day' => $day, 'salt' => random_bytes(self::BYTES)]) > 0;
        $deleted = DB::table(self::TABLE)->where('day', '<', $day)->delete();

        self::$memo = [];

        return ['day' => $day, 'created' => $created, 'deleted' => $deleted];
    }

    /** Drop the in-process copy (tests, long-running workers after a rotation elsewhere). */
    public static function forget(): void
    {
        self::$memo = [];
    }

    private static function read(string $day): ?string
    {
        $salt = DB::table(self::TABLE)->where('day', $day)->value('salt');

        if (is_resource($salt)) {
            $salt = stream_get_contents($salt);
        }

        return is_string($salt) && strlen($salt) === self::BYTES ? $salt : null;
    }
}
