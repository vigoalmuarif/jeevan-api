@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
        $canProfit = ! empty($report['can_view_profit']);
        $series = $report['series'] ?? [];
        $maxNet = 1.0;
        foreach ($series as $pt) {
            if ((float) $pt['net_sales'] > $maxNet) {
                $maxNet = (float) $pt['net_sales'];
            }
        }
        $barCount = max(1, count($series));
        $svgWidth = 680;
        $svgHeight = 140;
        $chartTop = 12;
        $chartHeight = 104;
        $slotW = $svgWidth / $barCount;
        $barW = max(4, min(28, $slotW * 0.65));
        $labelEvery = $barCount > 14 ? (int) ceil($barCount / 10) : 1;
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Penjualan Bersih</div>
                <div class="kpi-value">{{ $fmtIdr($s['net_sales']) }}</div>
                <div class="kpi-sub">Kotor: {{ $fmtIdr($s['gross_sales']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Transaksi Selesai</div>
                <div class="kpi-value">{{ number_format((int) $s['transaction_count'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Rata-rata: {{ $fmtIdr($s['average_order_value']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Diskon &amp; Retur</div>
                <div class="kpi-value">{{ $fmtIdr($s['discount_total']) }}</div>
                <div class="kpi-sub">Retur: {{ $fmtIdr($s['returns_total']) }}</div>
            </td>
            @if($canProfit)
                <td class="kpi-card">
                    <div class="kpi-label">Est. Laba Kotor</div>
                    <div class="kpi-value">{{ $fmtIdr($s['gross_profit']) }}</div>
                    <div class="kpi-sub">Margin: {{ number_format((float) ($s['gross_margin_pct'] ?? 0), 1, ',', '.') }}%</div>
                </td>
            @else
                <td class="kpi-card">
                    <div class="kpi-label">Pajak Terkumpul</div>
                    <div class="kpi-value">{{ $fmtIdr($s['tax_total']) }}</div>
                    <div class="kpi-sub">Service Charge: {{ $fmtIdr($s['service_charge_total']) }}</div>
                </td>
            @endif
        </tr>
    </table>

    @if(count($series) > 0)
        <div class="section-title">Grafik Tren Penjualan Bersih</div>
        <div class="chart-box">
            <svg width="100%" height="{{ $svgHeight }}" viewBox="0 0 {{ $svgWidth }} {{ $svgHeight }}" xmlns="http://www.w3.org/2000/svg">
                <line x1="0" y1="{{ $chartTop + $chartHeight }}" x2="{{ $svgWidth }}" y2="{{ $chartTop + $chartHeight }}" stroke="#cbd5e1" stroke-width="1" />
                @foreach($series as $idx => $pt)
                    @php
                        $val = max(0.0, (float) $pt['net_sales']);
                        $h = ($val / $maxNet) * $chartHeight;
                        $x = ($idx * $slotW) + (($slotW - $barW) / 2);
                        $y = $chartTop + ($chartHeight - $h);
                    @endphp
                    <rect x="{{ round($x, 1) }}" y="{{ round($y, 1) }}" width="{{ round($barW, 1) }}" height="{{ round($h, 1) }}" rx="2" fill="#2563eb" />
                    @if($idx % $labelEvery === 0)
                        <text x="{{ round($x + ($barW / 2), 1) }}" y="{{ $svgHeight - 4 }}" font-size="7" fill="#64748b" text-anchor="middle">{{ $pt['label'] }}</text>
                    @endif
                @endforeach
            </svg>
        </div>
    @endif

    <div class="section-title">Rincian Penjualan per Periode</div>
    <table class="data">
        <thead>
            <tr>
                <th>Periode</th>
                <th class="num">Trx</th>
                <th class="num">Kotor</th>
                <th class="num">Diskon</th>
                <th class="num">Retur</th>
                <th class="num">Pajak</th>
                <th class="num">Bersih</th>
                @if($canProfit)
                    <th class="num">HPP</th>
                    <th class="num">Laba Kotor</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($series as $row)
                <tr>
                    <td>{{ $row['period'] }}</td>
                    <td class="num">{{ number_format((int) $row['tx_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($row['gross_sales']) }}</td>
                    <td class="num">{{ $fmtIdr($row['discount_total']) }}</td>
                    <td class="num">{{ $fmtIdr($row['returns_total']) }}</td>
                    <td class="num">{{ $fmtIdr($row['tax_total']) }}</td>
                    <td class="num">{{ $fmtIdr($row['net_sales']) }}</td>
                    @if($canProfit)
                        <td class="num">{{ $fmtIdr($row['total_cogs']) }}</td>
                        <td class="num">{{ $fmtIdr($row['gross_profit']) }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canProfit ? 9 : 7 }}" class="center muted">Tidak ada transaksi pada periode ini.</td></tr>
            @endforelse
            <tr class="total-row">
                <td>TOTAL</td>
                <td class="num">{{ number_format((int) $s['transaction_count'], 0, ',', '.') }}</td>
                <td class="num">{{ $fmtIdr($s['gross_sales']) }}</td>
                <td class="num">{{ $fmtIdr($s['discount_total']) }}</td>
                <td class="num">{{ $fmtIdr($s['returns_total']) }}</td>
                <td class="num">{{ $fmtIdr($s['tax_total']) }}</td>
                <td class="num">{{ $fmtIdr($s['net_sales']) }}</td>
                @if($canProfit)
                    <td class="num">{{ $fmtIdr($s['total_cogs']) }}</td>
                    <td class="num">{{ $fmtIdr($s['gross_profit']) }}</td>
                @endif
            </tr>
        </tbody>
    </table>

    @if(! empty($report['branch_breakdown']))
        <div class="section-title">Performa per Cabang</div>
        <table class="data">
            <thead>
                <tr>
                    <th>Cabang</th>
                    <th class="num">Trx</th>
                    <th class="num">Penjualan Bersih</th>
                    <th class="num">Rata-rata Nota</th>
                    @if($canProfit)
                        <th class="num">Laba Kotor</th>
                        <th class="num">Margin</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($report['branch_breakdown'] as $b)
                    <tr>
                        <td>{{ $b['branch_name'] }}</td>
                        <td class="num">{{ number_format((int) $b['tx_count'], 0, ',', '.') }}</td>
                        <td class="num">{{ $fmtIdr($b['net_sales']) }}</td>
                        <td class="num">{{ $fmtIdr($b['average_order_value']) }}</td>
                        @if($canProfit)
                            <td class="num">{{ $fmtIdr($b['gross_profit']) }}</td>
                            <td class="num">{{ number_format((float) ($b['gross_margin_pct'] ?? 0), 1, ',', '.') }}%</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
