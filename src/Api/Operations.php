<?php

namespace Elcreator\aAnalytics\Api;

use Elcreator\aAnalytics\Reports\BotTraffic;
use Elcreator\aAnalytics\Reports\GoalReport;
use Elcreator\aAnalytics\Reports\Overview;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Reports\Security;
use Elcreator\aAnalytics\Reports\Vitals;
use Elcreator\aAnalytics\Security\Policy;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Permissions;

/**
 * What every eMCP tool and sApi endpoint does, as plain functions over the report classes.
 *
 * Free of Laravel MCP, eMCP and sApi on purpose: the tool classes only map the protocol onto
 * {@see run()}, so argument checks, permissions and the destructive gate run in the ordinary
 * test suite. Nothing here takes a user id from an argument: the acting manager is the one eMCP
 * impersonates for the call (`evo()->getLoginUserID('mgr')`).
 */
final class Operations
{
    /** Tool name => [method, permission]. One permission per tool; eMCP reads it as "any of". */
    public const TOOLS = [
        'analytics.overview' => ['overview', Permissions::VIEW],
        'analytics.pages' => ['pages', Permissions::VIEW],
        'analytics.sources' => ['sources', Permissions::VIEW],
        'analytics.events' => ['events', Permissions::VIEW],
        'analytics.goals' => ['goals', Permissions::VIEW],
        'analytics.vitals' => ['vitals', Permissions::VIEW],
        'analytics.bots' => ['bots', Permissions::VIEW],
        // Security data holds raw IPs: its own permission.
        'security.threats' => ['threats', Permissions::SECURITY],
        'security.actor' => ['actor', Permissions::SECURITY],
        'security.action' => ['action', Permissions::MANAGE],
    ];

    /** Permissions a tool needs on top of its own (all of them; eMCP's gate only does "any of"). */
    private const ALSO = ['security.action' => [Permissions::SECURITY]];

    public const SOURCE_DIMENSIONS = ['channel', 'ref_host', 'utm_source', 'utm_medium', 'utm_campaign'];

    public const LIMIT = 20;

    public const MAX_LIMIT = 100;

    /** eMCP's per-call gate (soft dependency; a property so tests can stand in for it). */
    public static string $callGate = '\\EvolutionCMS\\eMCP\\Support\\CallPermissions';

    /** @return string the Evo permission a tool needs */
    public static function permission(string $tool): string
    {
        return self::TOOLS[$tool][1] ?? Permissions::MANAGE;
    }

    /** Whether the acting manager holds the tool's permission (no manager: no). */
    public static function permitted(string $tool): bool
    {
        try {
            if (!isset(self::TOOLS[$tool])) {
                return false;
            }

            return self::missing($tool) === null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The first permission the acting manager lacks for the tool, or null. */
    private static function missing(string $tool): ?string
    {
        foreach ([self::permission($tool), ...(self::ALSO[$tool] ?? [])] as $permission) {
            if (!evo()->hasPermission($permission)) {
                return $permission;
            }
        }

        return null;
    }

    /**
     * One tool call: the permission again (eMCP checks it first; this keeps the rule in one
     * tested place), then the operation.
     *
     * @param array<string, mixed> $args
     * @throws ApiException
     */
    public static function run(string $tool, array $args): array
    {
        if (!isset(self::TOOLS[$tool])) {
            throw new ApiException('unknown_tool', Lang::get('api_unknown_tool'), 404);
        }

        if (!self::permitted($tool)) {
            throw new ApiException('forbidden', Lang::get('api_forbidden', ['permission' => self::missing($tool) ?? self::permission($tool)]), 403);
        }

        return self::{self::TOOLS[$tool][0]}($args);
    }

    /** @param array<string, mixed> $a */
    public static function overview(array $a): array
    {
        $data = Overview::build(self::query($a), self::period($a));
        unset($data['marks']);

        return $data;
    }

    /** @param array<string, mixed> $a */
    public static function pages(array $a): array
    {
        [$query, $period, $limit] = [self::query($a), self::period($a), self::limit($a)];

        return self::head($query, $period) + [
            'pages' => $query->pages($period->from, $period->to, $limit),
            'entries' => $query->entryPages($period->from, $period->to, $limit),
            'exits' => $query->exitPages($period->from, $period->to, $limit),
            'scroll' => $query->scroll($period->from, $period->to),
        ];
    }

    /** @param array<string, mixed> $a */
    public static function sources(array $a): array
    {
        [$query, $period, $limit] = [self::query($a), self::period($a), self::limit($a)];
        $by = self::list($a, 'by');
        $unknown = array_diff($by, self::SOURCE_DIMENSIONS);

        if ($unknown !== []) {
            throw ApiException::field('by', Lang::get('api_invalid_choice', ['allowed' => implode(', ', self::SOURCE_DIMENSIONS)]));
        }

        return self::head($query, $period) + [
            'by' => $by === [] ? ['channel', 'ref_host'] : array_values($by),
            'sources' => $query->sources($period->from, $period->to, $limit, $by === [] ? ['channel', 'ref_host'] : array_values($by)),
            'channels' => $query->channels($period->from, $period->to, $limit),
            'campaigns' => $query->campaigns($period->from, $period->to, $limit),
        ];
    }

    /** @param array<string, mixed> $a */
    public static function events(array $a): array
    {
        [$query, $period] = [self::query($a), self::period($a)];

        return self::head($query, $period) + ['events' => $query->events($period->from, $period->to, self::limit($a))];
    }

    /** @param array<string, mixed> $a */
    public static function goals(array $a): array
    {
        [$query, $period] = [self::query($a), self::period($a)];

        return self::head($query, $period) + GoalReport::build($query, $period);
    }

    /** @param array<string, mixed> $a */
    public static function vitals(array $a): array
    {
        [$query, $period] = [self::query($a), self::period($a)];
        $data = Vitals::build($query, $period, self::text($a, 'metric') ?: null, self::text($a, 'device') ?: null, self::text($a, 'group') ?: null);
        // Manager links mean nothing to an agent or API client.
        unset($data['cloudflare'], $data['aimage']);

        return self::head($query, $period) + $data;
    }

    /** @param array<string, mixed> $a */
    public static function bots(array $a): array
    {
        [$query, $period] = [self::query($a), self::period($a)];
        $data = BotTraffic::build($query, $period);
        unset($data['cloudflare']);

        return self::head($query, $period) + $data;
    }

    /**
     * The security picture: mode, thresholds, counts, the top actors (`filter`) and the newest
     * evidence. Raw IPs: callers need the security permission or scope.
     *
     * @param array<string, mixed> $a
     */
    public static function threats(array $a): array
    {
        $filter = self::text($a, 'filter') ?: 'all';

        if (!in_array($filter, Security::FILTERS, true)) {
            throw ApiException::field('filter', Lang::get('api_invalid_choice', ['allowed' => implode(', ', Security::FILTERS)]));
        }

        $data = Security::build($filter);
        $limit = self::limit($a);
        unset($data['actor']);
        $data['actors'] = array_slice($data['actors'], 0, $limit);
        $data['feed'] = array_slice($data['feed'], 0, $limit);

        return $data;
    }

    /** One actor (IP, CIDR or actor key) with its evidence timeline. @param array<string, mixed> $a */
    public static function actor(array $a): array
    {
        $actor = Security::actor(self::required($a, 'target'));

        if ($actor === null) {
            throw new ApiException('not_found', Lang::get('api_actor_missing'), 404);
        }

        return ['mode' => Config::securityMode(), 'actor' => $actor];
    }

    /**
     * allow / challenge / block / unblock with a reason, as the manager in the Security tab. A
     * block while the mode is `auto` takes effect at once (locally and at the edge), so it needs
     * eMCP's destructive permission for this call; without it the call is refused, never
     * downgraded. In `observe` mode the action is recorded but not enforced: `enforced` says so.
     *
     * @param array<string, mixed> $a
     */
    public static function action(array $a): array
    {
        $target = self::required($a, 'target');
        $action = self::required($a, 'action');
        $reason = self::required($a, 'reason');
        $ttl = $a['ttl'] ?? null;

        if (!in_array($action, Responder::ACTIONS, true)) {
            throw ApiException::field('action', Lang::get('api_invalid_choice', ['allowed' => implode(', ', Responder::ACTIONS)]));
        }

        if ($ttl !== null && $ttl !== '' && (!is_numeric($ttl) || (int) $ttl < 1)) {
            throw ApiException::field('ttl', Lang::get('api_invalid_ttl'));
        }

        $mode = Config::securityMode();

        if ($action === Policy::BLOCK && $mode === 'auto' && !self::destructiveAllowed()) {
            throw new ApiException('destructive_denied', Lang::get('api_destructive_denied'), 403);
        }

        if (!(new Responder())->manual($target, $action, $reason, $ttl !== null && $ttl !== '' ? (int) $ttl : null, self::userId())) {
            throw new ApiException('invalid', Lang::get('security_invalid'), 422);
        }

        $actor = Security::actor($target);

        if ($actor !== null) {
            $actor['timeline'] = array_slice($actor['timeline'], 0, 5);
        }

        return ['done' => true, 'action' => $action, 'mode' => $mode, 'enforced' => $mode !== Policy::OBSERVE, 'actor' => $actor];
    }

    /** Whether this MCP call may destroy data (eMCP soft dependency; without eMCP: no). */
    public static function destructiveAllowed(): bool
    {
        $gate = self::$callGate;

        try {
            return class_exists($gate) && method_exists($gate, 'destructiveAllowed') && (bool) $gate::destructiveAllowed();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A day range from `period` (today, 7d, 30d, 90d) or `from`/`to` (Y-m-d); a malformed day is
     * refused rather than replaced by the default range.
     *
     * @param array<string, mixed> $a
     */
    public static function period(array $a): Period
    {
        $preset = self::text($a, 'period');
        $from = self::text($a, 'from');
        $to = self::text($a, 'to');

        foreach (['from' => $from, 'to' => $to] as $field => $day) {
            if ($day !== '' && Period::valid($day) === null) {
                throw ApiException::field($field, Lang::get('api_invalid_day'));
            }
        }

        if ($preset !== '' && $preset !== 'custom' && !isset(Period::PRESETS[$preset])) {
            throw ApiException::field('period', Lang::get('api_invalid_choice', ['allowed' => implode(', ', array_keys(Period::PRESETS))]));
        }

        // A given day wins over a preset, as the tool schema promises.
        return Period::make($from !== '' || $to !== '' ? 'custom' : ($preset ?: null), $from ?: null, $to ?: null);
    }

    /** The site key (`site`), only one that has data; the current site by default. @param array<string, mixed> $a */
    public static function query(array $a): Query
    {
        $site = self::text($a, 'site');
        $sites = Query::sites();

        if ($site !== '' && !in_array($site, $sites, true)) {
            throw ApiException::field('site', Lang::get('api_invalid_choice', ['allowed' => implode(', ', $sites)]));
        }

        return new Query($site !== '' ? $site : $sites[0]);
    }

    /** @param array<string, mixed> $a */
    public static function limit(array $a): int
    {
        $limit = $a['limit'] ?? null;

        if ($limit === null || $limit === '') {
            return self::LIMIT;
        }

        if (!is_numeric($limit) || (int) $limit < 1) {
            throw ApiException::field('limit', Lang::get('api_invalid_limit', ['max' => self::MAX_LIMIT]));
        }

        return min((int) $limit, self::MAX_LIMIT);
    }

    /** @param array<string, mixed> $a */
    public static function text(array $a, string $key): string
    {
        $value = $a[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @return array{site: string, period: array{from: string, to: string}} */
    private static function head(Query $query, Period $period): array
    {
        return ['site' => $query->siteKey(), 'period' => ['from' => $period->from, 'to' => $period->to]];
    }

    /** @param array<string, mixed> $a */
    private static function required(array $a, string $key): string
    {
        $value = self::text($a, $key);

        if ($value === '') {
            throw ApiException::field($key, Lang::get('api_required'));
        }

        return $value;
    }

    /** A list argument, as an array or a comma-separated string. @param array<string, mixed> $a @return list<string> */
    private static function list(array $a, string $key): array
    {
        $value = $a[$key] ?? [];
        $items = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');

        return array_values(array_unique(array_filter(array_map(static fn ($v) => is_scalar($v) ? trim((string) $v) : '', $items), 'strlen')));
    }

    private static function userId(): ?int
    {
        try {
            $id = evo()->getLoginUserID('mgr');

            return is_numeric($id) ? (int) $id : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
