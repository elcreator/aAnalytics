<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Support\Sessions;
use Illuminate\Support\Facades\DB;

/**
 * Writes one request's records: claims every beacon id in `aa_beacons` (a taken id means a
 * retried beacon, which is skipped; server hits carry none), extends sessions for pageviews, gives
 * events the visitor's open session (read-only: an event never starts or extends one), then one multi-row INSERT
 * per raw table. Engagement items update the pageview hit they name. All in one transaction, so
 * a failed insert does not burn the ids.
 */
final class DbWriter implements Writer
{
    public const CLAIMS = 'aa_beacons';

    private const CHUNK = 500;

    /** An engagement beacon only updates a pageview this recent. */
    private const ENGAGEMENT_WINDOW = 86400;

    public function write(array $records): int
    {
        if ($records === []) {
            return 0;
        }

        return DB::transaction(function () use ($records) {
            $fresh = $this->claim($records);

            if ($fresh === []) {
                return 0;
            }

            $rows = [];
            $sessions = [];
            $engagements = [];
            $written = 0;

            foreach ($fresh as $record) {
                if ($record->kind === BeaconPayload::PAGEVIEW && $record->visitor !== null) {
                    $sessions[$record->siteKey . "\0" . $record->visitor] = $this->session($record);
                }
            }

            foreach ($fresh as $record) {
                if ($record->kind === BeaconPayload::ENGAGEMENT) {
                    $engagements[] = $record;

                    continue;
                }

                $row = $record->row;

                if ($record->hasVisitorColumns()) {
                    $row['visitor'] = $record->visitor;
                    $row['session'] = $record->visitor !== null ? ($sessions[$record->siteKey . "\0" . $record->visitor] ?? null) : null;

                    if ($row['session'] === null && $record->visitor !== null && $record->kind === BeaconPayload::EVENT) {
                        $row['session'] = Sessions::find($record->visitor, $record->siteKey, new \DateTimeImmutable($record->ts));
                    }
                }

                $rows[$record->table()][] = $row;
            }

            foreach ($rows as $table => $tableRows) {
                foreach (array_chunk($tableRows, self::CHUNK) as $chunk) {
                    DB::table($table)->insert($chunk);
                    $written += count($chunk);
                }
            }

            // After the inserts: the pageview an engagement names may be in this same batch.
            foreach ($engagements as $record) {
                $written += $this->engage($record);
            }

            return $written;
        });
    }

    /**
     * @param list<Record> $records
     * @return list<Record> the records whose beacon id was not taken yet
     */
    private function claim(array $records): array
    {
        $fresh = [];
        $seen = [];

        foreach ($records as $record) {
            // Server hits have no client id to retry with: nothing to claim.
            if ($record->beacon === '') {
                $fresh[] = $record;

                continue;
            }

            if (isset($seen[$record->beacon])) {
                continue;
            }

            $seen[$record->beacon] = true;

            if (DB::table(self::CLAIMS)->insertOrIgnore(['beacon' => $record->beacon, 'ts' => $record->ts]) > 0) {
                $fresh[] = $record;
            }
        }

        return $fresh;
    }

    private function session(Record $record): ?string
    {
        $session = Sessions::touch($record->visitor, $record->siteKey, new \DateTimeImmutable($record->ts), [
            'doc_id' => (int) ($record->row['doc_id'] ?? 0),
            'path' => (string) ($record->row['path'] ?? ''),
            'channel' => (string) ($record->row['channel'] ?? ''),
            'country' => (string) ($record->row['country'] ?? ''),
            'device' => (string) ($record->row['device'] ?? ''),
            'is_bot' => !empty($record->row['is_bot']),
        ]);

        return $session['id'] ?? null;
    }

    /** Raise the pageview's engagement to what this beacon reports; never lower it. */
    private function engage(Record $record): int
    {
        $since = (new \DateTimeImmutable($record->ts))->modify('-' . self::ENGAGEMENT_WINDOW . ' seconds')->format('Y-m-d H:i:s');
        $hit = fn () => DB::table('aa_hits')
            ->where('beacon', $record->target)
            ->where('site_key', $record->siteKey)
            ->where('ts', '>=', $since);

        $changed = 0;

        foreach (['engaged_ms', 'scroll_pct'] as $column) {
            $value = (int) ($record->row[$column] ?? 0);

            if ($value > 0) {
                $changed += $hit()->where($column, '<', $value)->update([$column => $value]);
            }
        }

        return $changed > 0 ? 1 : 0;
    }
}
