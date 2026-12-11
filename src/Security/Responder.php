<?php

namespace Elcreator\aAnalytics\Security;

use Carbon\Carbon;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Support\Facades\DB;

/**
 * State changes after each score pass, and the manager's actions. Every change writes a
 * delta-0 evidence row (`responder` or `manual`), so the timeline explains it.
 *
 * - Expiry runs in every mode: a `challenge` / `block` past its `status_until` returns to
 *   `observe`; when the edge was told, `aAnalytics.ThreatCleared` follows.
 * - `observe` mode stops there. `suggest` only shows actions (the Security tab, the widget).
 * - `auto` moves actors whose score crossed a threshold, at most
 *   {@see Config::securityAutoLimit()} per state and hour (the rest stay suggestions, as a
 *   `limited` row), and only on evidence newer than the actor's last action: an expired block
 *   is not renewed by its decaying score alone. Allowed actors ({@see Policy::allowed()}) are
 *   never touched.
 * - Edge, after the commit: `acloudflare.edge->blockIp()` when it `canBlock()` (within the
 *   hourly edge limit), else the event `aAnalytics.ThreatDetected`; one or the other, never both.
 * - The {@see Blocklist} is recompiled at the end of every pass and after every manual action.
 */
final class Responder
{
    public const DETECTOR = 'responder';

    public const MANUAL = 'manual';

    public const ACTIONS = ['allow', 'challenge', 'block', 'unblock'];

    public const EDGE_BINDING_REF = 'aanalytics:edge';

    public const EDGE_EVENT_REF = 'aanalytics:event';

    public const THREAT_DETECTED = 'aAnalytics.ThreatDetected';

    public const THREAT_CLEARED = 'aAnalytics.ThreatCleared';

    /** Evidence rows sent along with ThreatDetected. */
    public const EVENT_EVIDENCE = 5;

    /** Candidates looked at per pass. */
    public const CANDIDATES = 500;

    /** @return array{expired: int, applied: int, limited: int, edge: int, compiled: ?int} */
    public function run(?\DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        $mode = Config::securityMode();
        $tasks = [];
        $result = ['expired' => 0, 'applied' => 0, 'limited' => 0, 'edge' => 0, 'compiled' => null];
        Policy::reset();

        DB::transaction(function () use ($now, $mode, &$tasks, &$result): void {
            $result['expired'] = $this->expire($now, $tasks);

            if ($mode === 'auto') {
                [$result['applied'], $result['limited']] = $this->escalate($now, $tasks);
            }
        });

        foreach ($tasks as $task) {
            $result['edge'] += $this->edge($task, $now) ? 1 : 0;
        }

        if (Config::securityResponder('local')) {
            $result['compiled'] = Blocklist::compile($now);
        }

        return $result;
    }

    /**
     * A manager's action on an actor (`allow`, `challenge`, `block`, `unblock`) with a reason.
     * `$target` is an actor key, an IP or a CIDR. Challenge and block last `$ttl` seconds (the
     * configured default when null); allow has no expiry. The edge is told only outside
     * observe mode.
     */
    public function manual(string $target, string $action, string $reason, ?int $ttl = null, ?int $userId = null, ?\DateTimeInterface $now = null): bool
    {
        $key = self::resolve($target);
        $reason = mb_substr(trim($reason), 0, 200);

        if ($key === null || !in_array($action, self::ACTIONS, true) || $reason === '') {
            return false;
        }

        // Never challenge or block what is allowed by rule (a manual allow may be revoked).
        if (in_array($action, [Policy::CHALLENGE, Policy::BLOCK], true)) {
            Policy::reset();
            $allowed = Policy::allowed($key['key'], DB::table('aa_actors')->where('key', $key['key'])->first());

            if ($allowed !== null && $allowed !== 'manual') {
                return false;
            }
        }

        $now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        $stamp = $now->format('Y-m-d H:i:s');
        $timed = in_array($action, [Policy::CHALLENGE, Policy::BLOCK], true);
        $ttl = $timed ? ($ttl !== null && $ttl > 0 ? min($ttl, 90 * 86400) : Config::securityTtl($action)) : 0;
        $tasks = [];

        DB::transaction(function () use ($key, $action, $reason, $ttl, $timed, $userId, $now, $stamp, &$tasks): void {
            $actor = DB::table('aa_actors')->where('key', $key['key'])->first();

            if ($actor === null) {
                DB::table('aa_actors')->insert(['key' => $key['key'], 'kind' => $key['kind'], 'first_seen' => $stamp, 'last_seen' => $stamp]);
                $actor = DB::table('aa_actors')->where('key', $key['key'])->first();
            }

            $status = match ($action) {
                'unblock' => Policy::OBSERVE,
                default => $action,
            };

            DB::table('aa_actors')->where('key', $key['key'])->update([
                'status' => $status,
                'status_until' => $timed ? $now->copy()->addSeconds($ttl)->format('Y-m-d H:i:s') : null,
                'note' => mb_substr($reason, 0, 255),
            ]);

            self::evidence($key['key'], self::MANUAL, ['action' => $action, 'reason' => $reason, 'ttl' => $ttl, 'user' => $userId], $stamp);

            if (!$timed && (string) $actor->edge_ref !== '') {
                $tasks[] = ['clear', $key['key'], (string) $actor->edge_ref];
            } elseif ($timed && Config::securityMode() !== Policy::OBSERVE && Config::securityResponder('edge')) {
                $tasks[] = ['push', $key['key'], $status, $ttl, (int) $actor->score, true];
            }
        });

        foreach ($tasks as $task) {
            $this->edge($task, $now);
        }

        if (Config::securityResponder('local')) {
            Blocklist::compile($now);
        }

        return true;
    }

    /** An actor key from a key, an IP or a CIDR. @return array{key: string, kind: string}|null */
    public static function resolve(string $target): ?array
    {
        $target = trim($target);
        $ip = Policy::ipOfKey($target);

        if (!str_contains($target, '/') && $ip !== null && ctype_xdigit($target)) {
            return ['key' => strtolower($target), 'kind' => 'ip'];
        }

        return $target !== '' ? Ip::actorKey($target) : null;
    }

    /** `challenge` / `block` rows past their expiry go back to `observe`. */
    private function expire(Carbon $now, array &$tasks): int
    {
        $stamp = $now->format('Y-m-d H:i:s');
        $rows = DB::table('aa_actors')
            ->whereIn('status', [Policy::CHALLENGE, Policy::BLOCK])
            ->whereNotNull('status_until')
            ->where('status_until', '<=', $stamp)
            ->limit(self::CANDIDATES)
            ->get(['key', 'status', 'edge_ref']);

        foreach ($rows as $row) {
            DB::table('aa_actors')->where('key', $row->key)->update(['status' => Policy::OBSERVE, 'status_until' => null, 'edge_ref' => '']);
            self::evidence((string) $row->key, self::DETECTOR, ['action' => 'expire', 'from' => (string) $row->status], $stamp);

            if ((string) $row->edge_ref !== '') {
                $tasks[] = ['clear', (string) $row->key, (string) $row->edge_ref];
            }
        }

        return count($rows);
    }

    /** @return array{0: int, 1: int} applied, limited */
    private function escalate(Carbon $now, array &$tasks): array
    {
        $stamp = $now->format('Y-m-d H:i:s');
        $hourAgo = $now->copy()->subHour()->format('Y-m-d H:i:s');
        $rows = DB::table('aa_actors')
            ->where('score', '>=', Config::securityStateThreshold(Policy::CHALLENGE))
            ->whereIn('status', [Policy::OBSERVE, Policy::CHALLENGE])
            ->orderByDesc('score')
            ->limit(self::CANDIDATES)
            ->get();
        $applied = 0;
        $limited = 0;
        $used = [];

        foreach ($rows as $actor) {
            $key = (string) $actor->key;
            $state = Policy::recommend((int) $actor->score);

            if ($state === Policy::OBSERVE || ((string) $actor->status === Policy::CHALLENGE && $state !== Policy::BLOCK)) {
                continue;
            }

            if (Policy::allowed($key, $actor) !== null || !self::hasNewEvidence($key)) {
                continue;
            }

            $used[$state] ??= self::autoActions($state, $hourAgo);

            if ($used[$state] >= Config::securityAutoLimit($state)) {
                self::evidence($key, self::DETECTOR, ['action' => 'limited', 'state' => $state, 'score' => (int) $actor->score], $stamp);
                $limited++;

                continue;
            }

            $ttl = Config::securityTtl($state);

            DB::table('aa_actors')->where('key', $key)->update([
                'status' => $state,
                'status_until' => $now->copy()->addSeconds($ttl)->format('Y-m-d H:i:s'),
                'note' => mb_substr(Lang::get('security_auto_note', ['score' => (int) $actor->score]), 0, 255),
            ]);
            self::evidence($key, self::DETECTOR, ['action' => 'auto', 'state' => $state, 'score' => (int) $actor->score, 'ttl' => $ttl], $stamp);
            $used[$state]++;
            $applied++;

            if (Config::securityResponder('edge')) {
                $tasks[] = ['push', $key, $state, $ttl, (int) $actor->score, false];
            }
        }

        return [$applied, $limited];
    }

    /**
     * Positive evidence written after the actor's last action (responder, manual, edge). By id,
     * not time: evidence carries its signal's time, which may share the action's second.
     */
    private static function hasNewEvidence(string $key): bool
    {
        $lastAction = DB::table('aa_actor_evidence')->where('actor_key', $key)->whereIn('detector', [self::DETECTOR, self::MANUAL, 'edge'])->max('id');

        if ($lastAction === null) {
            return true;
        }

        return DB::table('aa_actor_evidence')->where('actor_key', $key)->where('delta', '>', 0)->where('id', '>', (int) $lastAction)->exists();
    }

    /** Automatic actions of one state in the last hour (JSON paths: MySQL reorders a JSON column's keys). */
    private static function autoActions(string $state, string $since): int
    {
        return DB::table('aa_actor_evidence')
            ->where('detector', self::DETECTOR)
            ->where('ts', '>=', $since)
            ->where('evidence->action', 'auto')
            ->where('evidence->state', $state)
            ->count();
    }

    private static function edgeActions(string $since): int
    {
        return DB::table('aa_actor_evidence')
            ->where('detector', self::DETECTOR)
            ->where('ts', '>=', $since)
            ->where('evidence->action', 'edge')
            ->where('evidence->via', 'binding')
            ->count();
    }

    /**
     * One edge task: `['push', key, state, ttl, score, manual]` or `['clear', key, edge_ref]`.
     * Answers whether the edge was told.
     */
    private function edge(array $task, Carbon $now): bool
    {
        try {
            $stamp = $now->format('Y-m-d H:i:s');
            $key = $task[1];
            $ip = self::display($key);

            if ($task[0] === 'clear') {
                if ($task[2] === self::EDGE_BINDING_REF && str_contains($key, '/') === false) {
                    Edge::call('unblockIp', [$ip]);
                }

                self::dispatch(self::THREAT_CLEARED, ['ip' => $ip]);
                DB::table('aa_actors')->where('key', $key)->update(['edge_ref' => '']);

                return true;
            }

            [, , $state, $ttl, $score, $manual] = $task;
            $viaBinding = !str_contains($key, '/')
                && Edge::call('canBlock') === true
                && ($manual || self::edgeActions($now->copy()->subHour()->format('Y-m-d H:i:s')) < Config::securityAutoLimit('edge'))
                && Edge::call('blockIp', [$ip, $state, Lang::get('security_edge_note', ['score' => $score]), $ttl]) === true;

            if (!$viaBinding) {
                self::dispatch(self::THREAT_DETECTED, self::threatPayload($key, $ip, $score, $state, $ttl));
            }

            DB::table('aa_actors')->where('key', $key)->update(['edge_ref' => $viaBinding ? self::EDGE_BINDING_REF : self::EDGE_EVENT_REF]);
            self::evidence($key, self::DETECTOR, ['action' => 'edge', 'via' => $viaBinding ? 'binding' : 'event', 'state' => $state, 'ttl' => $ttl], $stamp);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The `aAnalytics.ThreatDetected` payload of the contract. */
    public static function threatPayload(string $key, string $ip, int $score, string $state, int $ttl): array
    {
        $rows = DB::table('aa_actor_evidence')->where('actor_key', $key)->where('delta', '<>', 0)->orderByDesc('ts')->orderByDesc('id')->limit(20)->get();
        $evidence = [];

        foreach ($rows->take(self::EVENT_EVIDENCE) as $row) {
            $detail = is_string($row->evidence) ? (json_decode($row->evidence, true) ?: []) : [];
            $evidence[] = ['ts' => (string) $row->ts, 'detector' => (string) $row->detector, 'delta' => (int) $row->delta, 'reason' => (string) ($detail['reason'] ?? '')];
        }

        return [
            'ip' => $ip,
            'subnet' => str_contains($key, '/') ? $key : (string) Ip::subnet($ip),
            'score' => $score,
            'kinds' => array_values(array_unique($rows->pluck('detector')->map(static fn ($d) => (string) $d)->all())),
            'evidence' => $evidence,
            'recommended' => $state,
            'ttl' => $ttl,
        ];
    }

    /** The IP (or CIDR) of an actor key, for people and for the edge. */
    public static function display(string $key): string
    {
        return str_contains($key, '/') ? $key : (Policy::ipOfKey($key) ?? $key);
    }

    private static function evidence(string $key, string $detector, array $evidence, string $stamp): void
    {
        DB::table('aa_actor_evidence')->insert([
            'actor_key' => $key,
            'ts' => $stamp,
            'detector' => $detector,
            'delta' => 0,
            'evidence' => json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** String events with an array payload: `dispatch($name, [$payload])`. */
    private static function dispatch(string $name, array $payload): void
    {
        try {
            if (function_exists('app') && app()->bound('events')) {
                app('events')->dispatch($name, [$payload]);
            }
        } catch (\Throwable) {
            // A listener's failure does not undo our state.
        }
    }

    /** The console / job message. */
    public static function message(array $result): string
    {
        return Lang::get('respond_done', ['expired' => $result['expired'], 'applied' => $result['applied'], 'limited' => $result['limited'], 'edge' => $result['edge']]);
    }
}
