@extends('purchase::pdf.layout')

@php
    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',') ?: '0';
    $sourceLabel = is_object($purchaseRequest->source) && method_exists($purchaseRequest->source, 'label')
        ? $purchaseRequest->source->label()
        : (string) $purchaseRequest->source;
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Lokasi &amp; Pemohon</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Lokasi Kebutuhan</td>
                        <td class="meta-val">: {{ $purchaseRequest->warehouse?->name ?? '-' }}</td>
                    </tr>
                    @if($purchaseRequest->branch?->name)
                        <tr>
                            <td class="meta-label">Cabang Peminta</td>
                            <td class="meta-val">: {{ $purchaseRequest->branch->name }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td class="meta-label">Pemohon</td>
                        <td class="meta-val">: {{ $purchaseRequest->creator?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Sumber</td>
                        <td class="meta-val">
                            : {{ $sourceLabel }}
                            @if($purchaseRequest->stockRequest?->document_number)
                                ({{ $purchaseRequest->stockRequest->document_number }})
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
            <td>
                <div class="info-heading">Informasi Permintaan</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal PR</td>
                        <td class="meta-val">: {{ $purchaseRequest->request_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Target Dibutuhkan</td>
                        <td class="meta-val">: {{ $purchaseRequest->required_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Jumlah Item</td>
                        <td class="meta-val">: {{ $purchaseRequest->items->count() }} item</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Estimasi Total</td>
                        <td class="meta-val">: {{ $fmtMoney($estimatedTotal) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 4%;" class="text-center">#</th>
                <th style="width: 28%;">Produk / SKU</th>
                <th style="width: 10%;" class="text-right">Stok PR</th>
                <th style="width: 12%;" class="text-right">Qty Diminta</th>
                <th style="width: 10%;" class="text-right">Dipesan</th>
                <th style="width: 11%;" class="text-right">Est. Harga</th>
                <th style="width: 12%;" class="text-right">Est. Subtotal</th>
                <th style="width: 13%;">Supplier Usulan</th>
            </tr>
        </thead>
        <tbody>
            @foreach($purchaseRequest->items as $idx => $item)
                @php
                    $lineEst = $item->estimated_unit_price !== null
                        ? ((float) $item->unit_quantity * (float) $item->estimated_unit_price)
                        : null;
                    $activeSupplierName = $item->suggestedSupplier && $item->suggestedSupplier->is_active
                        ? $item->suggestedSupplier->name
                        : '-';
                @endphp
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $item->productVariant?->product?->name ?? 'Produk' }}</div>
                        <div class="muted">
                            {{ $item->productVariant?->name ? $item->productVariant->name . ' · ' : '' }}SKU: {{ $item->productVariant?->sku ?? '-' }}
                        </div>
                        @if($item->notes)
                            <div class="muted">Catatan: {{ $item->notes }}</div>
                        @endif
                    </td>
                    <td class="text-right">
                        {{ $item->on_hand_base_quantity !== null ? $fmtQty($item->on_hand_base_quantity) : '-' }}
                    </td>
                    <td class="text-right">
                        {{ $fmtQty($item->unit_quantity) }} {{ $item->unit?->code ?? $item->unit?->name ?? '' }}
                    </td>
                    <td class="text-right">
                        {{ $fmtQty($item->ordered_base_quantity) }}
                    </td>
                    <td class="text-right">
                        {{ $item->estimated_unit_price !== null ? $fmtMoney($item->estimated_unit_price) : '-' }}
                    </td>
                    <td class="text-right bold">
                        {{ $lineEst !== null ? $fmtMoney($lineEst) : '-' }}
                    </td>
                    <td>{{ $activeSupplierName }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 58%; padding-right: 12px;">
                <div class="notes-box">
                    <div class="info-heading">Catatan Permintaan</div>
                    <div>{{ $purchaseRequest->notes ?: 'Tidak ada catatan tambahan.' }}</div>

                    @if($purchaseRequest->revision_notes)
                        <div class="muted" style="margin-top: 6px;">
                            <strong>Catatan Revisi:</strong> {{ $purchaseRequest->revision_notes }}
                        </div>
                    @endif
                    @if($purchaseRequest->reject_reason)
                        <div class="muted" style="margin-top: 6px; color: #991b1b;">
                            <strong>Alasan Penolakan:</strong> {{ $purchaseRequest->reject_reason }}
                        </div>
                    @endif
                    @if($purchaseRequest->cancel_reason)
                        <div class="muted" style="margin-top: 6px; color: #991b1b;">
                            <strong>Alasan Pembatalan:</strong> {{ $purchaseRequest->cancel_reason }}
                        </div>
                    @endif

                    @if(!empty($approvalSteps))
                        <div class="info-heading" style="margin-top: 8px;">Riwayat Persetujuan</div>
                        @foreach($approvalSteps as $step)
                            <div class="muted">
                                Lv.{{ $step['level'] ?? '-' }} ({{ $step['label'] ?? 'Approver' }}):
                                {{ strtoupper((string) ($step['status'] ?? 'pending')) }}
                                @if(!empty($step['acted_by_name']))
                                    &mdash; {{ $step['acted_by_name'] }}
                                @endif
                            </div>
                        @endforeach
                    @endif
                </div>
            </td>
            <td style="width: 42%;">
                <table class="totals">
                    <tr>
                        <td>Jumlah Baris Item</td>
                        <td class="text-right">{{ $purchaseRequest->items->count() }} item</td>
                    </tr>
                    <tr class="grand">
                        <td>ESTIMASI TOTAL</td>
                        <td class="text-right">{{ $fmtMoney($estimatedTotal) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div>Dibuat Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $purchaseRequest->creator?->name ?? 'Pemohon' }}</div>
            </td>
            <td>
                <div>Diajukan Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $purchaseRequest->submitter?->name ?? 'Staff / Admin' }}</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $purchaseRequest->approver?->name ?? 'Manager / Owner' }}</div>
            </td>
        </tr>
    </table>
@endsection
