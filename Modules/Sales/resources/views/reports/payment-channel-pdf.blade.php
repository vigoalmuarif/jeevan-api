@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
        $methods = $report['payment_methods'] ?? [];
        $channels = $report['channels'] ?? [];
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total Bruto Diterima</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_received']) }}</div>
                <div class="kpi-sub">{{ number_format((int) $s['total_payments'], 0, ',', '.') }} pembayaran</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Total Biaya MDR / Fee</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_mdr_fee']) }}</div>
                <div class="kpi-sub">Potongan payment gateway / EDC</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Net Settlement</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_net_settlement']) }}</div>
                <div class="kpi-sub">Estimasi dana masuk kas/bank</div>
            </td>
        </tr>
    </table>

    @if(count($methods) > 0)
        <div class="section-title">Proporsi Metode Pembayaran</div>
        <div class="chart-box">
            <table style="width:100%; border-collapse:collapse; font-size:8pt;">
                @foreach($methods as $m)
                    <tr>
                        <td style="width:28%; padding:3px 6px 3px 0;">{{ $m['label'] }}</td>
                        <td style="width:48%; padding:3px 6px;">
                            <div class="bar-track">
                                <div class="bar-fill" style="width:{{ max(2, min(100, (float) $m['share_pct'])) }}%;"></div>
                            </div>
                        </td>
                        <td style="width:24%; text-align:right; padding:3px 0;">{{ $fmtIdr($m['gross_amount']) }} ({{ $m['share_pct'] }}%)</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <div class="section-title">Rekonsiliasi Metode Pembayaran &amp; MDR</div>
    <table class="data">
        <thead>
            <tr>
                <th>Metode Pembayaran</th>
                <th class="num">Jml Bayar</th>
                <th class="num">Bruto Diterima</th>
                <th class="num">Biaya MDR</th>
                <th class="num">Net Settlement</th>
                <th class="num">Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($methods as $m)
                <tr>
                    <td>{{ $m['label'] }}</td>
                    <td class="num">{{ number_format((int) $m['payment_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($m['gross_amount']) }}</td>
                    <td class="num">{{ $fmtIdr($m['mdr_fee_amount']) }}</td>
                    <td class="num">{{ $fmtIdr($m['net_settlement']) }}</td>
                    <td class="num">{{ number_format((float) $m['share_pct'], 1, ',', '.') }}%</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center muted">Tidak ada pembayaran pada periode ini.</td></tr>
            @endforelse
            <tr class="total-row">
                <td>TOTAL</td>
                <td class="num">{{ number_format((int) $s['total_payments'], 0, ',', '.') }}</td>
                <td class="num">{{ $fmtIdr($s['total_received']) }}</td>
                <td class="num">{{ $fmtIdr($s['total_mdr_fee']) }}</td>
                <td class="num">{{ $fmtIdr($s['total_net_settlement']) }}</td>
                <td class="num">100,0%</td>
            </tr>
        </tbody>
    </table>

    <div class="section-title">Distribusi Channel &amp; Tipe Pesanan</div>
    @if(count($channels) > 0)
        <div class="chart-box">
            <table style="width:100%; border-collapse:collapse; font-size:8pt;">
                @foreach($channels as $c)
                    <tr>
                        <td style="width:32%; padding:3px 6px 3px 0;">{{ $c['label'] }}</td>
                        <td style="width:44%; padding:3px 6px;">
                            <div class="bar-track">
                                <div class="bar-fill bar-fill-emerald" style="width:{{ max(2, min(100, (float) $c['share_pct'])) }}%;"></div>
                            </div>
                        </td>
                        <td style="width:24%; text-align:right; padding:3px 0;">{{ $fmtIdr($c['gross_sales']) }} ({{ $c['share_pct'] }}%)</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <table class="data">
        <thead>
            <tr>
                <th>Tipe Pesanan</th>
                <th>Channel / Price List</th>
                <th class="num">Trx</th>
                <th class="num">Penjualan Kotor</th>
                <th class="num">Rata-rata Nota</th>
                <th class="num">Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($channels as $c)
                <tr>
                    <td>{{ $c['order_type_label'] }}</td>
                    <td>{{ $c['sales_channel'] }}</td>
                    <td class="num">{{ number_format((int) $c['tx_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($c['gross_sales']) }}</td>
                    <td class="num">{{ $fmtIdr($c['average_order_value']) }}</td>
                    <td class="num">{{ number_format((float) $c['share_pct'], 1, ',', '.') }}%</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center muted">Tidak ada transaksi pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
