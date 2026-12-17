{{--
    The aAnalytics manager page. Rendered into the manager's main frame by a routing module, so it
    owns the whole document. Server-rendered and script-free: it works on a 3.5 manager without
    evo-ui; with evo-ui (3.6+) it takes evo-ui's assets and theme classes.

    View data: $t (translator closure), $baseUrl, $csrfToken, $o (Overview::build(), null on the doctor tab or
    without tables), $c (content tab data, else null), $g (goals tab data, else null), $b (bots tab data, else null),
    $v (Reports\Vitals::build() on the vitals tab, else null), $vitalsChart (SVG markup), $s (Reports\Security::build() on the security tab, else null), $securityActions, $securityFilters, $goalTypes, $sites,
    $presets, $canManage, $canSecurity, $tab, $checks (?list), $notice (?array), $chart (SVG markup), $theme (Manager::theme()).
--}}
@php
    $num = static fn ($value): string => number_format((float) $value, 0, '.', ' ');
    $kpiLabels = ['visitors' => 'kpi_visitors', 'views' => 'kpi_views', 'sessions' => 'kpi_sessions', 'engagement_s' => 'kpi_engagement', 'bounce_rate' => 'kpi_bounce_rate'];
    $fmt = static function (string $name, $value) use ($num): string {
        if ($name === 'engagement_s') {
            return intdiv((int) $value, 60) . 'm ' . str_pad((string) ((int) $value % 60), 2, '0', STR_PAD_LEFT) . 's';
        }

        return $name === 'bounce_rate' ? number_format((float) $value, 1) . '%' : $num($value);
    };
    $custom = $o !== null && $o['period']['preset'] === 'custom';
    $keep = $o === null ? [] : array_filter(['period' => $o['period']['preset'], 'from' => $custom ? $o['period']['from'] : null, 'to' => $custom ? $o['period']['to'] : null, 'site' => count($sites) > 1 ? $o['site'] : null]);
    $link = static fn (array $params): string => $baseUrl . '/?' . http_build_query(array_filter($params + $keep, static fn ($v) => $v !== null && $v !== ''));
    $channelName = [\Elcreator\aAnalytics\Collect\Channel::class, 'label'];
    $sourceName = static function (array $row) use ($channelName): string {
        $channel = $channelName($row['channel']);

        return $row['ref_host'] !== '' ? $channel . ' · ' . $row['ref_host'] : $channel;
    };
    $pct = static fn ($part, $whole): string => $whole > 0 ? number_format(100 * $part / $whole, 0) . '%' : '–';
    $pageName = static fn (array $row): string => $row['path'] !== '' ? $row['path'] : '#' . $row['doc_id'];
@endphp
<!DOCTYPE html>
@if($theme['evoUi'])
<html lang="en" class="evo-ui-page {{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
@else
<html lang="en" class="{{ $theme['classes'] }}">
@endif
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('module_name') }}</title>
    @if($theme['evoUi'])
        @include('evo::partials.assets')
    @endif
    <style>
        {{-- The colours follow the manager, never the system. The manager's switch changes an open page too: evo-ui's script
             sets data-theme-mode, the core's own puts the class of the mode on html and body. --}}
        :root{color-scheme:light}[data-theme-mode="dark"],.darkness{color-scheme:dark}
        .aa{--aa-fg:#1f2937;--aa-muted:#6b7280;--aa-bg:#fff;--aa-card:#f8fafc;--aa-line:#e5e7eb;--aa-accent:#2563eb;--aa-fill:#2563eb;--aa-input:#fff;--aa-edge:#b6bfcb;--aa-hover:#e8eef7;--aa-accent2:#16a34a;--aa-up:#15803d;--aa-down:#b91c1c;--aa-warn:#b45309;
            font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--aa-fg);background:var(--aa-bg);padding:1rem 1.25rem;min-height:100vh;box-sizing:border-box}
        [data-theme-mode="dark"] .aa,.darkness .aa{--aa-fg:var(--evo-ui-text,#e4e6ea);--aa-muted:#a9b0bb;--aa-bg:var(--evo-ui-bg,#212328);--aa-card:var(--evo-ui-surface,#2a2e36);--aa-line:var(--evo-ui-border,#414449);--aa-accent:#7db5fb;--aa-input:#353a44;--aa-edge:#666e7c;--aa-hover:#434954;--aa-accent2:#4ade80;--aa-up:#4ade80;--aa-down:#fca5a5;--aa-warn:#fbbf24}
        .aa *{box-sizing:border-box}
        .aa a{color:var(--aa-accent);text-decoration:none}
        .aa a:hover{text-decoration:underline}
        .aa a:focus-visible,.aa button:focus-visible,.aa input:focus-visible,.aa select:focus-visible,.aa summary:focus-visible{outline:2px solid var(--aa-accent);outline-offset:1px}
        .aa h1{font-size:1.35rem;margin:0}
        .aa h2{font-size:1rem;margin:0 0 .5rem}
        .aa-head{display:flex;flex-wrap:wrap;gap:.75rem 1.5rem;align-items:center;margin-bottom:1rem}
        .aa-tabs{display:flex;flex-wrap:wrap;gap:.25rem}
        .aa-tabs a,.aa-presets a{padding:.3rem .65rem;border-radius:.35rem;text-decoration:none;color:var(--aa-fg);background:var(--aa-input);border:1px solid var(--aa-edge)}
        .aa-tabs a:hover,.aa-presets a:hover{background:var(--aa-hover);text-decoration:none}
        .aa-tabs a.on,.aa-presets a.on,.aa button[type=submit]{background:var(--aa-fill);color:#fff;border-color:var(--aa-fill)}
        .aa-bar{display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center;margin-bottom:1rem}
        .aa-presets{display:flex;flex-wrap:wrap;gap:.25rem;align-items:center}
        .aa input,.aa select,.aa button{font:inherit;color:var(--aa-fg);background:var(--aa-input);border:1px solid var(--aa-edge);border-radius:.35rem;padding:.3rem .6rem}
        .aa input::placeholder{color:var(--aa-muted);opacity:1}
        .aa button{cursor:pointer}
        .aa button:hover{background:var(--aa-hover)}
        .aa button[type=submit]:hover{background:var(--aa-fill);filter:brightness(1.12)}
        .aa .aa-inline button,.aa .aa-inline button:hover{padding:0 .4rem;color:var(--aa-down);background:none;border-color:transparent;filter:none}
        .aa .aa-inline button:hover{border-color:var(--aa-down)}
        .aa summary{cursor:pointer;color:var(--aa-accent)}
        .aa-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem;margin-bottom:1rem}
        .aa-card{background:var(--aa-card);border:1px solid var(--aa-line);border-radius:.5rem;padding:.75rem 1rem}
        .aa>.aa-card+.aa-card{margin-top:.75rem}
        .aa-kpi .v{font-size:1.6rem;font-weight:600}
        .aa-kpi .l,.aa-muted{color:var(--aa-muted);font-size:.85rem}
        .aa-up{color:var(--aa-up)}.aa-down{color:var(--aa-down)}
        .aa-chart{width:100%;height:auto;display:block}
        .aa-grid{stroke:var(--aa-line);stroke-width:1}
        .aa-axis{fill:var(--aa-muted);font-size:11px}
        .aa-line{fill:none;stroke-width:2;vector-effect:non-scaling-stroke}
        .aa-area{stroke:none;opacity:.15}
        .aa-views.aa-line,.aa-views.aa-dot{stroke:var(--aa-accent);fill:var(--aa-accent)}.aa-views.aa-line{fill:none}.aa-views.aa-area{fill:var(--aa-accent)}
        .aa-visitors.aa-line,.aa-visitors.aa-dot{stroke:var(--aa-accent2);fill:var(--aa-accent2)}.aa-visitors.aa-line{fill:none}.aa-visitors.aa-area{fill:var(--aa-accent2)}
        .aa-mark line{stroke:var(--aa-warn);stroke-dasharray:3 3;vector-effect:non-scaling-stroke}.aa-mark circle{fill:var(--aa-warn)}
        .aa-legend{display:flex;gap:1rem;font-size:.85rem;color:var(--aa-muted);margin-top:.25rem}
        .aa-key::before{content:"";display:inline-block;width:.8rem;height:.25rem;margin-right:.35rem;vertical-align:middle;border-radius:2px}
        .aa-key.aa-views::before{background:var(--aa-accent)}.aa-key.aa-visitors::before{background:var(--aa-accent2)}
        .aa-tables{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:.75rem;margin:1rem 0}
        .aa table{width:100%;border-collapse:collapse}
        .aa td,.aa th{padding:.3rem .25rem;border-bottom:1px solid var(--aa-line);text-align:left;vertical-align:top}
        .aa th{font-weight:600;color:var(--aa-muted);font-size:.8rem}
        .aa td.n,.aa th.n{text-align:right;white-space:nowrap}
        .aa td.p{word-break:break-all}
        .aa-notice{padding:.5rem .75rem;border-radius:.35rem;margin-bottom:1rem;border:1px solid var(--aa-line)}
        .aa-notice.ok{border-color:var(--aa-up)}.aa-notice.error{border-color:var(--aa-down)}
        .aa-status{display:inline-block;min-width:3.2rem;text-align:center;border-radius:.25rem;padding:0 .35rem;font-size:.75rem;font-weight:600;text-transform:uppercase;color:#fff}
        .aa-status.ok{background:#15803d}.aa-status.info{background:#475569}.aa-status.warn{background:#b45309}.aa-status.fail{background:#b91c1c}
        .aa-inline{display:inline}
        .aa-modal{max-width:min(40rem,calc(100vw - 2rem));max-height:85vh;overflow:auto;margin:auto;padding:1rem 1.25rem;color:var(--aa-fg);background:var(--aa-bg);border:1px solid var(--aa-line);border-radius:.5rem}
        .aa-modal::backdrop{background:rgba(0,0,0,.45)}
        .aa-modal dt{font-weight:600;margin-top:.75rem}.aa-modal dd{margin:.15rem 0 0}
        .aa-modal pre{padding:.5rem .75rem;overflow:auto;background:var(--aa-card);border:1px solid var(--aa-line);border-radius:.35rem}
        .aa-row{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center}
    </style>
</head>
@if($theme['evoUi'])
<body class="evo-ui-page {{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
<div class="evo-ui {{ $theme['classes'] }}" data-evo-ui-root data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
@else
<body class="{{ $theme['classes'] }}" style="margin:0">
<div>
@endif
<div class="aa" id="aa">
    <header class="aa-head">
        <h1>{{ $t('module_name') }}</h1>
        <nav class="aa-tabs">
            <a href="{{ $link([]) }}" class="{{ $tab === 'overview' ? 'on' : '' }}">{{ $t('tab_overview') }}</a>
            <a href="{{ $link(['tab' => 'content']) }}" class="{{ $tab === 'content' ? 'on' : '' }}">{{ $t('tab_content') }}</a>
            <a href="{{ $link(['tab' => 'goals']) }}" class="{{ $tab === 'goals' ? 'on' : '' }}">{{ $t('tab_goals') }}</a>
            <a href="{{ $link(['tab' => 'vitals']) }}" class="{{ $tab === 'vitals' ? 'on' : '' }}">{{ $t('tab_vitals') }}</a>
            <a href="{{ $link(['tab' => 'bots']) }}" class="{{ $tab === 'bots' ? 'on' : '' }}">{{ $t('tab_bots') }}</a>
            @if($canSecurity ?? false)
                <a href="{{ $link(['tab' => 'security']) }}" class="{{ $tab === 'security' ? 'on' : '' }}">{{ $t('tab_security') }}</a>
            @endif
            @if($canManage)
                <a href="{{ $link(['tab' => 'doctor']) }}" class="{{ $tab === 'doctor' ? 'on' : '' }}">{{ $t('tab_doctor') }}</a>
            @endif
        </nav>
    </header>

    @if($notice)
        <div class="aa-notice {{ $notice['kind'] }}" role="status">{{ $notice['text'] }}</div>
    @endif

@if($tab === 'doctor')
    @php $queueReady = in_array('queue:ok', array_map(static fn (array $check): string => $check['id'] . ':' . $check['status'], $checks), true); @endphp
    <section class="aa-card">
        <h2>{{ $t('doctor_title') }}</h2>
        <table>
            <tbody>
            @foreach($checks as $check)
                <tr>
                    <td style="width:5rem"><span class="aa-status {{ $check['status'] }}">{{ $t('status_' . $check['status']) }}</span></td>
                    <td style="width:9rem">{{ $t('check_' . $check['id']) }}</td>
                    <td>{{ $check['message'] }}
                        @if($check['id'] === 'partitions' && $check['status'] === 'warn' && !$queueReady)
                            <div class="aa-muted">{{ $t('partitions_no_worker') }}</div>
                        @elseif($check['id'] === 'partitions' && $check['status'] === 'warn')
                            <form method="post" action="{{ $baseUrl }}/partitions" class="aa-row" style="margin-top:.35rem">
                                <input type="hidden" name="_token" value="{{ $csrfToken }}">
                                <input type="hidden" name="tab" value="doctor">
                                <button type="submit">{{ $t('partitions_button') }}</button>
                                <span class="aa-muted">{{ $t('partitions_button_hint') }}</span>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="aa-muted">{{ $t('doctor_cli_hint') }}</p>
    </section>
@elseif($tab === 'security' && ($s ?? null) !== null)
    @php
        $secLink = static fn (array $params): string => $baseUrl . '/?' . http_build_query(array_filter($params + ['tab' => 'security'], static fn ($v) => $v !== null && $v !== ''));
        $stateClass = static fn (string $state): string => ['block' => 'fail', 'challenge' => 'warn', 'allow' => 'ok'][$state] ?? 'info';
    @endphp
    <section class="aa-kpis">
        <div class="aa-card aa-kpi"><div class="l">{{ $t('security_mode') }}</div><div class="v">{{ $t('security_mode_' . $s['mode']) }}</div><div class="aa-muted">{{ $t('security_mode_' . $s['mode'] . '_hint') }}</div><button type="button" popovertarget="aa-modes" style="margin-top:.5rem">{{ $t('security_modes_button') }}</button></div>
        <div class="aa-card aa-kpi"><div class="l">{{ $t('security_blocked') }}</div><div class="v">{{ $num($s['counts']['block']) }}</div><div class="aa-muted">{{ $t('security_threshold', ['score' => $s['thresholds']['block']]) }}</div></div>
        <div class="aa-card aa-kpi"><div class="l">{{ $t('security_challenged') }}</div><div class="v">{{ $num($s['counts']['challenge']) }}</div><div class="aa-muted">{{ $t('security_threshold', ['score' => $s['thresholds']['challenge']]) }}</div></div>
        <div class="aa-card aa-kpi"><div class="l">{{ $t('security_suggested') }}</div><div class="v">{{ $num($s['counts']['suggested']) }}</div><div class="aa-muted">{{ $t('security_suggested_hint') }}</div></div>
    </section>

    {{-- A native popover: opens as a dialog without any JavaScript. --}}
    <div id="aa-modes" class="aa-modal" popover role="dialog" aria-labelledby="aa-modes-title">
        <h2 id="aa-modes-title">{{ $t('security_modes_title') }}</h2>
        <dl>
            @foreach(\Elcreator\aAnalytics\Support\Config::SECURITY_MODES as $mode)
                <dt>{{ $t('security_mode_' . $mode) }} <code class="aa-muted" style="font-weight:400">'{{ $mode }}'</code>@if($mode === $s['mode']) <span class="aa-status ok">{{ $t('security_modes_current') }}</span>@endif</dt>
                <dd>{{ $t('security_mode_' . $mode . '_about', ['challenge' => $s['thresholds']['challenge'], 'block' => $s['thresholds']['block']]) }}</dd>
            @endforeach
        </dl>
        <h2 style="margin-top:1rem">{{ $t('security_modes_how') }}</h2>
        <p>{{ $t('security_modes_file') }}</p>
        <pre><code>&lt;?php

return [
    'security' =&gt; [
        'mode' =&gt; '{{ $s['mode'] === 'observe' ? 'suggest' : 'observe' }}',
    ],
];</code></pre>
        <p class="aa-muted">{{ $t('security_modes_after') }}</p>
        <button type="button" popovertarget="aa-modes" popovertargetaction="hide">{{ $t('close') }}</button>
    </div>

    @if($s['actor'] !== null)
        @php $a = $s['actor']; @endphp
        <section class="aa-card">
            <h2>{{ $t('security_actor', ['ip' => $a['ip']]) }} <span class="aa-status {{ $stateClass($a['status']) }}">{{ $t('security_state_' . $a['status']) }}</span></h2>
            <p class="aa-muted">{{ $t('security_actor_meta', ['score' => $a['score'], 'first' => $a['first_seen'], 'last' => $a['last_seen']]) }}@if($a['status_until']) · {{ $t('security_until', ['until' => $a['status_until']]) }}@endif @if($a['verified_bot'] !== '') · {{ $t('security_verified_bot', ['bot' => $a['verified_bot']]) }}@endif @if($a['allowed']) · {{ $t('security_allowed_' . $a['allowed']) }}@endif</p>
            @if($a['note'] !== '')<p>{{ $a['note'] }}</p>@endif
            @if($canManage)
                <form method="post" action="{{ $baseUrl }}/security/action" class="aa-row">
                    <input type="hidden" name="_token" value="{{ $csrfToken }}">
                    <input type="hidden" name="tab" value="security">
                    <input type="hidden" name="actor" value="{{ $a['key'] }}">
                    <input type="hidden" name="target" value="{{ $a['key'] }}">
                    <select name="action" aria-label="{{ $t('security_action') }}">
                        @foreach($securityActions as $action)<option value="{{ $action }}">{{ $t('security_action_' . $action) }}</option>@endforeach
                    </select>
                    <select name="ttl" aria-label="{{ $t('security_ttl') }}">
                        <option value="">{{ $t('security_ttl_default') }}</option>
                        <option value="3600">{{ $t('security_ttl_hour') }}</option>
                        <option value="86400">{{ $t('security_ttl_day') }}</option>
                        <option value="604800">{{ $t('security_ttl_week') }}</option>
                    </select>
                    <input type="text" name="reason" required maxlength="200" placeholder="{{ $t('security_reason') }}" aria-label="{{ $t('security_reason') }}">
                    <button type="submit">{{ $t('security_apply') }}</button>
                </form>
            @endif
            <h2>{{ $t('security_timeline') }}</h2>
            <table>
                <thead><tr><th>{{ $t('security_col_time') }}</th><th>{{ $t('security_col_detector') }}</th><th class="n">{{ $t('security_col_delta') }}</th><th>{{ $t('security_col_reason') }}</th><th>{{ $t('security_col_detail') }}</th></tr></thead>
                <tbody>
                @forelse($a['timeline'] as $e)
                    <tr><td>{{ $e['ts'] }}</td><td>{{ $e['detector'] }}</td><td class="n">{{ $e['delta'] > 0 ? '+' . $e['delta'] : $e['delta'] }}</td><td>{{ $e['reason'] }}</td><td class="aa-muted" style="word-break:break-all">{{ json_encode(array_diff_key($e['detail'], ['reason' => 1, 'signals' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</td></tr>
                @empty
                    <tr><td colspan="5" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    @endif

    <section class="aa-card">
        <h2>{{ $t('security_actors') }}</h2>
        <p class="aa-presets">
            @foreach($securityFilters as $filter)
                <a href="{{ $secLink(['filter' => $filter === 'all' ? null : $filter]) }}" class="{{ $s['filter'] === $filter ? 'on' : '' }}">{{ $t('security_filter_' . $filter) }}</a>
            @endforeach
            @if($canManage)<a href="{{ $baseUrl }}/security.csv?{{ http_build_query(['filter' => $s['filter']]) }}">{{ $t('security_export') }}</a>@endif
        </p>
        <table>
            <thead><tr><th>{{ $t('security_col_ip') }}</th><th class="n">{{ $t('security_col_score') }}</th><th>{{ $t('security_col_state') }}</th><th>{{ $t('security_col_recommended') }}</th><th>{{ $t('security_col_first') }}</th><th>{{ $t('security_col_last') }}</th><th></th></tr></thead>
            <tbody>
            @forelse($s['actors'] as $row)
                <tr>
                    <td><a href="{{ $secLink(['actor' => $row['key'], 'filter' => $s['filter'] === 'all' ? null : $s['filter']]) }}">{{ $row['ip'] }}</a></td>
                    <td class="n">{{ $num($row['score']) }}</td>
                    <td><span class="aa-status {{ $stateClass($row['status']) }}">{{ $t('security_state_' . $row['status']) }}</span>@if($row['status_until']) <span class="aa-muted">{{ $row['status_until'] }}</span>@endif</td>
                    <td>{{ $t('security_state_' . $row['recommended']) }}</td>
                    <td class="aa-muted">{{ $row['first_seen'] }}</td>
                    <td class="aa-muted">{{ $row['last_seen'] }}</td>
                    <td>@if($row['verified_bot'] !== '')<span class="aa-status ok">{{ $row['verified_bot'] }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="aa-muted">{{ $t('no_data') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>

    <section class="aa-card">
        <h2>{{ $t('security_feed') }}</h2>
        <table>
            <thead><tr><th>{{ $t('security_col_time') }}</th><th>{{ $t('security_col_ip') }}</th><th>{{ $t('security_col_detector') }}</th><th class="n">{{ $t('security_col_delta') }}</th><th>{{ $t('security_col_reason') }}</th></tr></thead>
            <tbody>
            @forelse($s['feed'] as $e)
                <tr><td>{{ $e['ts'] }}</td><td><a href="{{ $secLink(['actor' => $e['key']]) }}">{{ $e['ip'] }}</a></td><td>{{ $e['detector'] }}</td><td class="n">{{ $e['delta'] > 0 ? '+' . $e['delta'] : $e['delta'] }}</td><td>{{ $e['reason'] }}</td></tr>
            @empty
                <tr><td colspan="5" class="aa-muted">{{ $t('no_data') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
@elseif($o === null)
    <p class="aa-muted">{{ $t('not_set_up') }}</p>
@else
    <form class="aa-bar" method="get" action="{{ $baseUrl }}/">
        <div class="aa-presets">
            @foreach($presets as $preset)
                <a href="{{ $baseUrl }}/?{{ http_build_query(array_filter(['tab' => in_array($tab, ['content', 'goals', 'vitals', 'bots'], true) ? $tab : null, 'period' => $preset, 'site' => count($sites) > 1 ? $o['site'] : null, 'group' => $c['group'] ?? $v['group'] ?? null, 'tv' => $c['tv'] ?? null, 'metric' => $v['metric'] ?? null, 'device' => $v['device'] ?? null])) }}" class="{{ $o['period']['preset'] === $preset ? 'on' : '' }}">{{ $t('period_' . $preset) }}</a>
            @endforeach
        </div>
        <span class="aa-row">
            <input type="hidden" name="period" value="custom">
            @if($g !== null)<input type="hidden" name="tab" value="goals">@endif
            @if($b !== null)<input type="hidden" name="tab" value="bots">@endif
            @if($v !== null)
                <input type="hidden" name="tab" value="vitals">
                @foreach(['metric' => $v['metric'], 'device' => $v['device'], 'group' => $v['group']] as $name => $value)
                    @if($value !== '')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                @endforeach
            @endif
            @if($c !== null)
                <input type="hidden" name="tab" value="content">
                <input type="hidden" name="group" value="{{ $c['group'] }}">
                @if($c['tv'] !== '')<input type="hidden" name="tv" value="{{ $c['tv'] }}">@endif
            @endif
            <input type="date" name="from" value="{{ $o['period']['from'] }}" aria-label="{{ $t('period_from') }}">
            <span>–</span>
            <input type="date" name="to" value="{{ $o['period']['to'] }}" aria-label="{{ $t('period_to') }}">
            @if(count($sites) > 1)
                <select name="site" aria-label="{{ $t('site') }}">
                    @foreach($sites as $key)
                        <option value="{{ $key }}" @if($key === $o['site']) selected @endif>{{ $key }}</option>
                    @endforeach
                </select>
            @endif
            <button type="submit">{{ $t('period_apply') }}</button>
        </span>
        <span class="aa-muted">{{ $t('compared_with', ['from' => $o['previous']['from'], 'to' => $o['previous']['to']]) }}</span>
    </form>
    <details class="aa-muted" style="margin:.25rem 0 .75rem">
        <summary>{{ $t('export_title') }}</summary>
        <p class="aa-row" style="flex-wrap:wrap;gap:.25rem .75rem">
            @foreach(array_diff(\Elcreator\aAnalytics\Export\Exporter::REPORTS, \Elcreator\aAnalytics\Export\Exporter::MANAGE_REPORTS) as $report)
                <span>{{ $report }}: <a href="{{ $baseUrl }}/export?{{ http_build_query(['report' => $report, 'format' => 'csv'] + $keep) }}">CSV</a> · <a href="{{ $baseUrl }}/export?{{ http_build_query(['report' => $report, 'format' => 'jsonl'] + $keep) }}">JSONL</a></span>
            @endforeach
        </p>
        @if($canManage)
            <p class="aa-row" style="flex-wrap:wrap;gap:.25rem .75rem">
                {{ $t('export_raw') }}
                @foreach(\Elcreator\aAnalytics\Export\Exporter::RAW as $table)
                    <span>{{ $table }}: <a href="{{ $baseUrl }}/export?{{ http_build_query(['raw' => $table, 'format' => 'csv'] + $keep) }}">CSV</a> · <a href="{{ $baseUrl }}/export?{{ http_build_query(['raw' => $table, 'format' => 'jsonl'] + $keep) }}">JSONL</a></span>
                @endforeach
            </p>
        @endif
    </details>

@if($v !== null)
    @php
        $vLink = static fn (array $params): string => $link($params + ['tab' => 'vitals', 'metric' => $v['metric'], 'device' => $v['device'], 'group' => $v['group']]);
        $vFmt = [\Elcreator\aAnalytics\Reports\Vitals::class, 'format'];
        $vClass = static fn (string $rating): string => match ($rating) { 'good' => 'ok', 'needs-improvement' => 'warn', 'poor' => 'fail', default => 'info' };
        $bytes = static fn (int $b): string => $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : ($b > 0 ? number_format($b / 1024, 0) . ' KB' : '–');
        $vPage = static fn (array $row): string => $row['path'] !== '' ? $row['path'] : '#' . $row['doc_id'];
    @endphp
    <section class="aa-kpis" id="aa-vitals">
        @foreach($v['summary'] as $metric => $m)
            <a class="aa-card aa-kpi" href="{{ $vLink(['metric' => $metric]) }}#aa-vitals" style="text-decoration:none;color:inherit{{ $metric === $v['metric'] ? ';outline:2px solid currentColor' : '' }}">
                <div class="l">{{ $metric }} · p75</div>
                <div class="v">{{ $vFmt($metric, $m['p75']) }}</div>
                <div class="aa-muted">@if($m['samples'] > 0)<span class="aa-status {{ $vClass($m['rating']) }}">{{ $t('vitals_rating_' . str_replace('-', '_', $m['rating'])) }}</span> {{ $t('vitals_samples', ['n' => $num($m['samples']), 'good' => $m['good']]) }}@else{{ $t('no_data') }}@endif</div>
            </a>
        @endforeach
    </section>
    <p class="aa-presets">
        <span class="aa-muted">{{ $t('vitals_device') }}:</span>
        <a href="{{ $vLink(['device' => null]) }}" class="{{ $v['device'] === '' ? 'on' : '' }}">{{ $t('vitals_all_devices') }}</a>
        @foreach(\Elcreator\aAnalytics\Reports\Vitals::DEVICES as $device)
            <a href="{{ $vLink(['device' => $device]) }}" class="{{ $v['device'] === $device ? 'on' : '' }}">{{ $device }}</a>
        @endforeach
        @if($v['clamped'])<span class="aa-muted">{{ $t('vitals_clamped', ['from' => $v['from']]) }}</span>@endif
    </p>
    <section class="aa-card">
        {!! $vitalsChart !!}
    </section>
    <div class="aa-tables">
        <section class="aa-card" style="grid-column:1/-1" id="aa-vitals-groups">
            <h2>{{ $t('vitals_by', ['metric' => $v['metric']]) }}</h2>
            <p class="aa-presets">
                @foreach(\Elcreator\aAnalytics\Reports\Vitals::GROUPS as $group)
                    <a href="{{ $vLink(['group' => $group]) }}#aa-vitals-groups" class="{{ $v['group'] === $group ? 'on' : '' }}">{{ $t('vitals_group_' . $group) }}</a>
                @endforeach
            </p>
            <table>
                <thead><tr><th>{{ $t('vitals_group_' . $v['group']) }}</th><th class="n">p75</th><th class="n">{{ $t('vitals_col_samples') }}</th></tr></thead>
                <tbody>
                @forelse($v['groups'] as $row)
                    <tr><td class="p">{{ $row['label'] !== '' ? $row['label'] : '–' }}@if($v['group'] === 'document' && ctype_digit($row['key'])) <span class="aa-muted">#{{ $row['key'] }}</span>@endif</td><td class="n"><span class="aa-status {{ $vClass($row['rating']) }}">{{ $vFmt($v['metric'], $row['p75']) }}</span></td><td class="n">{{ $num($row['samples']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card" style="grid-column:1/-1" id="aa-vitals-worst">
            <h2>{{ $t('vitals_worst', ['metric' => $v['metric']]) }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">p75</th><th class="n">{{ $t('vitals_col_samples') }}</th><th>{{ $v['metric'] === 'INP' ? $t('vitals_col_inp') : $t('vitals_col_lcp') }}</th></tr></thead>
                <tbody>
                @forelse($v['worst'] as $row)
                    <tr>
                        <td class="p">{{ $vPage($row) }}</td>
                        <td class="n"><span class="aa-status {{ $vClass($row['rating']) }}">{{ $vFmt($v['metric'], $row['p75']) }}</span></td>
                        <td class="n">{{ $num($row['samples']) }}</td>
                        @if($v['metric'] === 'INP')
                        <td class="p">{{ $row['inp'] !== '' ? $row['inp'] : '–' }}</td>
                        @else
                        <td class="p">@if($row['lcp']['element'] !== ''){{ $t('vitals_element_' . $row['lcp']['element']) }}@if($row['lcp']['resource'] !== '') · {{ $row['lcp']['resource'] }}@endif @if($row['lcp']['bytes'] > 0) · {{ $bytes($row['lcp']['bytes']) }}@endif @if($row['lcp']['width'] > 0) · {{ $t('vitals_shown_at', ['w' => $row['lcp']['width']]) }}@endif @else–@endif</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="4" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card" style="grid-column:1/-1" id="aa-vitals-images">
            <h2>{{ $t('vitals_images') }}</h2>
            <p class="aa-muted">{{ $t('vitals_images_hint') }}</p>
            <table>
                <thead><tr><th>{{ $t('vitals_col_resource') }}</th><th class="n">{{ $t('vitals_col_slow') }}</th><th class="n">LCP p75</th><th class="n">{{ $t('vitals_col_pages') }}</th><th class="n">{{ $t('vitals_col_size') }}</th><th>{{ $t('vitals_col_action') }}</th></tr></thead>
                <tbody>
                @forelse($v['images'] as $row)
                    <tr>
                        <td class="p">{{ $row['url'] }}</td>
                        <td class="n">{{ $num($row['slow']) }} / {{ $num($row['samples']) }}</td>
                        <td class="n">{{ $vFmt('LCP', $row['p75']) }}</td>
                        <td class="n">{{ $num($row['pages']) }}</td>
                        <td class="n">{{ $bytes($row['bytes']) }}@if($row['width'] > 0) · {{ $t('vitals_shown_at', ['w' => $row['width']]) }}@endif @if($row['natural_width'] > 0) <span class="aa-muted">({{ $row['natural_width'] }} px)</span>@endif</td>
                        <td>
                            @forelse($row['actions'] as $action)
                                <a href="{{ $action['url'] }}" target="main">{{ $t('vitals_action_' . $action['kind']) }}@if($action['width'] > 0) {{ $t('vitals_action_width', ['w' => $action['width']]) }}@endif</a>@if(!$loop->last) · @endif
                            @empty
                                <span class="aa-muted">{{ $t('vitals_action_none') }}</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>
@elseif($b !== null)
    @php $botName = static fn (array $row): string => $row['bot_name'] !== '' ? $row['bot_name'] : $t('bot_unnamed'); @endphp
    <section class="aa-kpis">
        <div class="aa-card aa-kpi"><div class="l">{{ $t('bots_hits') }}</div><div class="v">{{ $num($b['hits']) }}</div><div class="aa-muted">{{ $t('bots_hits_hint') }}</div></div>
        <div class="aa-card aa-kpi"><div class="l">{{ $t('bots_humans') }}</div><div class="v">{{ $num($b['humans']) }}</div><div class="aa-muted">{{ $t('bots_humans_hint') }}</div></div>
        @if($b['edge'] !== null)
            <div class="aa-card aa-kpi" id="aa-edge">
                <div class="l">{{ $t('bots_edge') }}</div>
                <div class="v">{{ $num($b['edge']['page_views']) }}</div>
                <div class="aa-muted">{{ $b['edge']['bot_share'] === null ? $t('bots_edge_none') : $t('bots_edge_share', ['share' => number_format($b['edge']['bot_share'], 1), 'requests' => $num($b['edge']['requests'])]) }}</div>
            </div>
        @endif
    </section>
    <div class="aa-tables">
        <section class="aa-card">
            <h2>{{ $t('bots_by_class') }}</h2>
            <table>
                <thead><tr><th>{{ $t('bots_class') }}</th><th class="n">{{ $t('bots_col_hits') }}</th><th class="n">{{ $t('kpi_visitors') }}</th></tr></thead>
                <tbody>
                @forelse($b['classes'] as $row)
                    <tr><td>{{ $t('bot_class_' . ($row['bot_kind'] !== '' ? str_replace('-', '_', $row['bot_kind']) : 'other')) }}</td><td class="n">{{ $num($row['hits']) }}</td><td class="n">{{ $num($row['visitors']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card" id="aa-ai">
            <h2>{{ $t('bots_ai') }}</h2>
            <table>
                <thead><tr><th>{{ $t('bots_bot') }}</th><th class="n">{{ $t('bots_col_hits') }}</th></tr></thead>
                <tbody>
                @forelse($b['ai'] as $row)
                    <tr><td>{{ $botName($row) }}</td><td class="n">{{ $num($row['hits']) }}</td></tr>
                @empty
                    <tr><td colspan="2" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
            @if($b['cloudflare'] !== null)
                <p><a href="{{ $b['cloudflare'] }}" target="main">{{ $t('bots_ai_block') }}</a></p>
            @else
                <p class="aa-muted">{{ $t('bots_ai_hint') }}</p>
            @endif
        </section>
        <section class="aa-card" style="grid-column:1/-1">
            <h2>{{ $t('bots_by_bot') }}</h2>
            <table>
                <thead><tr><th>{{ $t('bots_bot') }}</th><th>{{ $t('bots_class') }}</th><th>{{ $t('bots_check') }}</th><th class="n">{{ $t('bots_col_hits') }}</th><th class="n">{{ $t('kpi_visitors') }}</th></tr></thead>
                <tbody>
                @forelse($b['bots'] as $row)
                    <tr>
                        <td>{{ $botName($row) }}</td>
                        <td>{{ $t('bot_class_' . ($row['bot_kind'] !== '' ? str_replace('-', '_', $row['bot_kind']) : 'other')) }}</td>
                        <td>{{ $row['bot_check'] !== '' ? $t('bot_check_' . $row['bot_check']) : '–' }}</td>
                        <td class="n">{{ $num($row['hits']) }}</td>
                        <td class="n">{{ $num($row['visitors']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card" style="grid-column:1/-1">
            <h2>{{ $t('bots_pages') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">{{ $t('bots_col_hits') }}</th><th class="n">{{ $t('bots_col_ai') }}</th></tr></thead>
                <tbody>
                @forelse($b['pages'] as $row)
                    <tr><td class="p">{{ $pageName($row) }}</td><td class="n">{{ $num($row['hits']) }}</td><td class="n">{{ $num($row['ai_hits']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>
@elseif($g !== null)
    @php $keepGoals = $keep + ['tab' => 'goals']; @endphp
    <div class="aa-tables">
        <section class="aa-card" style="grid-column:1/-1" id="aa-goals">
            <h2>{{ $t('goals_title') }}</h2>
            <table>
                <thead><tr><th>{{ $t('goal_name') }}</th><th>{{ $t('goal_rule') }}</th><th class="n">{{ $t('goal_conversions') }}</th><th class="n">{{ $t('kpi_visitors') }}</th><th class="n">{{ $t('goal_rate') }}</th><th class="n">{{ $t('goal_value') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($g['goals'] as $goal)
                    <tr>
                        <td>{{ $goal['label'] }} <span class="aa-muted">{{ $goal['key'] }}</span></td>
                        <td class="p">{{ $t('goal_type_' . $goal['type']) }}: {{ $goal['rule'] }}</td>
                        <td class="n">{{ $num($goal['conversions']) }}</td>
                        <td class="n">{{ $num($goal['visitors']) }}</td>
                        <td class="n">{{ $goal['rate'] === null ? '–' : number_format($goal['rate'], 1) . '%' }}</td>
                        <td class="n">{{ number_format($goal['value_sum'], 2, '.', ' ') }}</td>
                        <td class="n">
                            @if($goal['source'] === 'db' && $canManage)
                                <form class="aa-inline" method="post" action="{{ $baseUrl }}/goals/{{ $goal['id'] }}/delete">
                                    <input type="hidden" name="_token" value="{{ $csrfToken }}">
                                    @foreach($keepGoals as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                                    <button type="submit" title="{{ $t('goal_delete') }}">×</button>
                                </form>
                            @elseif($goal['source'] === 'config')
                                <span class="aa-muted">{{ $t('goal_source_config') }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="aa-muted">{{ $t('goals_none') }}</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="aa-muted">{{ $t('goals_rate_hint', ['sessions' => $num($g['sessions'])]) }}</p>
            @if($canManage)
                <form class="aa-row" method="post" action="{{ $baseUrl }}/goals" style="margin-top:.5rem">
                    <input type="hidden" name="_token" value="{{ $csrfToken }}">
                    @foreach($keepGoals as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <input type="text" name="key" maxlength="64" required pattern="[a-z0-9][a-z0-9_.\-]*" placeholder="{{ $t('goal_key') }}" aria-label="{{ $t('goal_key') }}">
                    <input type="text" name="label" maxlength="191" placeholder="{{ $t('goal_label') }}" aria-label="{{ $t('goal_label') }}">
                    <select name="type" aria-label="{{ $t('goal_rule') }}">
                        @foreach($goalTypes as $type)<option value="{{ $type }}">{{ $t('goal_type_' . $type) }}</option>@endforeach
                    </select>
                    <select name="by" aria-label="{{ $t('goal_type_pageview') }}">
                        @foreach(['path', 'doc_id', 'template'] as $by)<option value="{{ $by }}">{{ $t('goal_by_' . $by) }}</option>@endforeach
                    </select>
                    <input type="text" name="match" maxlength="1024" required placeholder="{{ $t('goal_match') }}" aria-label="{{ $t('goal_match') }}" style="flex:1;min-width:10rem">
                    <input type="text" name="props" maxlength="500" placeholder="{{ $t('goal_props') }}" aria-label="{{ $t('goal_props') }}">
                    <input type="text" name="value" maxlength="20" inputmode="decimal" placeholder="{{ $t('goal_value') }}" aria-label="{{ $t('goal_value') }}" style="width:6rem">
                    <button type="submit">{{ $t('goal_add') }}</button>
                </form>
            @endif
        </section>
        <section class="aa-card" style="grid-column:1/-1" id="aa-funnels">
            <h2>{{ $t('funnels_title') }}</h2>
            @forelse($g['funnels'] as $funnel)
                <h3 style="font-size:.95rem;margin:.75rem 0 .25rem">{{ $funnel['label'] }}
                    <span class="aa-muted">{{ $funnel['window'] === 'session' ? $t('funnel_window_session') : $t('funnel_window_seconds', ['seconds' => $funnel['window']]) }} · {{ $t('funnel_range', ['from' => $funnel['from'], 'to' => $funnel['to']]) }}</span></h3>
                <table>
                    <thead><tr><th>{{ $t('funnel_step') }}</th><th class="n">{{ $t('funnel_reached') }}</th><th class="n">{{ $t('funnel_from_previous') }}</th><th class="n">{{ $t('funnel_overall') }}</th><th class="n">{{ $t('funnel_drop') }}</th></tr></thead>
                    <tbody>
                    @foreach($funnel['steps'] as $i => $step)
                        <tr>
                            <td>{{ $i + 1 }}. {{ $step['label'] }}</td>
                            <td class="n">{{ $num($step['count']) }}</td>
                            <td class="n">{{ $step['rate'] === null ? '–' : number_format($step['rate'], 1) . '%' }}</td>
                            <td class="n">{{ $step['overall'] === null ? '–' : number_format($step['overall'], 1) . '%' }}</td>
                            <td class="n">{{ $i === 0 ? '–' : $num($step['drop']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @empty
                <p class="aa-muted">{{ $t('funnels_none') }}</p>
            @endforelse
        </section>
    </div>
@elseif($c !== null)
    @php
        $groupLink = static fn (array $params): string => $link($params + ['tab' => 'content', 'group' => $c['group'], 'tv' => $c['tv'] !== '' ? $c['tv'] : null]);
        $groupLabel = static function (array $row) use ($c, $t): string {
            if ($row['label'] !== '') {
                return $row['label'];
            }

            return match ($c['group']) {
                'parent' => $t('content_root'),
                'tv' => $t('content_tv_empty'),
                default => $t('unknown'),
            };
        };
    @endphp
    <div class="aa-tables">
        <section class="aa-card" style="grid-column:1/-1">
            <h2>{{ $t('content_title') }}</h2>
            <div class="aa-row" style="margin-bottom:.5rem">
                <span class="aa-presets">
                    @foreach(\Elcreator\aAnalytics\Reports\Content::GROUPS as $group)
                        <a href="{{ $groupLink(['group' => $group]) }}" class="{{ $c['group'] === $group ? 'on' : '' }}">{{ $t('content_by_' . $group) }}</a>
                    @endforeach
                </span>
                @if($c['group'] === 'tv')
                    <form class="aa-row" method="get" action="{{ $baseUrl }}/">
                        @foreach(['tab' => 'content', 'group' => 'tv'] + $keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                        <select name="tv" aria-label="{{ $t('content_by_tv') }}">
                            <option value="">{{ $t('content_tv_pick') }}</option>
                            @foreach($c['tvs'] as $name => $caption)
                                <option value="{{ $name }}" @if($name === $c['tv']) selected @endif>{{ $caption !== '' ? $caption . ' (' . $name . ')' : $name }}</option>
                            @endforeach
                        </select>
                        <button type="submit">{{ $t('period_apply') }}</button>
                    </form>
                @endif
            </div>
            <table>
                <thead><tr><th>{{ $t('content_by_' . $c['group']) }}</th><th class="n">{{ $t('col_docs') }}</th><th class="n">{{ $t('kpi_views') }}</th><th class="n">{{ $t('kpi_visitors') }}</th><th class="n">{{ $t('col_entries') }}</th><th class="n">{{ $t('col_exits') }}</th><th class="n">{{ $t('kpi_bounce_rate') }}</th></tr></thead>
                <tbody>
                @forelse($c['rows'] as $row)
                    <tr>
                        <td class="p">{{ $groupLabel($row) }}@if($c['group'] === 'document') <span class="aa-muted">#{{ $row['key'] }}</span>@endif</td>
                        <td class="n">{{ $num($row['docs']) }}</td>
                        <td class="n">{{ $num($row['views']) }}</td>
                        <td class="n">{{ $num($row['visitors']) }}</td>
                        <td class="n">{{ $num($row['entries']) }}</td>
                        <td class="n">{{ $num($row['exits']) }}</td>
                        <td class="n">{{ $pct($row['bounces'], $row['entries']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="aa-muted">{{ $c['group'] === 'tv' && $c['tv'] === '' ? $t('content_tv_pick') : $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card" style="grid-column:1/-1" id="aa-tree">
            <h2>{{ $t('content_tree') }}</h2>
            <p class="aa-row">
                <a href="{{ $groupLink(['parent' => null]) }}#aa-tree">{{ $t('content_root') }}</a>
                @foreach($c['tree']['trail'] as $crumb)
                    <span>›</span><a href="{{ $groupLink(['parent' => $crumb['id']]) }}#aa-tree">{{ $crumb['title'] }}</a>
                @endforeach
            </p>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">{{ $t('content_own') }}</th><th class="n">{{ $t('content_subtree') }}</th><th class="n">{{ $t('kpi_visitors') }}</th><th class="n">{{ $t('col_entries') }}</th></tr></thead>
                <tbody>
                @if($c['tree']['parent'] > 0)
                    <tr><td class="p">{{ $c['tree']['title'] }} <span class="aa-muted">#{{ $c['tree']['parent'] }}</span></td><td class="n">{{ $num($c['tree']['own']['views']) }}</td><td class="n"></td><td class="n">{{ $num($c['tree']['own']['visitors']) }}</td><td class="n">{{ $num($c['tree']['own']['entries']) }}</td></tr>
                @endif
                @forelse($c['tree']['children'] as $child)
                    <tr>
                        <td class="p">
                            @if($child['isfolder'])<a href="{{ $groupLink(['parent' => $child['id']]) }}#aa-tree">{{ $child['title'] }}</a>@else{{ $child['title'] }}@endif
                            <span class="aa-muted">#{{ $child['id'] }}</span>
                        </td>
                        <td class="n">{{ $num($child['own']['views']) }}</td>
                        <td class="n">{{ $num($child['subtree']['views']) }}</td>
                        <td class="n">{{ $num($child['subtree']['visitors']) }}</td>
                        <td class="n">{{ $num($child['subtree']['entries']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="aa-muted">{{ $t('content_no_children') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>
@else
    <section class="aa-kpis">
        @foreach($kpiLabels as $name => $label)
            @php $kpi = $o['kpis'][$name]; @endphp
            <div class="aa-card aa-kpi">
                <div class="l">{{ $t($label) }}</div>
                <div class="v">{{ $fmt($name, $kpi['value']) }}</div>
                <div class="aa-muted">
                    @if($kpi['change'] === null)
                        {{ $t('change_none') }}
                    @else
                        @php $good = $name === 'bounce_rate' ? $kpi['change'] <= 0 : $kpi['change'] >= 0; @endphp
                        <span class="{{ $good ? 'aa-up' : 'aa-down' }}">{{ ($kpi['change'] > 0 ? '+' : '') . number_format($kpi['change'], 1) }}%</span>
                        {{ $t('change_was', ['value' => $fmt($name, $kpi['previous'])]) }}
                    @endif
                </div>
            </div>
        @endforeach
        <div class="aa-card aa-kpi">
            <div class="l">{{ $t('kpi_live') }}</div>
            <div class="v">{{ $num($o['live']['views']) }}</div>
            <div class="aa-muted">{{ $t('live_visitors', ['count' => $num($o['live']['visitors'])]) }}</div>
        </div>
    </section>

    <section class="aa-card">
        {!! $chart !!}
    </section>

    <div class="aa-tables">
        <section class="aa-card">
            <h2>{{ $t('top_pages') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">{{ $t('kpi_views') }}</th><th class="n">{{ $t('kpi_visitors') }}</th></tr></thead>
                <tbody>
                @forelse($o['pages'] as $row)
                    <tr><td class="p">{{ $pageName($row) }}</td><td class="n">{{ $num($row['views']) }}</td><td class="n">{{ $num($row['visitors']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card">
            <h2>{{ $t('top_sources') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_source') }}</th><th class="n">{{ $t('kpi_sessions') }}</th><th class="n">{{ $t('kpi_views') }}</th></tr></thead>
                <tbody>
                @forelse($o['sources'] as $row)
                    <tr><td class="p">{{ $sourceName($row) }}</td><td class="n">{{ $num($row['sessions']) }}</td><td class="n">{{ $num($row['views']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        @foreach(['devices' => ['top_devices', 'device'], 'browsers' => ['top_browsers', 'browser'], 'countries' => ['top_countries', 'country']] as $key => [$title, $column])
            <section class="aa-card">
                <h2>{{ $t($title) }}</h2>
                <table>
                    <thead><tr><th>{{ $t('col_' . $column) }}</th><th class="n">{{ $t('kpi_visitors') }}</th><th class="n">{{ $t('kpi_views') }}</th></tr></thead>
                    <tbody>
                    @forelse($o[$key] as $row)
                        <tr><td>{{ $row[$column] !== '' ? $row[$column] : $t('unknown') }}</td><td class="n">{{ $num($row['visitors']) }}</td><td class="n">{{ $num($row['views']) }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>
        @endforeach
        <section class="aa-card">
            <h2>{{ $t('top_channels') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_channel') }}</th><th class="n" title="{{ $t('first_touch_hint') }}">{{ $t('col_first_touch') }}</th><th class="n" title="{{ $t('last_touch_hint') }}">{{ $t('col_last_touch') }}</th><th class="n">{{ $t('kpi_views') }}</th></tr></thead>
                <tbody>
                @forelse($o['channels'] as $row)
                    <tr><td>{{ $channelName($row['channel']) }}</td><td class="n">{{ $num($row['sessions']) }}</td><td class="n">{{ $num($row['last_sessions']) }}</td><td class="n">{{ $num($row['views']) }}</td></tr>
                @empty
                    <tr><td colspan="4" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card">
            <h2>{{ $t('top_campaigns') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_campaign') }}</th><th class="n">{{ $t('col_first_touch') }}</th><th class="n">{{ $t('col_last_touch') }}</th></tr></thead>
                <tbody>
                @forelse($o['campaigns'] as $row)
                    <tr><td class="p">{{ implode(' / ', array_map(static fn ($v) => $v !== '' ? $v : '–', [$row['utm_source'], $row['utm_medium'], $row['utm_campaign']])) }}</td><td class="n">{{ $num($row['sessions']) }}</td><td class="n">{{ $num($row['last_sessions']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card">
            <h2>{{ $t('top_entries') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">{{ $t('col_entries') }}</th><th class="n">{{ $t('kpi_bounce_rate') }}</th></tr></thead>
                <tbody>
                @forelse($o['entries'] as $row)
                    <tr><td class="p">{{ $pageName($row) }}</td><td class="n">{{ $num($row['entries']) }}</td><td class="n">{{ $pct($row['bounces'], $row['entries']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card">
            <h2>{{ $t('top_exits') }}</h2>
            <table>
                <thead><tr><th>{{ $t('col_page') }}</th><th class="n">{{ $t('col_exits') }}</th><th class="n">{{ $t('col_exit_rate') }}</th></tr></thead>
                <tbody>
                @forelse($o['exits'] as $row)
                    <tr><td class="p">{{ $pageName($row) }}</td><td class="n">{{ $num($row['exits']) }}</td><td class="n">{{ $pct($row['exits'], $row['views']) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section class="aa-card">
            <h2>{{ $t('scroll_depth') }}</h2>
            <table>
                <tbody>
                @foreach($o['scroll']['bands'] as $band => $count)
                    <tr><td>{{ $t('scroll_band_' . $band) }}</td><td class="n">{{ $num($count) }}</td><td class="n">{{ $pct($count, $o['scroll']['views']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
        <section class="aa-card" id="aa-annotations">
            <h2>{{ $t('annotations') }}</h2>
            <table>
                <tbody>
                @forelse($o['annotations'] as $note)
                    <tr>
                        <td style="white-space:nowrap">{{ $note['day'] }}</td>
                        <td class="p">{{ $note['text'] }}</td>
                        <td class="n">
                            @if($canManage && $note['kind'] === 'note')
                                <form class="aa-inline" method="post" action="{{ $baseUrl }}/annotations/{{ $note['id'] }}/delete">
                                    <input type="hidden" name="_token" value="{{ $csrfToken }}">
                                    @foreach($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                                    <button type="submit" title="{{ $t('annotation_delete') }}">×</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="aa-muted">{{ $t('annotations_none') }}</td></tr>
                @endforelse
                </tbody>
            </table>
            @if($canManage)
                <form class="aa-row" method="post" action="{{ $baseUrl }}/annotations" style="margin-top:.5rem">
                    <input type="hidden" name="_token" value="{{ $csrfToken }}">
                    @foreach($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <input type="date" name="day" value="{{ $o['period']['to'] }}" required aria-label="{{ $t('annotation_day') }}">
                    <input type="text" name="text" maxlength="255" required placeholder="{{ $t('annotation_placeholder') }}" style="flex:1;min-width:10rem">
                    <button type="submit">{{ $t('annotation_add') }}</button>
                </form>
            @endif
        </section>
    </div>
@endif
@endif
</div>
</div>
</body>
</html>
