@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
        $bySource = $report['by_source'] ?? [];
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total Potongan</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_discount_amount']) }}</div>
                <div class="kpi-sub">{{ number_format((int) $s['total_usages'], 0, ',', '.') }} pemakaian ({{ $s['discount_to_sales_pct'] }}% omzet)</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Diskon Manual &amp; Preset</div>
                <div class="kpi-value">{{ $fmtIdr($s['manual_discount_amount']) }}</div>
                <div class="kpi-sub">Otorisasi PIN Supervisor: {{ $s['pin_authorized_count'] }} kali</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Promo Otomatis &amp; Voucher</div>
                <div class="kpi-value">{{ $fmtIdr($s['promo_voucher_amount']) }}</div>
                <div class="kpi-sub">{{ number_format((int) $s['affected_transactions'], 0, ',', '.') }} transaksi terdampak</div>
            </td>
        </tr>
    </table>

    @if(count($bySource) > 0)
        <div class="section-title">Proporsi Sumber Potongan</div>
        <div class="chart-box">
            <table style="width:100%; border-collapse:collapse; font-size:8pt;">
                @foreach($bySource as $src)
                    <tr>
                        <td style="width:26%; padding:3px 6px 3px 0;">{{ $src['label'] }}</td>
                        <td style="width:50%; padding:3px 6px;">
                            <div class="bar-track">
                                <div class="bar-fill" style="width:{{ max(2, min(100, (float) $src['share_pct'])) }}%;"></div>
                            </div>
                        </td>
                        <td style="width:24%; text-align:right; padding:3px 0;">{{ $fmtIdr($src['discount_amount']) }} ({{ $src['share_pct'] }}%)</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <div class="section-title">Ringkasan per Nama Diskon / Promo / Voucher</div>
    <table class="data">
        <thead>
            <tr>
                <th>Sumber</th>
                <th>Nama</th>
                <th>Kode</th>
                <th class="num">Pemakaian</th>
                <th class="num">Transaksi</th>
                <th class="num">Total Potongan</th>
                <th class="num">Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['by_name'] ?? [] as $row)
                <tr>
                    <td>{{ $row['source_label'] }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td>{{ $row['source_code'] ?: '—' }}</td>
                    <td class="num">{{ number_format((int) $row['usage_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ number_format((int) $row['tx_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($row['discount_amount']) }}</td>
                    <td class="num">{{ number_format((float) $row['share_pct'], 1, ',', '.') }}%</td>
                </tr>
            @empty
                <tr><td colspan="7" class="center muted">Tidak ada potongan diskon pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
