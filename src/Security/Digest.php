<?php

namespace Elcreator\aAnalytics\Security;

use Carbon\Carbon;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Support\Facades\DB;

/**
 * The notify responder's read side: what the dashboard widget shows ({@see counts()}) and the
 * daily e-mail digest (`aa:digest`, to `security.digest` through the core's `sendmail()`).
 * Plain text, IPs included: it goes to the site's own operator only.
 */
final class Digest
{
    public const TOP = 10;

    /** @return array{challenge: int, block: int, suggested: int} actors in each state now, and suggestions */
    public static function counts(?\DateTimeInterface $now = null): array
    {
        $stamp = Carbon::instance($now ?? Carbon::now())->format('Y-m-d H:i:s');
        $active = DB::table('aa_actors')->whereIn('status', [Policy::CHALLENGE, Policy::BLOCK])->where('status_until', '>', $stamp)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'challenge' => (int) ($active[Policy::CHALLENGE] ?? 0),
            'block' => (int) ($active[Policy::BLOCK] ?? 0),
            'suggested' => DB::table('aa_actors')->where('status', Policy::OBSERVE)->where('score', '>=', Config::securityStateThreshold(Policy::CHALLENGE))->count(),
        ];
    }

    /** @return array{subject: string, body: string, actions: int, top: int} the last 24 hours */
    public static function build(?\DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now());
        $since = $now->copy()->subDay()->format('Y-m-d H:i:s');
        $actions = [];

        foreach (DB::table('aa_actor_evidence')->whereIn('detector', [Responder::DETECTOR, Responder::MANUAL, 'edge'])->where('ts', '>=', $since)->get(['detector', 'evidence']) as $row) {
            $detail = is_string($row->evidence) ? (json_decode($row->evidence, true) ?: []) : [];
            $name = (string) $row->detector . ':' . (string) ($detail['action'] ?? $detail['mode'] ?? '');
            $actions[$name] = ($actions[$name] ?? 0) + 1;
        }

        $top = DB::table('aa_actors')->where('last_seen', '>=', $since)->where('score', '>', 0)->orderByDesc('score')->limit(self::TOP)->get();
        $counts = self::counts($now);
        $lines = [
            Lang::get('digest_intro', ['mode' => Config::securityMode()]),
            Lang::get('digest_counts', $counts),
            '',
        ];

        foreach ($actions as $name => $count) {
            $lines[] = '- ' . $name . ': ' . $count;
        }

        if ($top->isNotEmpty()) {
            $lines[] = '';
            $lines[] = Lang::get('digest_top');

            foreach ($top as $actor) {
                $lines[] = '- ' . Responder::display((string) $actor->key) . '  ' . (int) $actor->score . '  ' . (string) $actor->status;
            }
        }

        return [
            'subject' => Lang::get('digest_subject', ['day' => $now->format('Y-m-d')]),
            'body' => implode("\n", $lines) . "\n",
            'actions' => array_sum($actions),
            'top' => $top->count(),
        ];
    }

    /** Send when a recipient is set and something happened; answers whether a mail went out. */
    public static function send(?\DateTimeInterface $now = null): bool
    {
        $to = Config::securityDigestTo();

        if ($to === '' || !Config::securityResponder('notify')) {
            return false;
        }

        $digest = self::build($now);

        if ($digest['actions'] === 0 && $digest['top'] === 0) {
            return false;
        }

        try {
            $evo = evo();

            return method_exists($evo, 'sendmail') && (bool) $evo->sendmail(['to' => $to, 'subject' => $digest['subject'], 'body' => $digest['body'], 'type' => 'text']);
        } catch (\Throwable) {
            return false;
        }
    }
}
