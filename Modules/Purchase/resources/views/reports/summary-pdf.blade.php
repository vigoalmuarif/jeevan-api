<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title ?? 'Laporan Rekap Pembelian' }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #0f172a; line-height: 1.4; margin: 0; }
        .header { border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px; }
        .header-table { width: 100%; border-collapse: collapse; }
        .merchant-name { font-size: 13pt; font-weight: bold; }
        .report-title { font-size: 11pt; font-weight: bold; color: #1e293b; margin-top: 2px; }
        .meta { font-size: 8pt; color: #475569; text-align: right; }
        .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 14px -6px; }
        .kpi-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 4px; padding: 8px 10px; vertical-align: top; }
        .kpi-label { font-size: 7.5pt; color: #64748b; text-transform: uppercase; }
        .kpi-value { font-size: 11pt; font-weight: bold; margin-top: 3px; }
        .kpi-sub { font-size: 7.5pt; color: #64748b; margin-top: 2px; }
        .section-title { font-size: 9.5pt; font-weight: bold; margin: 14px 0 6px 0; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
        table.data { width: 100%; border-collapse: collapse; font-size: 8pt; margin-bottom: 12px; }
        table.data th { background: #0f172a; color: #fff; text-align: left; padding: 6px; border: 1px solid #0f172a; }
        table.data td { padding: 5px 6px; border: 1px solid #e2e8f0; }
        table.data tr:nth-child(even) td { background: #f8fafc; }
        table.data tr.total-row td { background: #e2e8f0; font-weight: bold; }
        .num { text-align: right; white-space: nowrap; }
        .center { text-align: center; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    <div class="merchant-name">{{ $report['merchant_name'] ?? 'Merchant' }}</div>
                    <div class="report-title">{{ $title }}</div>
                </td>
                <td class="meta">
                    <div><strong>Periode:</strong> {{ $report['period']['date_from'] }} s/d {{ $report['period']['date_to'] }}</div>
                    <div><strong>Cabang:</strong> {{ $report['filters']['branch_name'] }}</div>
                    <div><strong>Dicetak:</strong> {{ $printedAt }} ({{ $report['period']['timezone'] }})</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Pembelian Bersih</div>
                <div class="kpi-value">{{ $fmtIdr($s['net_purchase']) }}</div>
                <div class="kpi-sub">Kotor: {{ $fmtIdr($s['gross_purchase']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Retur Pembelian</div>
                <div class="kpi-value">{{ $fmtIdr($s['return_total']) }}</div>
                <div class="kpi-sub">{{ $s['invoice_count'] }} faktur &bull; {{ $s['supplier_count'] }} supplier</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Sudah Dibayar</div>
                <div class="kpi-value">{{ $fmtIdr($s['paid_total']) }}</div>
                <div class="kpi-sub">Pajak Masukan: {{ $fmtIdr($s['tax_total']) }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Sisa Hutang Periode</div>
                <div class="kpi-value">{{ $fmtIdr($s['outstanding_balance']) }}</div>
                <div class="kpi-sub">Belum terbayar dari faktur periode ini</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Rekap Pembelian per Supplier</div>
    <table class="data">
        <thead>
            <tr>
                <th>Supplier</th>
                <th class="num">Faktur</th>
                <th class="num">Kotor</th>
                <th class="num">Retur</th>
                <th class="num">Bersih</th>
                <th class="num">Dibayar</th>
                <th class="num">Sisa Hutang</th>
                <th class="num">Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['by_supplier'] ?? [] as $row)
                <tr>
                    <td>{{ $row['supplier_name'] }}</td>
                    <td class="num">{{ $row['invoice_count'] }}</td>
                    <td class="num">{{ $fmtIdr($row['gross_purchase']) }}</td>
                    <td class="num">{{ $fmtIdr($row['return_total']) }}</td>
                    <td class="num">{{ $fmtIdr($row['net_purchase']) }}</td>
                    <td class="num">{{ $fmtIdr($row['paid_total']) }}</td>
                    <td class="num">{{ $fmtIdr($row['outstanding_balance']) }}</td>
                    <td class="num">{{ number_format((float) $row['share_pct'], 1, ',', '.') }}%</td>
                </tr>
            @empty
                <tr><td colspan="8" class="center muted">Tidak ada faktur pembelian pada periode ini.</td></tr>
            @endforelse
            <tr class="total-row">
                <td>TOTAL</td>
                <td class="num">{{ $s['invoice_count'] }}</td>
                <td class="num">{{ $fmtIdr($s['gross_purchase']) }}</td>
                <td class="num">{{ $fmtIdr($s['return_total']) }}</td>
                <td class="num">{{ $fmtIdr($s['net_purchase']) }}</td>
                <td class="num">{{ $fmtIdr($s['paid_total']) }}</td>
                <td class="num">{{ $fmtIdr($s['outstanding_balance']) }}</td>
                <td class="num">100,0%</td>
            </tr>
        </tbody>
    </table>

    <div class="section-title">Rekap Pembelian per Produk (Top 30)</div>
    <table class="data">
        <thead>
            <tr>
                <th>Produk</th>
                <th class="num">Qty</th>
                <th class="num">Harga Rata-rata</th>
                <th class="num">Min – Max Harga</th>
                <th class="num">Total Pembelian</th>
                <th class="num">Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse(array_slice($report['by_product'] ?? [], 0, 30) as $p)
                <tr>
                    <td>{{ $p['product_name'] }} @if($p['sku']) <span class="muted">({{ $p['sku'] }})</span> @endif</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $p['qty_purchased'], 2, ',', '.'), '0'), ',') }}</td>
                    <td class="num">{{ $fmtIdr($p['avg_unit_price']) }}</td>
                    <td class="num">{{ $fmtIdr($p['min_unit_price']) }} – {{ $fmtIdr($p['max_unit_price']) }}</td>
                    <td class="num">{{ $fmtIdr($p['total_amount']) }}</td>
                    <td class="num">{{ number_format((float) $p['share_pct'], 1, ',', '.') }}%</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center muted">Tidak ada item pembelian pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
