<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $documentTitle }} - {{ $documentNumber }}</title>
    @php
        $accentColor = $printConfig['branding']['accent_color'] ?? '#0f172a';
        if (! preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $accentColor)) {
            $accentColor = '#0f172a';
        }
        $isCompact = ($layoutVariant ?? 'classic') === 'compact';
        $isModern = ($layoutVariant ?? 'classic') === 'modern';
        $showWatermark = (bool) ($printConfig['display']['show_watermark'] ?? true);
        $headerLines = $printConfig['branding']['header_lines'] ?? [];
        $footerLines = $printConfig['branding']['footer_lines'] ?? [];
        $signatures = $resolvedSignatures ?? ($printConfig['signatures'] ?? []);
        $isA5 = str_starts_with((string) ($paperSize ?? 'a4_portrait'), 'a5');
        $thBg = $isModern ? '#f1f5f9' : $accentColor;
        $thColor = $isModern ? $accentColor : '#ffffff';
        $thBorder = $isModern ? '#cbd5e1' : $accentColor;
    @endphp
    <style>
        @page {
            margin: {{ $isA5 ? '10mm 10mm 16mm 10mm' : '16mm 14mm 22mm 14mm' }};
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: {{ $isCompact || $isA5 ? '9px' : '10px' }};
            line-height: 1.42;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid {{ $accentColor }};
            margin-bottom: 12px;
        }
        .header-table td {
            vertical-align: top;
            padding-bottom: 8px;
        }
        .company-name {
            font-size: {{ $isA5 ? '13px' : '15px' }};
            font-weight: bold;
            color: {{ $accentColor }};
            margin: 0 0 2px 0;
        }
        .company-meta {
            font-size: 8.5px;
            color: #475569;
            margin: 0;
        }
        .doc-title {
            font-size: {{ $isA5 ? '12.5px' : '14.5px' }};
            font-weight: bold;
            color: {{ $accentColor }};
            text-align: right;
            margin: 0 0 3px 0;
            letter-spacing: 0.4px;
        }
        .doc-number {
            font-size: 10.5px;
            font-weight: bold;
            color: #334155;
            text-align: right;
            margin: 0 0 4px 0;
        }
        .status-badge {
            display: inline-block;
            padding: 2px 7px;
            font-size: 8px;
            font-weight: bold;
            text-transform: uppercase;
            border-radius: 3px;
            border: 1px solid #cbd5e1;
            background: #f1f5f9;
            color: #334155;
        }
        .status-posted, .status-approved, .status-received, .status-paid, .status-completed {
            border-color: #86efac;
            background: #dcfce7;
            color: #166534;
        }
        .status-voided, .status-cancelled, .status-rejected {
            border-color: #fca5a5;
            background: #fee2e2;
            color: #991b1b;
        }
        .status-draft, .status-in_transit, .status-submitted, .status-counting, .status-pending {
            border-color: #fde68a;
            background: #fef3c7;
            color: #92400e;
        }
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        .info-grid td {
            vertical-align: top;
            width: 50%;
            padding: 6px 8px;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
        }
        .info-heading {
            font-size: 8px;
            font-weight: bold;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.4px;
            margin: 0 0 4px 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-table td {
            border: none;
            background: transparent;
            padding: 1.5px 0;
            width: auto;
            font-size: 9px;
        }
        .meta-label {
            color: #64748b;
            width: 105px !important;
        }
        .meta-val {
            font-weight: bold;
            color: #0f172a;
        }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        table.items thead {
            display: table-header-group;
        }
        table.items th {
            background: {{ $thBg }};
            color: {{ $thColor }};
            font-size: 8.5px;
            font-weight: bold;
            text-align: left;
            padding: 5px 6px;
            border: 1px solid {{ $thBorder }};
        }
        table.items td {
            padding: {{ $isCompact ? '4px 5px' : '5.5px 6px' }};
            border: 1px solid #e2e8f0;
            vertical-align: top;
            font-size: 9px;
        }
        table.items tr:nth-child(even) td {
            background: #f8fafc;
        }
        table.items tr {
            page-break-inside: avoid;
        }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .muted { color: #64748b; font-size: 8px; }
        .bold { font-weight: bold; }
        .notes-box {
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            padding: 7px 8px;
            font-size: 9px;
            margin-bottom: 12px;
        }
        table.signatures {
            width: 100%;
            border-collapse: collapse;
            margin-top: 18px;
            page-break-inside: avoid;
        }
        table.signatures td {
            text-align: center;
            vertical-align: bottom;
            padding: 0 10px;
            font-size: 9px;
        }
        .sig-space {
            height: {{ $isA5 ? '38px' : '50px' }};
        }
        .sig-line {
            border-top: 1px solid #475569;
            padding-top: 4px;
            font-weight: bold;
            color: #334155;
        }
        .doc-footer {
            position: fixed;
            bottom: {{ $isA5 ? '-11mm' : '-14mm' }};
            left: 0;
            right: 0;
            border-top: 1px solid #cbd5e1;
            padding-top: 5px;
            font-size: 8px;
            line-height: 1.35;
            color: #64748b;
        }
        .doc-footer td {
            vertical-align: top;
        }
        .page-num::after {
            content: "Hal " counter(page);
        }
        .watermark {
            position: fixed;
            top: 42%;
            left: 18%;
            font-size: 62px;
            font-weight: bold;
            color: rgba(220, 38, 38, 0.11);
            transform: rotate(-28deg);
            z-index: -1;
            letter-spacing: 6px;
        }
    </style>
</head>
<body>
    @if($showWatermark && in_array($status, ['draft', 'voided', 'cancelled', 'rejected'], true))
        <div class="watermark">{{ strtoupper($statusLabel) }}</div>
    @endif

    <table class="header-table">
        <tr>
            <td style="width: 58%;">
                @if(!empty($logoDataUri))
                    <div style="margin-bottom: 5px;">
                        <img src="{{ $logoDataUri }}" alt="Logo" style="max-height: {{ $isA5 ? '30px' : '38px' }}; max-width: 150px;" />
                    </div>
                @endif
                <div class="company-name">{{ $company['name'] }}</div>
                @foreach($headerLines as $hLine)
                    <div class="company-meta">{{ $hLine }}</div>
                @endforeach
                @if(($printConfig['display']['show_branch_address'] ?? true) && !empty($company['address']))
                    <div class="company-meta">{{ $company['address'] }}</div>
                @endif
                <div class="company-meta">
                    @if(($printConfig['display']['show_branch_phone'] ?? true) && !empty($company['phone'])) Telp: {{ $company['phone'] }} @endif
                    @if(!empty($company['email'])) &middot; {{ $company['email'] }} @endif
                    @if(!empty($company['tax_number'])) &middot; NPWP: {{ $company['tax_number'] }} @endif
                </div>
            </td>
            <td style="width: 42%; text-align: right;">
                <div class="doc-title">{{ $documentTitle }}</div>
                <div class="doc-number">{{ $documentNumber }}</div>
                <span class="status-badge status-{{ $status }}">{{ $statusLabel }}</span>
            </td>
        </tr>
    </table>

    @yield('content')

    @if(count($signatures) > 0)
        <table class="signatures">
            <tr>
                @php $sigWidth = round(100 / count($signatures), 2); @endphp
                @foreach($signatures as $sig)
                    @php
                        $sigLabel = is_array($sig) ? ($sig['label'] ?? '') : (string) $sig;
                        $sigName = is_array($sig) ? ($sig['name'] ?? null) : null;
                        $sigTitle = is_array($sig) ? ($sig['title'] ?? null) : null;
                        $sigImg = is_array($sig) ? ($sig['image_data_uri'] ?? null) : null;
                    @endphp
                    <td style="width: {{ $sigWidth }}%;">
                        <div class="muted">{{ $sigLabel }}</div>
                        <div class="sig-space" style="position: relative; text-align: center;">
                            @if(!empty($sigImg))
                                <img src="{{ $sigImg }}" alt="TTD" style="max-height: {{ $isA5 ? '34px' : '46px' }}; max-width: 110px; margin-top: 2px;" />
                            @endif
                        </div>
                        <div class="sig-line">
                            {{ $sigName ? '( '.$sigName.' )' : '( ______________________ )' }}
                        </div>
                        @if(!empty($sigTitle))
                            <div class="muted" style="margin-top: 2px;">{{ $sigTitle }}</div>
                        @endif
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    <div class="doc-footer">
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <td style="width: 65%; padding-right: 10px;">
                    @if(count($footerLines) > 0)
                        @foreach($footerLines as $fLine)
                            <div>{{ $fLine }}</div>
                        @endforeach
                    @else
                        <div>{{ $company['footer_note'] ?? 'Dokumen ini dicetak secara otomatis oleh sistem Jeevan.' }}</div>
                    @endif
                </td>
                <td class="text-right" style="width: 35%; white-space: nowrap;">
                    <div>Dicetak: {{ $printedAt }} &middot; <span class="page-num"></span></div>
                    <div class="bold">{{ $documentNumber }}</div>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
