@extends('core::pdf.layout')

@section('content')
    @php
        $typeEnum = $transaction->transaction_type;
        $typeLabel = is_object($typeEnum) && method_exists($typeEnum, 'label')
            ? $typeEnum->label()
            : ucfirst(str_replace('_', ' ', (string) $typeEnum));
        $directionLabel = $transaction->direction === 'in' ? 'KAS MASUK (+)' : 'KAS KELUAR (-)';
    @endphp

    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Informasi Transaksi</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Jenis Transaksi</td>
                        <td class="meta-val">{{ $typeLabel }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Arus Kas</td>
                        <td class="meta-val">{{ $directionLabel }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tanggal</td>
                        <td class="meta-val">{{ optional($transaction->transacted_at)->format('d/m/Y H:i') ?? '-' }}</td>
                    </tr>
                    @if($transaction->branch)
                        <tr>
                            <td class="meta-label">Cabang</td>
                            <td class="meta-val">{{ $transaction->branch->name }}</td>
                        </tr>
                    @endif
                </table>
            </td>
            <td>
                <div class="info-heading">Akun Kas / Bank</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Akun Utama</td>
                        <td class="meta-val">{{ $transaction->account?->name ?? '-' }}</td>
                    </tr>
                    @if($transaction->counterpartyAccount)
                        <tr>
                            <td class="meta-label">Akun Lawan</td>
                            <td class="meta-val">{{ $transaction->counterpartyAccount->name }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td class="meta-label">Dicatat Oleh</td>
                        <td class="meta-val">{{ $transaction->creator?->name ?? '-' }}</td>
                    </tr>
                    @if($transaction->reference_number)
                        <tr>
                            <td class="meta-label">Referensi</td>
                            <td class="meta-val">{{ $transaction->reference_number }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th>Keterangan / Uraian</th>
                <th class="text-right" style="width: 130px;">Saldo Sebelum</th>
                <th class="text-right" style="width: 130px;">Nominal</th>
                <th class="text-right" style="width: 130px;">Saldo Sesudah</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <div class="bold">{{ $transaction->description ?: $typeLabel }}</div>
                    @if($transaction->category)
                        <div class="muted">Kategori: {{ $transaction->category }}</div>
                    @endif
                </td>
                <td class="text-right">Rp {{ number_format((float) $transaction->balance_before, 0, ',', '.') }}</td>
                <td class="text-right bold">
                    {{ $transaction->direction === 'in' ? '+' : '-' }}Rp {{ number_format((float) $transaction->amount, 0, ',', '.') }}
                </td>
                <td class="text-right">Rp {{ number_format((float) $transaction->balance_after, 0, ',', '.') }}</td>
            </tr>
        </tbody>
    </table>

    @if($transaction->voided_at)
        <div class="notes-box">
            <div class="bold">Informasi Pembatalan (Void):</div>
            <div>Dibatalkan pada {{ $transaction->voided_at->format('d/m/Y H:i') }} oleh {{ $transaction->voider?->name ?? '-' }}</div>
            @if($transaction->void_reason)
                <div>Alasan: {{ $transaction->void_reason }}</div>
            @endif
        </div>
    @endif
@endsection
