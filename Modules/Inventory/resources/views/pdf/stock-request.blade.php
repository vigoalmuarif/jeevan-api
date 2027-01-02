@extends('core::pdf.layout')

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Pemohon (Cabang / Gudang Tujuan)</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Cabang</td>
                        <td class="meta-val">{{ $stockRequest->branch?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Gudang Tujuan</td>
                        <td class="meta-val">{{ $stockRequest->destinationWarehouse?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tanggal Request</td>
                        <td class="meta-val">{{ optional($stockRequest->request_date)->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Dibuat Oleh</td>
                        <td class="meta-val">{{ $stockRequest->creator?->name ?? '-' }}</td>
                    </tr>
                </table>
            </td>
            <td>
                <div class="info-heading">Sumber Pengadaan</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Gudang Sumber</td>
                        <td class="meta-val">{{ $stockRequest->sourceWarehouse?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tgl Dibutuhkan</td>
                        <td class="meta-val">{{ optional($stockRequest->expected_date)->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    @if($stockRequest->approver)
                        <tr>
                            <td class="meta-label">Disetujui Oleh</td>
                            <td class="meta-val">{{ $stockRequest->approver->name }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 28px;" class="text-center">No</th>
                <th>Produk / Varian</th>
                <th class="text-right" style="width: 95px;">Qty Diminta</th>
                <th class="text-right" style="width: 95px;">Qty Disetujui</th>
                <th style="width: 140px;">Catatan</th>
            </tr>
        </thead>
        <tbody>
            @forelse($stockRequest->items as $idx => $item)
                @php
                    $variant = $item->productVariant;
                    $productName = $variant?->product?->name ?? 'Produk #'.$item->product_variant_id;
                    $variantName = $variant?->name;
                    $unitName = $item->unit?->name ?? $item->unit?->code ?? 'pcs';
                @endphp
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $productName }}@if($variantName) ({{ $variantName }})@endif</div>
                        @if(($printConfig['display']['show_sku'] ?? true) && $variant?->sku)
                            <div class="muted">SKU: {{ $variant->sku }}</div>
                        @endif
                    </td>
                    <td class="text-right bold">{{ rtrim(rtrim(number_format((float) $item->unit_quantity, 4, ',', '.'), '0'), ',') }} {{ $unitName }}</td>
                    <td class="text-right">
                        @if($item->approved_base_quantity !== null)
                            {{ rtrim(rtrim(number_format((float) $item->approved_base_quantity, 4, ',', '.'), '0'), ',') }}
                        @else
                            -
                        @endif
                    </td>
                    <td>{{ $item->notes ?: '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center muted">Tidak ada item pada dokumen ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(($printConfig['display']['show_notes'] ?? true) && $stockRequest->notes)
        <div class="notes-box">
            <span class="bold">Catatan:</span> {{ $stockRequest->notes }}
        </div>
    @endif
@endsection
