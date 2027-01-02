@extends('core::pdf.layout')

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Informasi Opname</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Gudang</td>
                        <td class="meta-val">{{ $opname->warehouse?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tanggal Opname</td>
                        <td class="meta-val">{{ optional($opname->opname_date)->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tipe / Mode</td>
                        <td class="meta-val">
                            {{ strtoupper((string) (is_object($opname->opname_type) ? $opname->opname_type->value : $opname->opname_type)) }}
                            / {{ strtoupper((string) (is_object($opname->count_mode) ? $opname->count_mode->value : $opname->count_mode)) }}
                        </td>
                    </tr>
                </table>
            </td>
            <td>
                <div class="info-heading">Petugas & Audit</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Dibuat Oleh</td>
                        <td class="meta-val">{{ $opname->creator?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Ditugaskan Ke</td>
                        <td class="meta-val">{{ $opname->assignee?->name ?? '-' }}</td>
                    </tr>
                    @if($opname->posted_at)
                        <tr>
                            <td class="meta-label">Diposting Pada</td>
                            <td class="meta-val">{{ $opname->posted_at->format('d/m/Y H:i') }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 26px;" class="text-center">No</th>
                <th>Produk / Varian</th>
                <th class="text-right" style="width: 75px;">Stok Sistem</th>
                <th class="text-right" style="width: 75px;">Hasil Hitung</th>
                <th class="text-right" style="width: 75px;">Selisih</th>
                <th class="text-right" style="width: 100px;">Nilai Selisih</th>
            </tr>
        </thead>
        <tbody>
            @forelse($opname->items as $idx => $item)
                @php
                    $variant = $item->productVariant;
                    $productName = $variant?->product?->name ?? 'Produk #'.$item->product_variant_id;
                    $variantName = $variant?->name;
                    $fmtQty = static fn ($v) => $v === null ? '-' : rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
                @endphp
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $productName }}@if($variantName) ({{ $variantName }})@endif</div>
                        @if(($printConfig['display']['show_sku'] ?? true) && $variant?->sku)
                            <div class="muted">SKU: {{ $variant->sku }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ $fmtQty($item->system_quantity) }}</td>
                    <td class="text-right bold">{{ $fmtQty($item->counted_base_quantity) }}</td>
                    <td class="text-right bold">{{ $fmtQty($item->variance_base_quantity) }}</td>
                    <td class="text-right">
                        @if($item->variance_value !== null)
                            Rp {{ number_format((float) $item->variance_value, 0, ',', '.') }}
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center muted">Tidak ada item pada berita acara opname ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(($printConfig['display']['show_notes'] ?? true) && $opname->notes)
        <div class="notes-box">
            <span class="bold">Catatan Opname:</span> {{ $opname->notes }}
        </div>
    @endif
@endsection
