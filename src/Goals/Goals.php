<?php

namespace Elcreator\aAnalytics\Goals;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Goal definitions: config `goals` plus the rows of `aa_goals` (made on the manager's Goals
 * tab). A config goal wins over a stored one with the same key. Every definition goes through
 * {@see normalise()}, so the rollup and the funnels only ever see valid rules.
 *
 * Types:
 * - `pageview`: a human pageview whose path matches `path` (a glob: `*` any run of characters,
 *   anchored at both ends), whose document is in `doc_id`, or whose document's template is in
 *   `template`. Counted once per session (a pageview without a session counts every time).
 * - `event`: a beacon or server event named `event` whose props equal every pair of `props`
 *   (a filter value `*` only requires the prop to be present). Counted every time.
 * - `server`: the same match, for events sent by server code (`aAnalytics.Track` and the
 *   package adapters, such as `scommerce.order`); a separate type so the UI can say where it comes from.
 *
 * The value of a conversion is the event's value when it has one, else the goal's `value`.
 */
final class Goals
{
    public const TABLE = 'aa_goals';

    public const TYPES = ['pageview', 'event', 'server'];

    public const KEY = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    private const PROPS_MAX = 10;

    /** @var array<string, array>|null definitions of this process, see {@see reset()} */
    private static ?array $cache = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    /** @return array<string, array> key => normalised goal, config goals first */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $goals = [];

        foreach ((array) Config::get('goals', []) as $key => $raw) {
            $goal = is_array($raw) ? self::normalise((string) $key, $raw + ['source' => 'config']) : null;

            if ($goal !== null) {
                $goals[$goal['key']] = $goal;
            }
        }

        foreach (self::stored() as $goal) {
            $goals[$goal['key']] ??= $goal;
        }

        return self::$cache = $goals;
    }

    /** @return list<array> goals from `aa_goals` (empty without the table) */
    public static function stored(): array
    {
        try {
            if (!Schema::hasTable(self::TABLE)) {
                return [];
            }

            $out = [];

            foreach (DB::table(self::TABLE)->orderBy('key')->get() as $row) {
                $rule = json_decode((string) $row->rule, true);
                $goal = self::normalise((string) $row->key, (is_array($rule) ? $rule : []) + [
                    'label' => (string) $row->label,
                    'type' => (string) $row->type,
                    'value' => $row->value,
                    'source' => 'db',
                    'id' => (int) $row->id,
                ]);

                if ($goal !== null) {
                    $out[] = $goal;
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A valid goal or null: an unknown type, a bad key or a rule that matches nothing (no
     * path, document or template; no event name) is refused rather than guessed.
     *
     * @return array{key: string, label: string, type: string, path: string, regex: string|null, doc_id: list<int>, template: list<int>, event: string, props: array<string, string>, value: float|null, source: string, id: int|null}|null
     */
    public static function normalise(string $key, array $raw): ?array
    {
        $key = strtolower(trim($key));
        $type = strtolower(trim((string) ($raw['type'] ?? 'pageview')));

        if (preg_match(self::KEY, $key) !== 1 || !in_array($type, self::TYPES, true)) {
            return null;
        }

        $goal = [
            'key' => $key,
            'label' => BeaconPayload::string($raw['label'] ?? '', 191),
            'type' => $type,
            'path' => '',
            'regex' => null,
            'doc_id' => [],
            'template' => [],
            'event' => '',
            'props' => [],
            'value' => BeaconPayload::eventValue(is_numeric($raw['value'] ?? null) ? (float) $raw['value'] : null),
            'source' => ($raw['source'] ?? 'config') === 'db' ? 'db' : 'config',
            'id' => isset($raw['id']) ? (int) $raw['id'] : null,
        ];

        if ($type === 'pageview') {
            $goal['path'] = BeaconPayload::string($raw['path'] ?? '', 1024);
            $goal['regex'] = $goal['path'] !== '' ? self::pathRegex($goal['path']) : null;
            $goal['doc_id'] = self::ids($raw['doc_id'] ?? []);
            $goal['template'] = self::ids($raw['template'] ?? []);

            return $goal['regex'] !== null || $goal['doc_id'] !== [] || $goal['template'] !== [] ? $goal : null;
        }

        $event = BeaconPayload::eventName($raw['event'] ?? null);

        if ($event === null) {
            return null;
        }

        $goal['event'] = $event;

        foreach (is_array($raw['props'] ?? null) ? $raw['props'] : [] as $prop => $value) {
            if (count($goal['props']) < self::PROPS_MAX && is_string($prop) && preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $prop) === 1 && (is_scalar($value) || $value === null)) {
                $goal['props'][$prop] = self::scalar($value);
            }
        }

        return $goal;
    }

    /**
     * A glob as an anchored regex: `*` is any run of characters, everything else is literal.
     * A user never supplies a regex. A trailing slash is optional on both sides, and a trailing
     * `/*` also matches the section itself (`/thanks/*` matches `/thanks`).
     */
    public static function pathRegex(string $glob): string
    {
        $section = str_ends_with($glob, '/*');
        $glob = rtrim($section ? substr($glob, 0, -2) : $glob, '/');
        $parts = array_map(static fn (string $part) => preg_quote($part, '#'), explode('*', $glob));

        return '#^' . implode('.*', $parts) . ($section ? '(?:/.*)?' : '/?') . '$#u';
    }

    /** Whether a pageview (doc id, path, template of the doc) reaches a pageview goal. */
    public static function matchesPageview(array $goal, int $docId, string $path, ?int $template): bool
    {
        if ($goal['type'] !== 'pageview') {
            return false;
        }

        if ($goal['doc_id'] !== [] && in_array($docId, $goal['doc_id'], true)) {
            return true;
        }

        if ($goal['template'] !== [] && $template !== null && in_array($template, $goal['template'], true)) {
            return true;
        }

        return $goal['regex'] !== null && preg_match($goal['regex'], $path === '' ? '/' : $path) === 1;
    }

    /** @param array<string, mixed>|null $props the event's decoded props */
    public static function matchesEvent(array $goal, string $name, ?array $props): bool
    {
        if ($goal['type'] === 'pageview' || $goal['event'] !== $name) {
            return false;
        }

        foreach ($goal['props'] as $prop => $wanted) {
            if (!is_array($props) || !array_key_exists($prop, $props)) {
                return false;
            }

            if ($wanted !== '*' && self::scalar($props[$prop]) !== $wanted) {
                return false;
            }
        }

        return true;
    }

    /** The goal's rule in words, for the manager page. */
    public static function describe(array $goal): string
    {
        $parts = [];

        if ($goal['type'] === 'pageview') {
            if ($goal['path'] !== '') {
                $parts[] = Lang::get('goal_rule_path', ['value' => $goal['path']]);
            }

            if ($goal['doc_id'] !== []) {
                $parts[] = Lang::get('goal_rule_doc', ['value' => implode(', ', $goal['doc_id'])]);
            }

            if ($goal['template'] !== []) {
                $parts[] = Lang::get('goal_rule_template', ['value' => implode(', ', $goal['template'])]);
            }

            return implode('; ', $parts);
        }

        $props = [];

        foreach ($goal['props'] as $prop => $value) {
            $props[] = $prop . '=' . $value;
        }

        return Lang::get('goal_rule_event', ['value' => $goal['event']]) . ($props !== [] ? ' (' . implode(', ', $props) . ')' : '');
    }

    /** Whether any goal needs the documents' templates (one lookup per rollup day then). */
    public static function needTemplates(array $goals): bool
    {
        foreach ($goals as $goal) {
            if (($goal['template'] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Store a goal from the manager form. Null on any invalid field or a key already taken
     * (by a stored or a config goal).
     */
    public static function add(array $input, ?int $userId = null): ?int
    {
        $key = strtolower(trim((string) ($input['key'] ?? '')));
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        $match = trim((string) ($input['match'] ?? ''));
        $rule = match ($type) {
            'pageview' => self::pageviewRule((string) ($input['by'] ?? 'path'), $match),
            'event', 'server' => ['event' => $match, 'props' => self::parseProps((string) ($input['props'] ?? ''))],
            default => null,
        };

        if ($rule === null) {
            return null;
        }

        $value = trim((string) ($input['value'] ?? ''));
        $goal = self::normalise($key, $rule + ['type' => $type, 'label' => $input['label'] ?? '', 'value' => $value === '' ? null : $value]);

        if ($goal === null || ($value !== '' && $goal['value'] === null) || isset(self::all()[$goal['key']])) {
            return null;
        }

        try {
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'key' => $goal['key'],
                'label' => $goal['label'],
                'type' => $goal['type'],
                'rule' => json_encode(array_filter([
                    'path' => $goal['path'],
                    'doc_id' => $goal['doc_id'],
                    'template' => $goal['template'],
                    'event' => $goal['event'],
                    'props' => $goal['props'],
                ], static fn ($v) => $v !== '' && $v !== []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'value' => $goal['value'],
                'created_at' => date('Y-m-d H:i:s'),
                'created_by' => $userId,
            ]);
        } catch (\Throwable) {
            return null;
        }

        self::reset();
        self::recount();

        return $id;
    }

    public static function delete(int $id): bool
    {
        try {
            $deleted = DB::table(self::TABLE)->where('id', $id)->delete() > 0;
        } catch (\Throwable) {
            return false;
        }

        self::reset();

        if ($deleted) {
            self::recount();
        }

        return $deleted;
    }

    /**
     * Rewind the rollup watermarks, so the next pass rebuilds every day whose raw rows are still
     * kept (back to `Runner::floor()`) with the changed goals. Config edits do not do this.
     */
    private static function recount(): void
    {
        try {
            DB::table(Runner::STATE)->whereIn('name', array_values(Runner::SOURCES))->update(['last_id' => 0]);
        } catch (\Throwable) {
            // The goal is saved; older days just keep their old counts.
        }
    }

    /** `form=contact, plan=*` -> ['form' => 'contact', 'plan' => '*'] */
    public static function parseProps(string $text): array
    {
        $out = [];

        foreach (preg_split('/[,\n]/', $text) ?: [] as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $name = trim((string) $name);

            if ($name !== '' && $value !== null) {
                $out[$name] = trim($value);
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function pageviewRule(string $by, string $match): ?array
    {
        return match ($by) {
            'path' => $match !== '' ? ['path' => $match] : null,
            'doc_id' => self::ids($match) !== [] ? ['doc_id' => self::ids($match)] : null,
            'template' => self::ids($match) !== [] ? ['template' => self::ids($match)] : null,
            default => null,
        };
    }

    /** @return list<int> positive ids from an int, a list or a comma-separated string */
    private static function ids(mixed $raw): array
    {
        $raw = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : [$raw]);
        $out = [];

        foreach ($raw as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit(trim($id)))) && (int) $id > 0) {
                $out[] = (int) $id;
            }
        }

        return array_values(array_unique($out));
    }

    /** Props compare as strings: `true` is "1", null is "". */
    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            default => (string) $value,
        };
    }
}
