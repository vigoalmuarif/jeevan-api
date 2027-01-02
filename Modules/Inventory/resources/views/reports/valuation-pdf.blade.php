<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title ?? 'Laporan Valuasi Persediaan' }}</title>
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
        .num { text-align: right; white-space: nowrap; }
        .center { text-align: center; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $s = $report['summary'];
        $canVal = ! empty($report['can_view_value']);
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    <div class="merchant-name">{{ $report['merchant_name'] ?? 'Merchant' }}</div>
                    <div class="report-title">{{ $title }}</div>
                </td>
                <td class="meta">
                    <div><strong>Lokasi:</strong> {{ $report['filters']['warehouse_name'] }}</div>
                    <div><strong>Batas Stok Mati:</strong> {{ $report['filters']['dead_stock_days'] }} hari tanpa penjualan</div>
                    <div><strong>Dicetak:</strong> {{ $printedAt }} ({{ $report['period']['timezone'] }})</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="kpi-table">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total SKU Aktif</div>
                <div class="kpi-value">{{ number_format((int) $s['total_sku_count'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Total Qty: {{ number_format((float) $s['total_quantity'], 0, ',', '.') }}</div>
            </td>
            @if($canVal)
                <td class="kpi-card">
                    <div class="kpi-label">Total Nilai Persediaan</div>
                    <div class="kpi-value">{{ $fmtIdr($s['total_valuation']) }}</div>
                    <div class="kpi-sub">Moving average cost</div>
                </td>
            @endif
            <td class="kpi-card">
                <div class="kpi-label">Stok Mati (&ge; {{ $report['filters']['dead_stock_days'] }} Hari)</div>
                <div class="kpi-value">{{ number_format((int) $s['dead_stock_sku_count'], 0, ',', '.') }} SKU</div>
                @if($canVal)
                    <div class="kpi-sub">Nilai: {{ $fmtIdr($s['dead_stock_value']) }}</div>
                @endif
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Stock Loss ({{ $report['period']['date_from'] }} – {{ $report['period']['date_to'] }})</div>
                <div class="kpi-value">{{ $canVal ? $fmtIdr($s['stock_loss_value']) : number_format((float) $s['stock_loss_qty'], 0, ',', '.') . ' qty' }}</div>
                <div class="kpi-sub">Opname, kedaluwarsa &amp; penyesuaian (-)</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Valuasi per Gudang &amp; Outlet</div>
    <table class="data">
        <thead>
            <tr>
                <th>Lokasi</th>
                <th>Tipe</th>
                <th class="num">SKU</th>
                <th class="num">Total Qty</th>
                @if($canVal)
                    <th class="num">Nilai Aset</th>
                    <th class="num">Porsi</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($report['by_warehouse'] ?? [] as $w)
                <tr>
                    <td>{{ $w['warehouse_name'] }}</td>
                    <td>{{ $w['is_system_outlet'] ? 'Outlet' : 'Gudang Fisik' }}</td>
                    <td class="num">{{ number_format((int) $w['sku_count'], 0, ',', '.') }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $w['total_quantity'], 2, ',', '.'), '0'), ',') }}</td>
                    @if($canVal)
                        <td class="num">{{ $fmtIdr($w['total_valuation']) }}</td>
                        <td class="num">{{ number_format((float) $w['share_pct'], 1, ',', '.') }}%</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canVal ? 6 : 4 }}" class="center muted">Tidak ada stok aktif.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Daftar Stok Mati (Top 30)</div>
    <table class="data">
        <thead>
            <tr>
                <th>Produk</th>
                <th>Kategori</th>
                <th>Lokasi</th>
                <th class="num">Qty</th>
                @if($canVal)
                    <th class="num">Avg Cost</th>
                    <th class="num">Nilai Mengendap</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse(array_slice($report['dead_stocks'] ?? [], 0, 30) as $d)
                <tr>
                    <td>{{ $d['product_name'] }} @if($d['sku']) <span class="muted">({{ $d['sku'] }})</span> @endif</td>
                    <td>{{ $d['category_name'] }}</td>
                    <td>{{ $d['warehouse_name'] }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $d['quantity'], 2, ',', '.'), '0'), ',') }}</td>
                    @if($canVal)
                        <td class="num">{{ $fmtIdr($d['avg_cost']) }}</td>
                        <td class="num">{{ $fmtIdr($d['stock_value']) }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canVal ? 6 : 4 }}" class="center muted">Tidak ada stok mati pada kriteria ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
