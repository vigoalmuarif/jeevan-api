@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $canProfit = ! empty($report['can_view_profit']);
        $me = $report['menu_engineering'];
        $ph = $report['peak_hours'];
        $tt = $report['table_turnover'];
        $kds = $report['kds_sla'];
        $hourly = $ph['by_hour'] ?? [];
        $maxHrTx = max(1, ...array_map(static fn ($h): int => (int) $h['tx_count'], $hourly ?: [['tx_count' => 1]]));
    @endphp

    <table class="kpi-table">
        <tr>
            @if($canProfit && ! empty($me['quadrant_counts']))
                <td class="kpi-card">
                    <div class="kpi-label">Menu Stars / Puzzles</div>
                    <div class="kpi-value">{{ $me['quadrant_counts']['star'] }} / {{ $me['quadrant_counts']['puzzle'] }}</div>
                    <div class="kpi-sub">Plowhorses: {{ $me['quadrant_counts']['plowhorse'] }} &bull; Dogs: {{ $me['quadrant_counts']['dog'] }}</div>
                </td>
            @endif
            <td class="kpi-card">
                <div class="kpi-label">Jam Tersibuk (Peak Hour)</div>
                <div class="kpi-value">{{ $ph['peak_hour']['label'] ?? '—' }}</div>
                <div class="kpi-sub">{{ $ph['peak_day']['day_name'] ?? '—' }} ({{ $ph['peak_hour']['tx_count'] ?? 0 }} trx)</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Rata-rata Turnover Meja</div>
                <div class="kpi-value">{{ number_format((float) $tt['avg_turnover_minutes'], 1, ',', '.') }} menit</div>
                <div class="kpi-sub">{{ $tt['dine_in_tx_count'] }} dine-in &bull; Avg: {{ $fmtIdr($tt['avg_check']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">SLA Dapur (KDS &le; {{ $kds['sla_target_minutes'] }}m)</div>
                <div class="kpi-value">{{ number_format((float) $kds['on_time_rate_pct'], 1, ',', '.') }}%</div>
                <div class="kpi-sub">Avg Prep: {{ number_format((float) $kds['avg_prep_minutes'], 1, ',', '.') }}m ({{ $kds['total_tickets'] }} tiket)</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Grafik Distribusi Transaksi per Jam (Peak Hours)</div>
    <div class="chart-box">
        <svg width="100%" height="125" viewBox="0 0 720 125" xmlns="http://www.w3.org/2000/svg">
            <line x1="0" y1="104" x2="720" y2="104" stroke="#cbd5e1" stroke-width="1" />
            @foreach($hourly as $idx => $h)
                @php
                    $barH = round(((int) $h['tx_count'] / $maxHrTx) * 90, 1);
                    $x = ($idx * 30) + 5;
                    $y = 104 - $barH;
                @endphp
                <rect x="{{ $x }}" y="{{ $y }}" width="20" height="{{ $barH }}" rx="2" fill="#2563eb" />
                @if($idx % 2 === 0)
                    <text x="{{ $x + 10 }}" y="118" font-size="7" fill="#64748b" text-anchor="middle">{{ sprintf('%02d', $h['hour']) }}</text>
                @endif
            @endforeach
        </svg>
    </div>

    <div class="section-title">Matriks Menu Engineering (Top 30)</div>
    <table class="data">
        <thead>
            <tr>
                <th>Menu</th>
                <th>Kategori</th>
                <th class="num">Qty</th>
                <th class="num">Mix</th>
                <th class="num">Penjualan Bersih</th>
                @if($canProfit)
                    <th class="num">CM / Unit</th>
                    <th class="num">Total CM</th>
                    <th class="num">Margin</th>
                    <th>Kuadran</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse(array_slice($me['items'] ?? [], 0, 30) as $item)
                <tr>
                    <td>{{ $item['product_name'] }}</td>
                    <td>{{ $item['category_name'] }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $item['qty_sold'], 2, ',', '.'), '0'), ',') }}</td>
                    <td class="num">{{ number_format((float) $item['mix_pct'], 1, ',', '.') }}%</td>
                    <td class="num">{{ $fmtIdr($item['net_sales']) }}</td>
                    @if($canProfit)
                        <td class="num">{{ $fmtIdr($item['unit_cm']) }}</td>
                        <td class="num">{{ $fmtIdr($item['cm_total']) }}</td>
                        <td class="num">{{ number_format((float) ($item['margin_pct'] ?? 0), 1, ',', '.') }}%</td>
                        <td><strong>{{ $item['quadrant_label'] ?? '—' }}</strong></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canProfit ? 9 : 5 }}" class="center muted">Tidak ada data penjualan menu pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
