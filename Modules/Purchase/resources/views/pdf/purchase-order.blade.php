@extends('purchase::pdf.layout')

@php
    use Modules\Purchase\Support\Numeric;

    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) Numeric::roundHalfUp($v ?? '0', 0), 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');

    $watermarkMap = [
        'draft' => 'DRAFT — BELUM DISETUJUI',
        'pending_approval' => 'MENUNGGU PERSETUJUAN',
        'revision_requested' => 'PERLU REVISI — BELUM BERLAKU',
        'rejected' => 'DITOLAK',
        'cancelled' => 'DIBATALKAN',
        'closed' => 'DITUTUP',
    ];
    $statusVal = $order->status?->value ?? (string) $order->status;
    $watermarkText = $watermarkMap[$statusVal] ?? null;

    $itemDiscountTotal = '0.0000';
    foreach ($order->items as $item) {
        $itemDiscountTotal = bcadd($itemDiscountTotal, Numeric::string($item->discount_amount, '0'), 4);
    }
    $grossSubtotal = bcadd(Numeric::string($order->items_subtotal, '0'), $itemDiscountTotal, 4);
    $hasItemDiscount = bccomp($itemDiscountTotal, '0', 4) > 0;
    $hasDocDiscount = bccomp(Numeric::string($order->discount_amount, '0'), '0', 4) > 0;
    $paymentTermDays = (int) ($order->supplier?->payment_term_days ?? 0);
@endphp

@section('content')
    @if($watermarkText)
        <div style="margin-bottom: 10px; padding: 6px 10px; border: 1px dashed #64748b; background: #f8fafc; text-align: center; font-weight: bold; font-size: 10px; letter-spacing: 0.8px; color: #334155;">
            STATUS DOKUMEN: {{ $watermarkText }}
        </div>
    @endif

    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Kepada Supplier</div>
                <div class="bold" style="font-size: 11px;">{{ $order->supplier?->name ?? '-' }}</div>
                @if($order->supplier?->code)
                    <div class="muted">Kode: {{ $order->supplier->code }}</div>
                @endif
                @if(!empty($order->supplier?->address))
                    <div class="muted">{{ $order->supplier->address }}</div>
                @endif
                @if($order->supplier?->phone || $order->supplier?->email)
                    <div class="muted">
                        {{ $order->supplier?->phone }}
                        @if($order->supplier?->phone && $order->supplier?->email) &middot; @endif
                        {{ $order->supplier?->email }}
                    </div>
                @endif
            </td>
            <td>
                <div class="info-heading">Informasi Pesanan</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal PO</td>
                        <td class="meta-val">: {{ $order->order_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Estimasi Tiba</td>
                        <td class="meta-val">: {{ $order->expected_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Gudang Tujuan</td>
                        <td class="meta-val">: {{ $order->warehouse?->name ?? '-' }}</td>
                    </tr>
                    @if($order->branch?->name)
                        <tr>
                            <td class="meta-label">Cabang</td>
                            <td class="meta-val">: {{ $order->branch->name }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td class="meta-label">Syarat Pembayaran</td>
                        <td class="meta-val">: {{ $paymentTermDays > 0 ? 'Tempo ' . $paymentTermDays . ' Hari' : 'Tunai / Cash' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 35%;">Produk / SKU</th>
                <th style="width: 12%;" class="text-right">Qty</th>
                <th style="width: 15%;" class="text-right">Harga Satuan</th>
                <th style="width: 11%;" class="text-right">Diskon</th>
                <th style="width: 8%;" class="text-right">Pajak</th>
                <th style="width: 14%;" class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $idx => $item)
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
                    <td class="text-right">{{ $fmtQty($item->unit_quantity) }} {{ $item->unit?->name }}</td>
                    <td class="text-right">{{ $fmtMoney($item->unit_price) }}</td>
                    <td class="text-right">{{ $fmtMoney($item->discount_amount) }}</td>
                    <td class="text-right">{{ $fmtQty($item->tax_rate) }}%</td>
                    <td class="text-right bold">{{ $fmtMoney($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 55%; padding-right: 12px;">
                <div class="notes-box">
                    <div class="info-heading">Catatan Pesanan</div>
                    <div>{{ $order->notes ?: 'Mohon cantumkan nomor PO pada surat jalan dan faktur tagihan.' }}</div>
                    @if($order->is_tax_inclusive)
                        <div class="muted" style="margin-top: 6px;">* Harga satuan sudah termasuk pajak (Tax Inclusive).</div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                <table class="totals">
                    <tr>
                        <td>{{ $hasItemDiscount ? 'Subtotal Bruto' : 'Subtotal' }}</td>
                        <td class="text-right">{{ $fmtMoney($grossSubtotal) }}</td>
                    </tr>
                    @if($hasItemDiscount)
                        <tr>
                            <td>Diskon Per Item</td>
                            <td class="text-right">-{{ $fmtMoney($itemDiscountTotal) }}</td>
                        </tr>
                    @endif
                    @if($hasDocDiscount)
                        <tr>
                            <td>Diskon Dokumen</td>
                            <td class="text-right">-{{ $fmtMoney($order->discount_amount) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td>Pajak (PPN)</td>
                        <td class="text-right">{{ $fmtMoney($order->tax_amount) }}</td>
                    </tr>
                    <tr class="grand">
                        <td>GRAND TOTAL</td>
                        <td class="text-right">{{ $fmtMoney($order->grand_total) }}</td>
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
                <div class="sig-line">{{ $order->creator?->name ?? 'Purchasing / Admin' }}</div>
                @if($order->created_at)
                    <div class="muted" style="font-size: 8px; margin-top: 2px;">{{ $order->created_at->format('d/m/Y H:i') }}</div>
                @endif
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $order->approver?->name ?? 'Manager / Owner' }}</div>
                @if($order->approved_at)
                    <div class="muted" style="font-size: 8px; margin-top: 2px;">{{ $order->approved_at->format('d/m/Y H:i') }}</div>
                @endif
            </td>
            <td>
                <div>Konfirmasi Supplier,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $order->supplier?->name ?? 'Supplier' }}</div>
            </td>
        </tr>
    </table>
@endsection
