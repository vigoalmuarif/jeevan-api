<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title ?? 'Laporan' }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        * { box-sizing: border-box; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9pt;
            color: #0f172a;
            line-height: 1.4;
            margin: 0;
        }
        .header {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }
        .header-table { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: top; padding: 0; }
        .merchant-name { font-size: 13pt; font-weight: bold; color: #0f172a; }
        .report-title { font-size: 11pt; font-weight: bold; color: #1e293b; margin-top: 2px; }
        .meta { font-size: 8pt; color: #475569; text-align: right; }
        .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 14px -6px; }
        .kpi-card {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 8px 10px;
            vertical-align: top;
        }
        .kpi-label { font-size: 7.5pt; color: #64748b; text-transform: uppercase; letter-spacing: 0.3px; }
        .kpi-value { font-size: 11pt; font-weight: bold; color: #0f172a; margin-top: 3px; }
        .kpi-sub { font-size: 7.5pt; color: #64748b; margin-top: 2px; }
        .section-title {
            font-size: 9.5pt;
            font-weight: bold;
            color: #0f172a;
            margin: 14px 0 6px 0;
            padding-bottom: 3px;
            border-bottom: 1px solid #cbd5e1;
        }
        .chart-box {
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 10px 12px;
            background: #ffffff;
            margin-bottom: 12px;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
            font-size: 8pt;
            margin-bottom: 12px;
        }
        table.data th {
            background: #0f172a;
            color: #ffffff;
            font-weight: bold;
            text-align: left;
            padding: 6px 6px;
            border: 1px solid #0f172a;
        }
        table.data td {
            padding: 5px 6px;
            border: 1px solid #e2e8f0;
        }
        table.data tr:nth-child(even) td { background: #f8fafc; }
        table.data tr.total-row td {
            background: #e2e8f0;
            font-weight: bold;
            border-top: 1.5px solid #64748b;
        }
        .num { text-align: right; white-space: nowrap; }
        .center { text-align: center; }
        .muted { color: #64748b; }
        .bar-track {
            width: 100%;
            height: 8px;
            background: #e2e8f0;
            border-radius: 3px;
            overflow: hidden;
        }
        .bar-fill {
            height: 8px;
            background: #2563eb;
            border-radius: 3px;
        }
        .bar-fill-emerald { background: #059669; }
        .footer {
            position: fixed;
            bottom: -10mm;
            left: 0;
            right: 0;
            font-size: 7.5pt;
            color: #64748b;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
        }
    </style>
</head>
<body>
    @php
        $fmtIdr = static fn ($val): string => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
        $fmtNum = static fn ($val): string => number_format((float) ($val ?? 0), 0, ',', '.');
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
                    <div><strong>Cabang:</strong> {{ $report['filters']['branch_name'] ?? 'Semua Cabang' }}</div>
                    <div><strong>Dicetak:</strong> {{ $printedAt }} ({{ $report['period']['timezone'] }})</div>
                </td>
            </tr>
        </table>
    </div>

    @yield('content')

    <div class="footer">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td>Dihasilkan otomatis oleh Jeevan POS</td>
                <td style="text-align:right;">{{ $title }} &bull; {{ $report['period']['date_from'] }} – {{ $report['period']['date_to'] }}</td>
            </tr>
        </table>
    </div>
</body>
</html>
