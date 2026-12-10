<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\LoginPipe;
use Elcreator\aAnalytics\Security\Signal;
use Elcreator\aAnalytics\Support\Config;

/**
 * Failed logins from {@see LoginPipe}, inside `login_window`:
 *
 * - `brute_force`: one IP reaches `login_ip` failures (again at every multiple);
 * - `stuffing`: one IP tries `login_users_per_ip` different usernames (1.5 x weight);
 * - `distributed`: one username fails from `login_ips_per_user` IPs; each of them gets half the
 *   weight, and IPs joining later get theirs when they join;
 * - `success_after_failures`: a login succeeds from an IP with `login_success_after` failures
 *   just before it (2 x weight, evidence `notify`).
 *
 * A couple of typos followed by a successful login reaches none of these. Usernames exist here
 * only as the hash the pipe stored.
 */
final class LoginFailures extends AbstractDetector
{
    public const NAME = 'login_failures';

    public const WEIGHT = 20;

    public function observe(Batch $batch): array
    {
        $window = (int) Config::securityThreshold('login_window');
        $out = [];

        foreach ($batch->byActor([LoginPipe::FAILED]) as $signals) {
            $out = array_merge($out, $this->perIp($signals, $batch, $window));
        }

        $out = array_merge($out, $this->distributed($batch, $window));

        foreach ($batch->ofKinds([LoginPipe::OK]) as $ok) {
            if ($ok->ip === null) {
                continue;
            }

            $failures = array_values(array_filter(
                $batch->history([LoginPipe::FAILED], $ok->ip, self::since($ok, $window)),
                static fn (Signal $s) => $s->id < $ok->id,
            ));

            if (count($failures) >= (int) Config::securityThreshold('login_success_after')) {
                $delta = $this->delta([...$failures, $ok], 2 * $this->weight(), 'success_after_failures', [
                    'failures' => count($failures),
                    'user' => $ok->text('uh'),
                    'notify' => true,
                ]);

                if ($delta !== null) {
                    $out[] = $delta;
                }
            }
        }

        return $out;
    }

    /**
     * @param non-empty-list<Signal> $signals one IP's new failures
     * @return list<\Elcreator\aAnalytics\Security\ScoreDelta>
     */
    private function perIp(array $signals, Batch $batch, int $window): array
    {
        $last = $signals[array_key_last($signals)];
        $rows = $batch->history([LoginPipe::FAILED], (string) $last->ip, self::since($last, $window));
        $before = array_values(array_filter($rows, static fn (Signal $s) => $s->id < $signals[0]->id));
        $limit = (int) Config::securityThreshold('login_ip');
        $out = [];

        if (intdiv(count($rows), $limit) > intdiv(count($before), $limit)) {
            $out[] = $this->delta($signals, $this->weight(), 'brute_force', ['window_count' => count($rows), 'window' => $window]);
        }

        $users = count(self::values($rows, 'uh'));
        $usersBefore = count(self::values($before, 'uh'));
        $limit = (int) Config::securityThreshold('login_users_per_ip');

        if ($users >= $limit && $usersBefore < $limit) {
            $out[] = $this->delta($signals, (int) round(1.5 * $this->weight()), 'stuffing', ['users' => $users, 'window_count' => count($rows), 'window' => $window]);
        }

        return array_values(array_filter($out));
    }

    /** @return list<\Elcreator\aAnalytics\Security\ScoreDelta> */
    private function distributed(Batch $batch, int $window): array
    {
        $byUser = [];

        foreach ($batch->ofKinds([LoginPipe::FAILED]) as $signal) {
            if ($signal->text('uh') !== '' && $signal->ip !== null) {
                $byUser[$signal->text('uh')][] = $signal;
            }
        }

        if ($byUser === []) {
            return [];
        }

        $first = min(array_map(static fn (array $list) => $list[0]->timestamp(), $byUser));
        $recent = $batch->recent([LoginPipe::FAILED], date('Y-m-d H:i:s', $first - $window));
        $limit = (int) Config::securityThreshold('login_ips_per_user');
        $out = [];

        foreach ($byUser as $user => $signals) {
            $last = $signals[array_key_last($signals)];
            $since = self::since($last, $window);
            $rows = array_values(array_filter($recent, static fn (Signal $s) => $s->text('uh') === (string) $user && $s->ts >= $since && $s->ip !== null));
            $ips = [];
            $ipsBefore = [];

            foreach ($rows as $row) {
                $ips[$row->ip][] = $row;

                if ($row->id < $signals[0]->id) {
                    $ipsBefore[$row->ip] = true;
                }
            }

            if (count($ips) < $limit) {
                continue;
            }

            $targets = count($ipsBefore) < $limit ? $ips : array_diff_key($ips, $ipsBefore);

            foreach ($targets as $ipRows) {
                $delta = $this->delta($ipRows, intdiv($this->weight(), 2), 'distributed', ['user' => (string) $user, 'ips' => count($ips), 'window' => $window]);

                if ($delta !== null) {
                    $out[] = $delta;
                }
            }
        }

        return $out;
    }
}
