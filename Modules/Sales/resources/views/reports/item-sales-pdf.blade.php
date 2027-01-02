@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
        $canProfit = ! empty($report['can_view_profit']);
        $topItems = $report['top_items'] ?? [];
        $maxTop = 1.0;
        foreach ($topItems as $item) {
            if ((float) $item['net_sales'] > $maxTop) {
                $maxTop = (float) $item['net_sales'];
            }
        }
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total Item / Grup</div>
                <div class="kpi-value">{{ number_format((int) $s['total_items_count'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Total Qty: {{ number_format((float) $s['total_qty_sold'], 0, ',', '.') }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Penjualan Bersih</div>
                <div class="kpi-value">{{ $fmtIdr($s['net_sales']) }}</div>
                <div class="kpi-sub">Diskon: {{ $fmtIdr($s['total_discount']) }}</div>
            </td>
            @if($canProfit)
                <td class="kpi-card">
                    <div class="kpi-label">Total HPP / COGS</div>
                    <div class="kpi-value">{{ $fmtIdr($s['total_cogs']) }}</div>
                    <div class="kpi-sub">Pra-pajak</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label">Est. Laba Kotor</div>
                    <div class="kpi-value">{{ $fmtIdr($s['gross_profit']) }}</div>
                    <div class="kpi-sub">Margin: {{ number_format((float) ($s['gross_margin_pct'] ?? 0), 1, ',', '.') }}%</div>
                </td>
            @endif
        </tr>
    </table>

    @if(count($topItems) > 0)
        <div class="section-title">Grafik Top {{ count($topItems) }} Penjualan Tertinggi</div>
        <div class="chart-box">
            <table style="width:100%; border-collapse:collapse; font-size:8pt;">
                @foreach($topItems as $item)
                    @php
                        $pct = max(2, min(100, round(((float) $item['net_sales'] / $maxTop) * 100, 1)));
                    @endphp
                    <tr>
                        <td style="width:28%; padding:3px 6px 3px 0;">{{ $item['label'] }}</td>
                        <td style="width:52%; padding:3px 6px;">
                            <div class="bar-track">
                                <div class="bar-fill" style="width:{{ $pct }}%;"></div>
                            </div>
                        </td>
                        <td style="width:20%; text-align:right; padding:3px 0;">{{ $fmtIdr($item['net_sales']) }} ({{ $item['revenue_share_pct'] }}%)</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <div class="section-title">Detail Penjualan</div>
    <table class="data">
        <thead>
            <tr>
                <th>Nama</th>
                <th>Kategori</th>
                <th class="num">Qty</th>
                <th class="num">Kotor</th>
                <th class="num">Total Diskon</th>
                <th class="num">Penjualan Bersih</th>
                <th class="num">Porsi</th>
                @if($canProfit)
                    <th class="num">HPP</th>
                    <th class="num">Laba Kotor</th>
                    <th class="num">Margin</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] ?? [] as $row)
                <tr>
                    <td>{{ $row['label'] }} @if(! empty($row['sku'])) <span class="muted">({{ $row['sku'] }})</span> @endif</td>
                    <td>{{ $row['category_name'] }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $row['qty_sold'], 2, ',', '.'), '0'), ',') }}</td>
                    <td class="num">{{ $fmtIdr($row['gross_sales']) }}</td>
                    <td class="num">{{ $fmtIdr($row['total_discount']) }}</td>
                    <td class="num">{{ $fmtIdr($row['net_sales']) }}</td>
                    <td class="num">{{ number_format((float) $row['revenue_share_pct'], 1, ',', '.') }}%</td>
                    @if($canProfit)
                        <td class="num">{{ $fmtIdr($row['total_cogs']) }}</td>
                        <td class="num">{{ $fmtIdr($row['gross_profit']) }}</td>
                        <td class="num">{{ number_format((float) ($row['gross_margin_pct'] ?? 0), 1, ',', '.') }}%</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canProfit ? 10 : 7 }}" class="center muted">Tidak ada data penjualan pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
