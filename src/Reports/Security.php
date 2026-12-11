<?php

namespace Elcreator\aAnalytics\Reports;

use Carbon\Carbon;
use Elcreator\aAnalytics\Security\Digest;
use Elcreator\aAnalytics\Security\Policy;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * The Security tab: the live feed of evidence, the actors table (filtered by state, or the
 * suggestions), one actor's evidence timeline, and the CSV export. Read-only; actions go
 * through {@see Responder::manual()}.
 */
final class Security
{
    public const FILTERS = ['all', 'suggested', 'observe', 'challenge', 'block', 'allow'];

    public const FEED = 50;

    public const ACTORS = 100;

    public const TIMELINE = 100;

    public const EXPORT = 10000;

    /** @return array<string, mixed> */
    public static function build(?string $filter = null, ?string $actor = null, ?\DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now());
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';
        Policy::reset();

        return [
            'mode' => Config::securityMode(),
            'thresholds' => ['challenge' => Config::securityStateThreshold(Policy::CHALLENGE), 'block' => Config::securityStateThreshold(Policy::BLOCK)],
            'ttl' => ['challenge' => Config::securityTtl(Policy::CHALLENGE), 'block' => Config::securityTtl(Policy::BLOCK)],
            'counts' => Digest::counts($now),
            'filter' => $filter,
            'feed' => self::feed(),
            'actors' => array_map([self::class, 'row'], self::actors($filter, self::ACTORS)->all()),
            'actor' => $actor !== null ? self::actor($actor) : null,
        ];
    }

    /** @return list<array{ts: string, key: string, ip: string, detector: string, delta: int, reason: string}> */
    public static function feed(int $limit = self::FEED): array
    {
        return DB::table('aa_actor_evidence')->orderByDesc('id')->limit($limit)->get()
            ->map(static fn ($row) => ['ts' => (string) $row->ts, 'key' => (string) $row->actor_key, 'ip' => Responder::display((string) $row->actor_key)] + self::evidence($row))
            ->all();
    }

    /** One actor with its timeline, newest first; null when unknown. */
    public static function actor(string $target): ?array
    {
        $key = Responder::resolve($target);
        $row = $key !== null ? DB::table('aa_actors')->where('key', $key['key'])->first() : null;

        if ($row === null) {
            return null;
        }

        $timeline = DB::table('aa_actor_evidence')->where('actor_key', $row->key)->orderByDesc('ts')->orderByDesc('id')->limit(self::TIMELINE)->get()
            ->map(static fn ($e) => ['ts' => (string) $e->ts] + self::evidence($e))
            ->all();

        return self::row($row) + ['timeline' => $timeline, 'counters' => is_string($row->counters) ? (json_decode($row->counters, true) ?: []) : []];
    }

    /** CSV of the actors (score order); cells that a spreadsheet would run as a formula are quoted with `'`. */
    public static function csv(string $filter = 'all'): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['ip', 'kind', 'score', 'status', 'status_until', 'recommended', 'first_seen', 'last_seen', 'verified_bot', 'edge_ref', 'note'], ',', '"', '');

        foreach (self::actors(in_array($filter, self::FILTERS, true) ? $filter : 'all', self::EXPORT) as $actor) {
            $row = self::row($actor);
            fputcsv($out, array_map([self::class, 'cell'], [$row['ip'], $row['kind'], $row['score'], $row['status'], $row['status_until'] ?? '', $row['recommended'], $row['first_seen'], $row['last_seen'], $row['verified_bot'], $row['edge_ref'], $row['note']]), ',', '"', '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public static function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    /** Actor rows (score order) for exports: up to `$limit`, without the internal key. @return list<array<string, mixed>> */
    public static function rows(string $filter = 'all', int $limit = self::EXPORT): array
    {
        Policy::reset();

        return array_map(static fn ($actor) => array_diff_key(self::row($actor), ['key' => true]), self::actors(in_array($filter, self::FILTERS, true) ? $filter : 'all', $limit)->all());
    }

    private static function actors(string $filter, int $limit): \Illuminate\Support\Collection
    {
        $query = DB::table('aa_actors')->orderByDesc('score')->orderByDesc('last_seen')->limit($limit);

        if ($filter === 'suggested') {
            $query->where('status', Policy::OBSERVE)->where('score', '>=', Config::securityStateThreshold(Policy::CHALLENGE));
        } elseif ($filter !== 'all') {
            $query->where('status', $filter);
        }

        return $query->get();
    }

    /** @return array<string, mixed> */
    private static function row(object $actor): array
    {
        $key = (string) $actor->key;
        $score = (int) $actor->score;
        $allowed = Policy::allowed($key, $actor);

        return [
            'key' => $key,
            'ip' => Responder::display($key),
            'kind' => (string) $actor->kind,
            'score' => $score,
            'status' => (string) $actor->status,
            'status_until' => $actor->status_until !== null ? (string) $actor->status_until : null,
            'recommended' => $allowed !== null ? Policy::ALLOW : Policy::recommend($score),
            'allowed' => $allowed,
            'first_seen' => (string) $actor->first_seen,
            'last_seen' => (string) $actor->last_seen,
            'verified_bot' => (string) $actor->verified_bot,
            'edge_ref' => (string) $actor->edge_ref,
            'note' => (string) $actor->note,
        ];
    }

    /** @return array{detector: string, delta: int, reason: string, detail: array} */
    private static function evidence(object $row): array
    {
        $detail = is_string($row->evidence) ? (json_decode($row->evidence, true) ?: []) : [];
        $reason = (string) ($detail['reason'] ?? $detail['action'] ?? $detail['mode'] ?? '');

        return ['detector' => (string) $row->detector, 'delta' => (int) $row->delta, 'reason' => $reason, 'detail' => is_array($detail) ? $detail : []];
    }
}
