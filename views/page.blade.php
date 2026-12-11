{{--
    The aAnalytics manager page. Rendered into the manager's main frame by a routing module, so it
    owns the whole document. Server-rendered and script-free: it works on a 3.5 manager without
    evo-ui; with evo-ui (3.6+) it takes evo-ui's assets and theme classes.

    View data: $t (translator closure), $baseUrl, $csrfToken, $o (Overview::build(), null on the doctor tab or
    without tables), $sites,
    $presets, $canManage, $tab, $checks (?list), $notice (?array), $chart (SVG markup), $evoTheme (?array).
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
    $sourceName = static function (array $row) use ($t): string {
        $channel = $row['channel'] !== '' ? $row['channel'] : $t('source_direct');

        return $row['ref_host'] !== '' ? $channel . ' · ' . $row['ref_host'] : $channel;
    };
@endphp
<!DOCTYPE html>
@if($evoTheme)
<html lang="en" class="evo-ui-page {{ $evoTheme['classes'] }}" data-theme="{{ $evoTheme['theme'] }}" data-theme-mode="{{ $evoTheme['mode'] }}">
@else
<html lang="en">
@endif
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('module_name') }}</title>
    @if($evoTheme)
        <meta name="color-scheme" content="{{ $evoTheme['mode'] === 'dark' ? 'dark light' : 'light dark' }}">
        @include('evo::partials.assets')
    @endif
    <style>
        .aa{--aa-fg:#1f2937;--aa-muted:#6b7280;--aa-bg:#fff;--aa-card:#f8fafc;--aa-line:#e5e7eb;--aa-accent:#2563eb;--aa-accent2:#16a34a;--aa-up:#15803d;--aa-down:#b91c1c;--aa-warn:#b45309;
            font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--aa-fg);background:var(--aa-bg);padding:1rem 1.25rem;min-height:100vh;box-sizing:border-box}
        @media (prefers-color-scheme: dark){.aa:not(.aa-light){--aa-fg:#e5e7eb;--aa-muted:#9ca3af;--aa-bg:#111827;--aa-card:#1f2937;--aa-line:#374151;--aa-accent:#60a5fa;--aa-accent2:#4ade80;--aa-up:#4ade80;--aa-down:#f87171;--aa-warn:#fbbf24}}
        .evo-ui .aa{--aa-fg:var(--evo-ui-fg,#1f2937);--aa-bg:var(--evo-ui-bg,#fff)}
        .aa *{box-sizing:border-box}
        .aa a{color:var(--aa-accent)}
        .aa h1{font-size:1.35rem;margin:0}
        .aa h2{font-size:1rem;margin:0 0 .5rem}
        .aa-head{display:flex;flex-wrap:wrap;gap:.75rem 1.5rem;align-items:center;margin-bottom:1rem}
        .aa-tabs{display:flex;gap:.25rem}
        .aa-tabs a,.aa-presets a{padding:.3rem .65rem;border-radius:.35rem;text-decoration:none;border:1px solid var(--aa-line)}
        .aa-tabs a.on,.aa-presets a.on{background:var(--aa-accent);color:#fff;border-color:var(--aa-accent)}
        .aa-bar{display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center;margin-bottom:1rem}
        .aa-presets{display:flex;gap:.25rem}
        .aa input,.aa select,.aa button{font:inherit;color:inherit;background:var(--aa-bg);border:1px solid var(--aa-line);border-radius:.35rem;padding:.25rem .5rem}
        .aa button{cursor:pointer}
        .aa-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem;margin-bottom:1rem}
        .aa-card{background:var(--aa-card);border:1px solid var(--aa-line);border-radius:.5rem;padding:.75rem 1rem}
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
        .aa-row{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center}
    </style>
</head>
@if($evoTheme)
<body class="evo-ui-page {{ $evoTheme['classes'] }}" data-theme="{{ $evoTheme['theme'] }}" data-theme-mode="{{ $evoTheme['mode'] }}">
<div class="evo-ui {{ $evoTheme['classes'] }}" data-evo-ui-root data-theme="{{ $evoTheme['theme'] }}" data-theme-mode="{{ $evoTheme['mode'] }}">
@else
<body style="margin:0">
<div>
@endif
<div class="aa{{ $evoTheme && $evoTheme['mode'] !== 'dark' ? ' aa-light' : '' }}" id="aa">
    <header class="aa-head">
        <h1>{{ $t('module_name') }}</h1>
        <nav class="aa-tabs">
            <a href="{{ $link([]) }}" class="{{ $tab === 'overview' ? 'on' : '' }}">{{ $t('tab_overview') }}</a>
            @if($canManage)
                <a href="{{ $link(['tab' => 'doctor']) }}" class="{{ $tab === 'doctor' ? 'on' : '' }}">{{ $t('tab_doctor') }}</a>
            @endif
        </nav>
    </header>

    @if($notice)
        <div class="aa-notice {{ $notice['kind'] }}" role="status">{{ $notice['text'] }}</div>
    @endif

@if($tab === 'doctor')
    <section class="aa-card">
        <h2>{{ $t('doctor_title') }}</h2>
        <table>
            <tbody>
            @foreach($checks as $check)
                <tr>
                    <td style="width:5rem"><span class="aa-status {{ $check['status'] }}">{{ $t('status_' . $check['status']) }}</span></td>
                    <td style="width:9rem">{{ $t('check_' . $check['id']) }}</td>
                    <td>{{ $check['message'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="aa-muted">{{ $t('doctor_cli_hint') }}</p>
    </section>
@elseif($o === null)
    <p class="aa-muted">{{ $t('not_set_up') }}</p>
@else
    <form class="aa-bar" method="get" action="{{ $baseUrl }}/">
        <div class="aa-presets">
            @foreach($presets as $preset)
                <a href="{{ $baseUrl }}/?{{ http_build_query(array_filter(['period' => $preset, 'site' => count($sites) > 1 ? $o['site'] : null])) }}" class="{{ $o['period']['preset'] === $preset ? 'on' : '' }}">{{ $t('period_' . $preset) }}</a>
            @endforeach
        </div>
        <span class="aa-row">
            <input type="hidden" name="period" value="custom">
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
                    <tr><td class="p">{{ $row['path'] !== '' ? $row['path'] : '#' . $row['doc_id'] }}</td><td class="n">{{ $num($row['views']) }}</td><td class="n">{{ $num($row['visitors']) }}</td></tr>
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
</div>
</div>
</body>
</html>
