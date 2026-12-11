<?php

namespace Elcreator\aAnalytics\Reports;

use Carbon\Carbon;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Support\Facades\DB;

/**
 * Manual notes on the timeline (`aa_annotations`, kind `note`): "new campaign", "site moved".
 * Stored at noon of their day, so a timezone shift of a few hours never moves one to the next
 * day. Other cards may add kinds (deploys, incidents); this class lists all of them.
 */
final class Annotations
{
    public const TABLE = 'aa_annotations';

    public const MAX_TEXT = 255;

    /** @return list<array{id: int, day: string, kind: string, text: string}> oldest first */
    public static function between(string $siteKey, string $from, string $to): array
    {
        return DB::table(self::TABLE)
            ->where('site_key', SiteKey::normalise($siteKey))
            ->where('ts', '>=', $from . ' 00:00:00')
            ->where('ts', '<=', $to . ' 23:59:59')
            ->orderBy('ts')
            ->orderBy('id')
            ->get(['id', 'ts', 'kind', 'text'])
            ->map(static fn ($row) => [
                'id' => (int) $row->id,
                'day' => substr((string) $row->ts, 0, 10),
                'kind' => (string) $row->kind,
                'text' => (string) $row->text,
            ])
            ->all();
    }

    /** @return int|null the new id; null when the day or the text is not acceptable */
    public static function add(string $siteKey, ?string $day, ?string $text, ?int $userId = null): ?int
    {
        $day = Period::valid($day);
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');

        if ($day === null || $text === '') {
            return null;
        }

        return (int) DB::table(self::TABLE)->insertGetId([
            'ts' => $day . ' 12:00:00',
            'site_key' => SiteKey::normalise($siteKey),
            'kind' => 'note',
            'text' => mb_substr($text, 0, self::MAX_TEXT),
            'meta' => json_encode(['user' => $userId, 'at' => Carbon::now()->format('Y-m-d H:i:s')]),
        ]);
    }

    /** Only manual notes of this site: other kinds belong to the cards that write them. */
    public static function delete(string $siteKey, int $id): bool
    {
        return DB::table(self::TABLE)
            ->where('id', $id)
            ->where('site_key', SiteKey::normalise($siteKey))
            ->where('kind', 'note')
            ->delete() > 0;
    }
}
