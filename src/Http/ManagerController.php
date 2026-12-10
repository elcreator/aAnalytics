<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Doctor\Doctor;
use Elcreator\aAnalytics\Reports\Annotations;
use Elcreator\aAnalytics\Reports\Chart;
use Elcreator\aAnalytics\Reports\Overview;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Manager;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The manager module. One server-rendered page (works without evo-ui and without JavaScript);
 * state changes are plain POST forms with the CSRF token, answered by a 303 back to the page.
 * Reading needs `aanalytics`; annotations and the doctor need `aanalytics_manage`.
 *
 * Never `response()` or `view()`: the CMS helpers need a booted container.
 */
final class ManagerController
{
    public function index(Request $request): Response
    {
        $t = static fn (string $key, array $replace = []): string => Lang::get($key, $replace);

        if (!self::may(Permissions::VIEW)) {
            return $this->render('aAnalytics::denied', ['t' => $t], 403);
        }

        $manage = self::may(Permissions::MANAGE);
        $tab = $manage && $request->query('tab') === 'doctor' ? 'doctor' : 'overview';
        $overview = null;
        $sites = [];
        $notice = self::notice($request);

        if ($tab === 'overview') {
            try {
                $sites = Query::sites();
                $overview = Overview::build(self::query($request), self::period($request));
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
            'sites' => $sites,
            'presets' => array_keys(Period::PRESETS),
            'canManage' => $manage,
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
            'evoTheme' => Manager::evoTheme(),
        ]);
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
        $known = ['annotation_added' => 'ok', 'annotation_deleted' => 'ok', 'annotation_invalid' => 'error', 'annotation_missing' => 'error'];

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

        return (string) preg_replace('#/(?:annotations(?:/[^/]+/delete)?|overview\.json|doctor)$#', '', $path);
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
