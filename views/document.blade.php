{{--
    The "Analytics" tab of the document form (OnDocFormRender). Echoed by the core inside the
    document's <form name="mutate">: no form, no named input. View data: $t, $tabId, $s (DocumentStats::build()).
--}}
@php
    $num = static fn ($value): string => number_format((float) $value, 0, '.', ' ');
    $pct = static fn ($part, $whole): string => $whole > 0 ? number_format(100 * $part / $whole, 0) . '%' : '–';
@endphp
<div class="tab-page" id="{{ $tabId }}">
    <h2 class="tab">{{ $t('doc_tab') }}</h2>
    <script>if (typeof tpSettings !== 'undefined') { tpSettings.addTabPage(document.getElementById(@json($tabId))); }</script>
    <style>
        #{{ $tabId }} .aa-doc{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem;padding:.5rem 0}
        #{{ $tabId }} .aa-doc table{width:100%;border-collapse:collapse}
        #{{ $tabId }} .aa-doc td,#{{ $tabId }} .aa-doc th{padding:.25rem .35rem;border-bottom:1px solid rgba(127,127,127,.25);text-align:left;vertical-align:top}
        #{{ $tabId }} .aa-doc .n{text-align:right;white-space:nowrap}
        #{{ $tabId }} .aa-doc .p{word-break:break-all}
        #{{ $tabId }} .aa-doc h3{font-size:1rem;margin:0 0 .4rem}
        #{{ $tabId }} .aa-muted{opacity:.7;font-size:.85em}
    </style>
    <div class="aa-doc">
        <section>
            <h3>{{ $t('doc_views') }}</h3>
            <table>
                <thead><tr><th></th><th class="n">{{ $t('kpi_views') }}</th><th class="n">{{ $t('kpi_visitors') }}</th></tr></thead>
                <tbody>
                @foreach($s['views'] as $days => $row)
                    <tr><td>{{ $t('doc_last_days', ['days' => $days]) }}</td><td class="n">{{ $num($row['views']) }}</td><td class="n">{{ $num($row['visitors']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
        <section>
            <h3>{{ $t('doc_engagement') }}</h3>
            <table>
                <tbody>
                <tr><td>{{ $t('kpi_engagement') }}</td><td class="n">{{ intdiv($s['engagement']['engaged_s'], 60) }}m {{ str_pad((string) ($s['engagement']['engaged_s'] % 60), 2, '0', STR_PAD_LEFT) }}s</td></tr>
                <tr><td>{{ $t('col_entries') }}</td><td class="n">{{ $num($s['engagement']['entries']) }}</td></tr>
                <tr><td>{{ $t('kpi_bounce_rate') }}</td><td class="n">{{ number_format($s['engagement']['bounce_rate'], 1) }}%</td></tr>
                <tr><td>{{ $t('col_exits') }}</td><td class="n">{{ $num($s['engagement']['exits']) }} ({{ number_format($s['engagement']['exit_rate'], 1) }}%)</td></tr>
                </tbody>
            </table>
            <p class="aa-muted">{{ $t('doc_detail_window', ['days' => \Elcreator\aAnalytics\Reports\DocumentStats::DETAIL_DAYS]) }}</p>
        </section>
        <section>
            <h3>{{ $t('scroll_depth') }}</h3>
            <table>
                <tbody>
                @foreach($s['scroll']['bands'] as $band => $count)
                    <tr><td>{{ $t('scroll_band_' . $band) }}</td><td class="n">{{ $num($count) }}</td><td class="n">{{ $pct($count, $s['scroll']['views']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
        <section>
            <h3>{{ $t('top_sources') }}</h3>
            <table>
                <tbody>
                @forelse($s['sources'] as $row)
                    <tr><td class="p">{{ \Elcreator\aAnalytics\Collect\Channel::label($row['channel']) }}{{ $row['ref_host'] !== '' ? ' · ' . $row['ref_host'] : '' }}</td><td class="n">{{ $num($row['views']) }}</td></tr>
                @empty
                    <tr><td class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section>
            <h3>{{ $t('top_events') }}</h3>
            <table>
                <tbody>
                @forelse($s['events'] as $row)
                    <tr><td class="p">{{ $row['name'] }}</td><td class="n">{{ $num($row['count']) }}</td></tr>
                @empty
                    <tr><td class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section>
            <h3>{{ $t('doc_vitals') }}</h3>
            <table>
                <tbody>
                @forelse($s['vitals'] as $metric => $p75)
                    <tr><td>{{ $metric }}</td><td class="n">{{ $metric === 'CLS' ? number_format($p75, 3) : $num($p75) . ' ms' }}</td></tr>
                @empty
                    <tr><td class="aa-muted">{{ $t('no_data') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
        <section>
            <h3>{{ $t('doc_not_found') }}</h3>
            <table>
                <tbody>
                @forelse($s['not_found']['hits'] as $row)
                    <tr><td class="p">{{ $row['path'] }}</td><td class="n">{{ $num($row['hits']) }}</td><td class="n aa-muted">{{ $row['last'] }}</td></tr>
                @empty
                    <tr><td class="aa-muted">{{ $s['not_found']['paths'] === [] ? $t('doc_no_old_paths') : $t('doc_no_not_found') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
