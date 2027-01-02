@extends('core::pdf.layout')

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Gudang Pengirim (Asal)</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Gudang</td>
                        <td class="meta-val">{{ $transfer->fromWarehouse?->name ?? '-' }}</td>
                    </tr>
                    @if($transfer->fromWarehouse?->code)
                        <tr>
                            <td class="meta-label">Kode</td>
                            <td class="meta-val">{{ $transfer->fromWarehouse->code }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td class="meta-label">Tanggal Transfer</td>
                        <td class="meta-val">{{ optional($transfer->transfer_date)->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    @if($transfer->shipped_at)
                        <tr>
                            <td class="meta-label">Dikirim Pada</td>
                            <td class="meta-val">{{ $transfer->shipped_at->format('d/m/Y H:i') }} ({{ $transfer->shipper?->name ?? '-' }})</td>
                        </tr>
                    @endif
                </table>
            </td>
            <td>
                <div class="info-heading">Gudang Penerima (Tujuan)</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Gudang</td>
                        <td class="meta-val">{{ $transfer->toWarehouse?->name ?? '-' }}</td>
                    </tr>
                    @if($transfer->toWarehouse?->code)
                        <tr>
                            <td class="meta-label">Kode</td>
                            <td class="meta-val">{{ $transfer->toWarehouse->code }}</td>
                        </tr>
                    @endif
                    @if($transfer->stockRequest)
                        <tr>
                            <td class="meta-label">Ref. Permintaan</td>
                            <td class="meta-val">{{ $transfer->stockRequest->document_number }}</td>
                        </tr>
                    @endif
                    @if($transfer->received_at)
                        <tr>
                            <td class="meta-label">Diterima Pada</td>
                            <td class="meta-val">{{ $transfer->received_at->format('d/m/Y H:i') }} ({{ $transfer->receiver?->name ?? '-' }})</td>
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
                <th class="text-right" style="width: 90px;">Qty Kirim</th>
                <th class="text-right" style="width: 90px;">Qty Terima</th>
                <th style="width: 140px;">Catatan</th>
            </tr>
        </thead>
        <tbody>
            @forelse($transfer->items as $idx => $item)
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
                        @if($item->received_base_quantity !== null)
                            {{ rtrim(rtrim(number_format((float) $item->received_base_quantity, 4, ',', '.'), '0'), ',') }}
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

    @if(($printConfig['display']['show_notes'] ?? true) && ($transfer->notes || $transfer->receive_notes))
        <div class="notes-box">
            @if($transfer->notes)
                <div><span class="bold">Catatan Pengiriman:</span> {{ $transfer->notes }}</div>
            @endif
            @if($transfer->receive_notes)
                <div><span class="bold">Catatan Penerimaan:</span> {{ $transfer->receive_notes }}</div>
            @endif
        </div>
    @endif
@endsection
