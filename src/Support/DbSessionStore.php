<?php

namespace Elcreator\aAnalytics\Support;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Live sessions in `aa_sessions_live`. Called from the deferred write phase, never while the
 * response is being produced. Two first hits of one visitor racing in parallel may open two
 * sessions; that is accepted rather than locking.
 */
final class DbSessionStore implements SessionStore
{
    public const TABLE = 'aa_sessions_live';

    private const PATH_LENGTH = 1024;

    public function touch(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout, array $hit = []): array
    {
        $now = self::format($at);
        $since = self::format(DateTimeImmutable::createFromInterface($at)->modify('-' . $timeout . ' seconds'));

        $row = DB::table(self::TABLE)
            ->where('site_key', $siteKey)
            ->where('visitor', $visitor)
            ->where('last_seen', '>=', $since)
            ->orderByDesc('last_seen')
            ->first(['session']);

        $docId = max(0, (int) ($hit['doc_id'] ?? 0));
        $path = substr((string) ($hit['path'] ?? ''), 0, self::PATH_LENGTH);

        if ($row !== null) {
            $id = is_resource($row->session) ? (string) stream_get_contents($row->session) : (string) $row->session;

            DB::table(self::TABLE)
                ->where('site_key', $siteKey)
                ->where('session', $id)
                ->update([
                    'last_seen' => $now,
                    'hits' => DB::raw('hits + 1'),
                    'exit_doc_id' => $docId,
                    'exit_path' => $path,
                ]);

            return ['id' => $id, 'new' => false];
        }

        $id = random_bytes(VisitorHash::BYTES);

        DB::table(self::TABLE)->insert([
            'site_key' => $siteKey,
            'session' => $id,
            'visitor' => $visitor,
            'started_at' => $now,
            'last_seen' => $now,
            'hits' => 1,
            'entry_doc_id' => $docId,
            'entry_path' => $path,
            'exit_doc_id' => $docId,
            'exit_path' => $path,
            'channel' => substr((string) ($hit['channel'] ?? ''), 0, 32),
            'country' => strtoupper(substr((string) ($hit['country'] ?? ''), 0, 2)),
            'device' => substr((string) ($hit['device'] ?? ''), 0, 16),
            'is_bot' => !empty($hit['is_bot']),
        ]);

        return ['id' => $id, 'new' => true];
    }

    public function find(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout): ?string
    {
        $row = DB::table(self::TABLE)
            ->where('site_key', $siteKey)
            ->where('visitor', $visitor)
            ->where('last_seen', '>=', self::format(DateTimeImmutable::createFromInterface($at)->modify('-' . $timeout . ' seconds')))
            ->orderByDesc('last_seen')
            ->first(['session']);

        if ($row === null) {
            return null;
        }

        return is_resource($row->session) ? (string) stream_get_contents($row->session) : (string) $row->session;
    }

    public function purge(DateTimeInterface $now, int $timeout): int
    {
        $before = self::format(DateTimeImmutable::createFromInterface($now)->modify('-' . $timeout . ' seconds'));

        return DB::table(self::TABLE)->where('last_seen', '<', $before)->delete();
    }

    private static function format(DateTimeInterface $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
