@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total Shift</div>
                <div class="kpi-value">{{ number_format((int) $s['total_shifts'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Tutup: {{ $s['closed_shifts'] }} &bull; Aktif: {{ $s['open_shifts'] }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Total Omzet Shift</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_sales']) }}</div>
                <div class="kpi-sub">Sesuai transaksi di dalam shift</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Akumulasi Selisih Kas</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_variance']) }}</div>
                <div class="kpi-sub">Kurang: {{ $s['short_shifts_count'] }} &bull; Lebih: {{ $s['over_shifts_count'] }} &bull; Pas: {{ $s['balanced_shifts_count'] }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Total Kekurangan (Short)</div>
                <div class="kpi-value">{{ $fmtIdr($s['total_short_amount']) }}</div>
                <div class="kpi-sub">Total Lebih (Over): {{ $fmtIdr($s['total_over_amount']) }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Performa &amp; Selisih per Kasir</div>
    <table class="data">
        <thead>
            <tr>
                <th>Kasir</th>
                <th class="num">Shift</th>
                <th class="num">Trx</th>
                <th class="num">Void</th>
                <th class="num">Total Omzet</th>
                <th class="num">Akumulasi Selisih</th>
                <th class="num">Short / Over</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['by_cashier'] ?? [] as $c)
                <tr>
                    <td>{{ $c['cashier_name'] }}</td>
                    <td class="num">{{ $c['shift_count'] }}</td>
                    <td class="num">{{ number_format((int) $c['tx_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $c['voided_count'] }}</td>
                    <td class="num">{{ $fmtIdr($c['total_sales']) }}</td>
                    <td class="num">{{ $fmtIdr($c['net_variance']) }}</td>
                    <td class="num">{{ $c['short_count'] }} / {{ $c['over_count'] }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="center muted">Tidak ada shift pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Rincian Shift Kasir</div>
    <table class="data">
        <thead>
            <tr>
                <th>Cabang</th>
                <th>Kasir</th>
                <th>Buka – Tutup</th>
                <th class="num">Trx</th>
                <th class="num">Omzet</th>
                <th class="num">Ekspektasi</th>
                <th class="num">Aktual</th>
                <th class="num">Selisih</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['shifts'] ?? [] as $row)
                <tr>
                    <td>{{ $row['branch_name'] }}</td>
                    <td>{{ $row['cashier_name'] }}</td>
                    <td>{{ $row['opened_at'] }} – {{ $row['closed_at'] ?? 'Aktif' }}</td>
                    <td class="num">{{ $row['tx_count'] }}</td>
                    <td class="num">{{ $fmtIdr($row['total_sales']) }}</td>
                    <td class="num">{{ $row['expected_cash'] !== null ? $fmtIdr($row['expected_cash']) : '—' }}</td>
                    <td class="num">{{ $row['actual_cash'] !== null ? $fmtIdr($row['actual_cash']) : '—' }}</td>
                    <td class="num">{{ $row['variance'] !== null ? $fmtIdr($row['variance']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="center muted">Tidak ada data shift.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
