<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Doctor\Doctor;
use Elcreator\aAnalytics\Export\Exporter;
use Elcreator\aAnalytics\Goals\Goals;
use Elcreator\aAnalytics\Queue\Dispatcher;
use Elcreator\aAnalytics\Reports\Annotations;
use Elcreator\aAnalytics\Reports\BotTraffic;
use Elcreator\aAnalytics\Reports\Chart;
use Elcreator\aAnalytics\Reports\Content;
use Elcreator\aAnalytics\Reports\GoalReport;
use Elcreator\aAnalytics\Reports\Overview;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Reports\Security;
use Elcreator\aAnalytics\Reports\Vitals;
use Elcreator\aAnalytics\Retention\PartitionJob;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Manager;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The manager module. One server-rendered page (works without evo-ui and without JavaScript);
 * state changes are plain POST forms with the CSRF token, answered by a 303 back to the page.
 * Reading (overview, content, goals, vitals, bots) needs `aanalytics`; the security tab (actors, raw IPs, evidence)
 * needs `aanalytics_security` too; annotations, goals, security actions, partitioning and the doctor need `aanalytics_manage`,
 * the actors exports both `aanalytics_security` and `aanalytics_manage`.
 *
 * Never `response()` or `view()`: the CMS helpers need a booted container.
 */
final class ManagerController
{
    public function index(Request $request): Response
    {
        $t = static fn (string $key, array $replace = []): string => Lang::get($key, $replace);

        if (!self::may(Permissions::VIEW)) {
            return $this->render('aAnalytics::denied', ['t' => $t, 'theme' => Manager::theme()], 403);
        }

        $manage = self::may(Permissions::MANAGE);
        $security = self::may(Permissions::SECURITY);
        $wanted = self::text($request, 'tab');
        $tab = match (true) {
            $manage && $wanted === 'doctor' => 'doctor',
            $wanted === 'content' => 'content',
            $wanted === 'goals' => 'goals',
            $wanted === 'vitals' => 'vitals',
            $wanted === 'bots' => 'bots',
            $security && $wanted === 'security' => 'security',
            default => 'overview',
        };
        $overview = null;
        $content = null;
        $goals = null;
        $bots = null;
        $vitals = null;
        $securityData = null;
        $sites = [];
        $notice = self::notice($request);

        if ($tab !== 'doctor') {
            try {
                $sites = Query::sites();
                $query = self::query($request);
                $period = self::period($request);
                $overview = Overview::build($query, $period);
                $content = $tab === 'content' ? self::contentData($request, $query, $period) : null;
                $goals = $tab === 'goals' ? GoalReport::build($query, $period) : null;
                $bots = $tab === 'bots' ? BotTraffic::build($query, $period, $request->getHost()) : null;
                $vitals = $tab === 'vitals' ? self::vitalsData($request, $query, $period) : null;
                $securityData = $tab === 'security' ? Security::build(self::text($request, 'filter'), self::text($request, 'actor')) : null;
            } catch (\Throwable) {
                // Missing tables (migrations not run): the doctor says why; a viewer gets a short note.
                $notice = ['kind' => 'error', 'text' => Lang::get('not_set_up')];
                $tab = $manage ? 'doctor' : 'overview';
            }
        }

        return $this->render('aAnalytics::page', [
            't' => $t,
            'baseUrl' => self::base($request),
            'csrfToken' => Csrf::token(),
            'o' => $overview,
            'c' => $content,
            'g' => $goals,
            'b' => $bots,
            'v' => $vitals,
            'vitalsChart' => $vitals === null ? '' : Chart::lines(
                $vitals['trend']['days'],
                ['aa-views' => array_map(static fn ($p75) => $p75 ?? 0, $vitals['trend']['p75'])],
                $overview['marks'],
                ['aa-views' => Lang::get('vitals_trend_legend', ['metric' => $vitals['metric']])],
                Lang::get('vitals_trend'),
            ),
            's' => $securityData,
            'securityActions' => Responder::ACTIONS,
            'securityFilters' => Security::FILTERS,
            'goalTypes' => Goals::TYPES,
            'sites' => $sites,
            'presets' => array_keys(Period::PRESETS),
            'canManage' => $manage,
            'canSecurity' => $security,
            'tab' => $tab,
            'checks' => $tab === 'doctor' ? Doctor::run($request, false) : null,
            'notice' => $notice,
            'chart' => $overview === null ? '' : Chart::lines(
                $overview['series']['days'],
                ['aa-views' => $overview['series']['views'], 'aa-visitors' => $overview['series']['visitors']],
                $overview['marks'],
                ['aa-views' => Lang::get('kpi_views'), 'aa-visitors' => Lang::get('kpi_visitors')],
                Lang::get('chart_title'),
            ),
            'theme' => Manager::theme(),
        ]);
    }

    /**
     * The content tab, also as JSON: `group` = document | parent | template | tv (with `tv` =
     * the TV name), `parent` = the tree level (0 = site root).
     */
    public function content(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        $query = self::query($request);
        $period = self::period($request);

        return new JsonResponse(['ok' => true, 'site' => $query->siteKey(), 'period' => ['from' => $period->from, 'to' => $period->to]] + self::contentData($request, $query, $period));
    }

    /** @return array{group: string, tv: string, tvs: array<string, string>, rows: list<array>, tree: array} */
    private static function contentData(Request $request, Query $query, Period $period): array
    {
        $group = self::text($request, 'group');
        $group = in_array($group, Content::GROUPS, true) ? $group : 'document';
        $tvs = Documents::tvs();
        $tv = self::text($request, 'tv') ?? Config::reportTv();
        $tv = isset($tvs[$tv]) ? $tv : '';
        $parent = self::text($request, 'parent');

        return [
            'group' => $group,
            'tv' => $tv,
            'tvs' => $tvs,
            'rows' => $group === 'tv' && $tv === '' ? [] : Content::grouped($query, $period, $group, $tv),
            'tree' => Content::tree($query, $period, $parent !== null && ctype_digit($parent) ? (int) $parent : 0),
        ];
    }

    /** The goals tab as JSON: every goal with its conversions over the period, and the funnels. */
    public function goals(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        $query = self::query($request);
        $period = self::period($request);

        return new JsonResponse(['ok' => true, 'site' => $query->siteKey(), 'period' => ['from' => $period->from, 'to' => $period->to]] + GoalReport::build($query, $period));
    }

    /**
     * The Vitals tab as JSON: `metric` (LCP, INP, CLS, FCP, TTFB), `device` (desktop, mobile,
     * tablet; empty = all), `group` (document, template, device).
     */
    public function vitals(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        $query = self::query($request);
        $period = self::period($request);

        return new JsonResponse(['ok' => true, 'site' => $query->siteKey(), 'period' => ['from' => $period->from, 'to' => $period->to]] + self::vitalsData($request, $query, $period));
    }

    private static function vitalsData(Request $request, Query $query, Period $period): array
    {
        return Vitals::build($query, $period, self::text($request, 'metric'), self::text($request, 'device'), self::text($request, 'group'));
    }

    /** The Bots tab as JSON: by class, by bot, AI crawlers, most scraped pages, edge vs humans. */
    public function bots(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        $query = self::query($request);
        $period = self::period($request);

        return new JsonResponse(['ok' => true, 'site' => $query->siteKey(), 'period' => ['from' => $period->from, 'to' => $period->to]] + BotTraffic::build($query, $period, $request->getHost()));
    }

    /** The Security tab as JSON: mode, counts, feed, actors (`filter`), one actor's timeline (`actor`). */
    public function security(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW) || !self::may(Permissions::SECURITY)) {
            return self::fail('forbidden', 403);
        }

        return new JsonResponse(['ok' => true] + Security::build(self::text($request, 'filter'), self::text($request, 'actor')));
    }

    /** The actors as CSV; raw IPs, so managers who may see security data only. */
    public function securityExport(Request $request): BaseResponse
    {
        if (!self::may(Permissions::MANAGE) || !self::may(Permissions::SECURITY)) {
            return self::fail('forbidden', 403);
        }

        return new Response(Security::csv(self::text($request, 'filter') ?? 'all'), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="aanalytics-actors-' . date('Y-m-d') . '.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * CSV or JSONL (`format`) of one report (`report`, see Exporter::REPORTS) over the period, or
     * of the raw rows (`raw` = hits | events | vitals) of the period's days, streamed. Reports
     * need `aanalytics`; raw rows and the actors need `aanalytics_manage`, the actors (raw IPs)
     * `aanalytics_security` too.
     */
    public function export(Request $request): BaseResponse
    {
        $format = self::text($request, 'format') ?? 'csv';
        $raw = self::text($request, 'raw');
        $report = self::text($request, 'report');
        $what = $raw ?? $report ?? '';
        $valid = in_array($format, Exporter::FORMATS, true)
            && ($raw !== null ? in_array($raw, Exporter::RAW, true) : in_array($report, Exporter::REPORTS, true));

        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        if (!$valid) {
            return self::fail('invalid', 422);
        }

        if (($raw !== null || in_array($report, Exporter::MANAGE_REPORTS, true)) && !self::may(Permissions::MANAGE)) {
            return self::fail('forbidden', 403);
        }

        if (in_array($report, Exporter::SECURITY_REPORTS, true) && !self::may(Permissions::SECURITY)) {
            return self::fail('forbidden', 403);
        }

        $query = self::query($request);
        $period = self::period($request);
        $headers = [
            'Content-Type' => Exporter::contentType($format),
            'Content-Disposition' => 'attachment; filename="' . Exporter::filename($what, $period, $format) . '"',
            'Cache-Control' => 'no-store, private',
        ];

        if ($raw === null) {
            $options = ['metric' => self::text($request, 'metric'), 'device' => self::text($request, 'device'), 'group' => self::text($request, 'group'), 'filter' => self::text($request, 'filter') ?? 'all'];

            return new Response(Exporter::toString(Exporter::report($report, $query, $period, $options), $format), 200, $headers);
        }

        return new StreamedResponse(static function () use ($raw, $query, $period, $format): void {
            $out = fopen('php://output', 'w');
            Exporter::write(Exporter::raw($raw, $query->siteKey(), $period), $format, $out);
            fclose($out);
        }, 200, $headers);
    }

    /** allow / challenge / block / unblock with a reason (and a ttl in seconds for the timed ones). */
    public function securityAction(Request $request): BaseResponse
    {
        // Acting on actors needs seeing them.
        if (!self::may(Permissions::SECURITY)) {
            return self::fail('forbidden', 403);
        }

        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        $ttl = self::text($request, 'ttl');
        $done = (new Responder())->manual(
            self::text($request, 'target') ?? '',
            self::text($request, 'action') ?? '',
            self::text($request, 'reason') ?? '',
            $ttl !== null && ctype_digit($ttl) ? (int) $ttl : null,
            self::userId(),
        );

        return $done
            ? self::answer($request, ['ok' => true], 200, 'security_done')
            : self::answer($request, ['ok' => false, 'error' => 'invalid', 'message' => Lang::get('security_invalid')], 422, 'security_invalid');
    }

    public function storeGoal(Request $request): BaseResponse
    {
        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        Goals::reset();
        $input = [];

        foreach (['key', 'label', 'type', 'by', 'match', 'props', 'value'] as $field) {
            $input[$field] = self::text($request, $field) ?? '';
        }

        $id = Goals::add($input, self::userId());

        if ($id === null) {
            return self::answer($request, ['ok' => false, 'error' => 'invalid', 'message' => Lang::get('goal_invalid')], 422, 'goal_invalid');
        }

        return self::answer($request, ['ok' => true, 'id' => $id], 200, 'goal_added');
    }

    public function deleteGoal(Request $request, $id): BaseResponse
    {
        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        return is_numeric($id) && Goals::delete((int) $id)
            ? self::answer($request, ['ok' => true], 200, 'goal_deleted')
            : self::answer($request, ['ok' => false, 'error' => 'not_found', 'message' => Lang::get('goal_missing')], 404, 'goal_missing');
    }

    public function overview(Request $request): JsonResponse
    {
        if (!self::may(Permissions::VIEW)) {
            return self::fail('forbidden', 403);
        }

        return new JsonResponse(['ok' => true] + Overview::build(self::query($request), self::period($request)));
    }

    public function doctor(Request $request): JsonResponse
    {
        if (!self::may(Permissions::MANAGE)) {
            return self::fail('forbidden', 403);
        }

        $checks = Doctor::run($request, false);

        return new JsonResponse(['ok' => true, 'status' => Doctor::worst($checks), 'checks' => $checks]);
    }

    /** The doctor's "partition the tables" button: queued, because a table with rows is rewritten. */
    public function partition(Request $request): BaseResponse
    {
        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        try {
            $id = Dispatcher::dispatch(PartitionJob::NAME);
        } catch (\Throwable) {
            return self::answer($request, ['ok' => false, 'error' => 'queue', 'message' => Lang::get('partitions_not_queued')], 503, 'partitions_not_queued');
        }

        return self::answer($request, ['ok' => true, 'id' => $id], 202, 'partitions_queued');
    }

    public function storeAnnotation(Request $request): BaseResponse
    {
        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        $site = self::query($request)->siteKey();
        $id = Annotations::add($site, self::text($request, 'day'), self::text($request, 'text'), self::userId());

        if ($id === null) {
            return self::answer($request, ['ok' => false, 'error' => 'invalid', 'message' => Lang::get('annotation_invalid')], 422, 'annotation_invalid');
        }

        return self::answer($request, ['ok' => true, 'id' => $id], 200, 'annotation_added');
    }

    public function deleteAnnotation(Request $request, $id): BaseResponse
    {
        if ($refusal = self::refuse($request)) {
            return $refusal;
        }

        $deleted = is_numeric($id) && Annotations::delete(self::query($request)->siteKey(), (int) $id);

        return $deleted
            ? self::answer($request, ['ok' => true], 200, 'annotation_deleted')
            : self::answer($request, ['ok' => false, 'error' => 'not_found', 'message' => Lang::get('annotation_missing')], 404, 'annotation_missing');
    }

    /** Permission first (a stranger learns nothing about tokens), then the CSRF token. */
    private static function refuse(Request $request): ?BaseResponse
    {
        if (!self::may(Permissions::MANAGE)) {
            return self::fail('forbidden', 403);
        }

        if (!Csrf::valid($request)) {
            return self::fail('csrf', 419);
        }

        return null;
    }

    /** JSON for scripts, else a 303 back to the page with the period and site kept. */
    private static function answer(Request $request, array $json, int $status, string $notice): BaseResponse
    {
        if ($request->expectsJson()) {
            return new JsonResponse($json, $status);
        }

        $keep = array_filter([
            'period' => self::text($request, 'period'),
            'from' => self::text($request, 'from'),
            'to' => self::text($request, 'to'),
            'site' => self::text($request, 'site'),
            'tab' => in_array(self::text($request, 'tab'), ['content', 'goals', 'vitals', 'bots', 'security', 'doctor'], true) ? self::text($request, 'tab') : null,
            'actor' => self::text($request, 'tab') === 'security' ? self::text($request, 'actor') : null,
            'notice' => $notice,
        ], static fn ($value) => $value !== null && $value !== '');

        return new RedirectResponse(self::base($request) . '/?' . http_build_query($keep), 303);
    }

    private static function fail(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $error, 'message' => Lang::get('error_' . $error)], $status);
    }

    private static function period(Request $request): Period
    {
        return Period::make(self::text($request, 'period'), self::text($request, 'from'), self::text($request, 'to'));
    }

    /** Only a site key that has data (or the current one): the parameter never invents a site. */
    private static function query(Request $request): Query
    {
        $wanted = self::text($request, 'site');
        $sites = Query::sites();

        return new Query($wanted !== null && in_array($wanted, $sites, true) ? $wanted : $sites[0]);
    }

    private static function notice(Request $request): ?array
    {
        $notice = self::text($request, 'notice');
        $known = ['annotation_added' => 'ok', 'annotation_deleted' => 'ok', 'annotation_invalid' => 'error', 'annotation_missing' => 'error', 'goal_added' => 'ok', 'goal_deleted' => 'ok', 'goal_invalid' => 'error', 'goal_missing' => 'error', 'security_done' => 'ok', 'security_invalid' => 'error', 'partitions_queued' => 'ok', 'partitions_not_queued' => 'error'];

        return $notice !== null && isset($known[$notice]) ? ['kind' => $known[$notice], 'text' => Lang::get($notice)] : null;
    }

    /** A scalar request value as a string; arrays and objects count as absent. */
    private static function text(Request $request, string $key): ?string
    {
        $value = $request->request->has($key) ? $request->request->all()[$key] : ($request->query->all()[$key] ?? null);

        return is_scalar($value) ? trim((string) $value) : null;
    }

    /**
     * The module's prefix (`/manager/modules/<id>`) from the current path: the page builds
     * every URL from it and nothing hardcodes a module path.
     */
    private static function base(Request $request): string
    {
        $path = rtrim($request->getBaseUrl() . $request->getPathInfo(), '/');

        return (string) preg_replace('#/(?:(?:annotations|goals)(?:/[^/]+/delete)?|overview\.json|content\.json|goals\.json|vitals\.json|bots\.json|security\.json|security\.csv|security/action|partitions|export|doctor)$#', '', $path);
    }

    private static function may(string $permission): bool
    {
        try {
            return (bool) evo()->hasPermission($permission);
        } catch (\Throwable) {
            return false;
        }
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

    private function render(string $view, array $data, int $status = 200): Response
    {
        $html = Container::getInstance()->make('view')->make($view, $data)->render();

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }
}
