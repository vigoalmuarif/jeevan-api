@extends('sales::reports.layout')

@section('content')
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
    @endphp

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">DPP (Dasar Pajak)</div>
                <div class="kpi-value">{{ $fmtIdr($s['taxable_base']) }}</div>
                <div class="kpi-sub">Bebas Pajak: {{ $fmtIdr($s['non_taxable_sales']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Pajak Terkumpul</div>
                <div class="kpi-value">{{ $fmtIdr($s['tax_collected']) }}</div>
                <div class="kpi-sub">Koreksi Retur: -{{ $fmtIdr($s['return_tax_reversed']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Pajak Bersih (Disetor)</div>
                <div class="kpi-value">{{ $fmtIdr($s['net_tax_payable']) }}</div>
                <div class="kpi-sub">{{ number_format((int) $s['transaction_count'], 0, ',', '.') }} transaksi</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Service Charge</div>
                <div class="kpi-value">{{ $fmtIdr($s['service_charge_total']) }}</div>
                <div class="kpi-sub">Penjualan Inkl. Pajak: {{ $fmtIdr($s['gross_sales_incl_tax']) }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Rekap per Tarif Pajak</div>
    <table class="data">
        <thead>
            <tr>
                <th>Tarif Pajak</th>
                <th class="num">Baris Item</th>
                <th class="num">DPP / Dasar Pengenaan</th>
                <th class="num">Total Pajak</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['by_rate'] ?? [] as $r)
                <tr>
                    <td>{{ $r['label'] }}</td>
                    <td class="num">{{ number_format((int) $r['line_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($r['taxable_base']) }}</td>
                    <td class="num">{{ $fmtIdr($r['tax_amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="center muted">Tidak ada data tarif pajak pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Rincian Pajak Harian</div>
    <table class="data">
        <thead>
            <tr>
                <th>Tanggal</th>
                <th class="num">Trx</th>
                <th class="num">DPP</th>
                <th class="num">Pajak Terkumpul</th>
                <th class="num">Koreksi Retur</th>
                <th class="num">Pajak Bersih</th>
                <th class="num">Service Charge</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['daily'] ?? [] as $d)
                <tr>
                    <td>{{ $d['date'] }}</td>
                    <td class="num">{{ number_format((int) $d['tx_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ $fmtIdr($d['taxable_base']) }}</td>
                    <td class="num">{{ $fmtIdr($d['tax_collected']) }}</td>
                    <td class="num">{{ $fmtIdr($d['return_tax_reversed']) }}</td>
                    <td class="num">{{ $fmtIdr($d['net_tax_payable']) }}</td>
                    <td class="num">{{ $fmtIdr($d['service_charge_amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="center muted">Tidak ada transaksi pada periode ini.</td></tr>
            @endforelse
            <tr class="total-row">
                <td>TOTAL</td>
                <td class="num">{{ number_format((int) $s['transaction_count'], 0, ',', '.') }}</td>
                <td class="num">{{ $fmtIdr($s['taxable_base']) }}</td>
                <td class="num">{{ $fmtIdr($s['tax_collected']) }}</td>
                <td class="num">{{ $fmtIdr($s['return_tax_reversed']) }}</td>
                <td class="num">{{ $fmtIdr($s['net_tax_payable']) }}</td>
                <td class="num">{{ $fmtIdr($s['service_charge_total']) }}</td>
            </tr>
        </tbody>
    </table>
@endsection
