<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests\Concerns;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

trait HasProductValidationMessages
{
    /**
     * Pesan validasi Bahasa Indonesia yang jelas dan mudah dipahami pengguna.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            // Identitas & metadata produk
            'type.in' => 'Jenis produk yang dipilih tidak valid.',
            'name.required' => 'Nama produk wajib diisi.',
            'name.string' => 'Nama produk harus berupa teks.',
            'name.max' => 'Nama produk maksimal 255 karakter.',
            'description.string' => 'Deskripsi produk harus berupa teks.',

            'brand_id.integer' => 'Merek yang dipilih tidak valid.',
            'brand_id.exists' => 'Merek yang dipilih tidak ditemukan atau sudah tidak aktif.',

            'category_ids.array' => 'Format daftar kategori tidak valid.',
            'category_ids.*.integer' => 'Kategori yang dipilih tidak valid.',
            'category_ids.*.exists' => 'Kategori yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'category_ids.*.distinct' => 'Kategori yang sama tidak boleh dipilih lebih dari sekali.',

            'supplier_ids.array' => 'Format daftar pemasok tidak valid.',
            'supplier_ids.*.integer' => 'Pemasok yang dipilih tidak valid.',
            'supplier_ids.*.exists' => 'Pemasok yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'supplier_ids.*.distinct' => 'Pemasok yang sama tidak boleh dipilih lebih dari sekali.',

            'modifier_group_ids.array' => 'Format daftar grup pilihan & topping tidak valid.',
            'modifier_group_ids.*.integer' => 'Grup pilihan & topping yang dipilih tidak valid.',
            'modifier_group_ids.*.exists' => 'Grup pilihan & topping tidak ditemukan atau sudah tidak aktif.',
            'modifier_group_ids.*.distinct' => 'Grup pilihan & topping yang sama tidak boleh dipilih lebih dari sekali.',

            'tax_rate.numeric' => 'Tarif PPN harus berupa angka.',
            'tax_rate.between' => 'Tarif PPN harus di antara 0% sampai 100%.',
            'min_stock.numeric' => 'Batas stok minimum harus berupa angka.',
            'min_stock.min' => 'Batas stok minimum minimal bernilai 0.',
            'weight.numeric' => 'Berat produk harus berupa angka.',
            'weight.min' => 'Berat produk minimal bernilai 0.',

            'images.array' => 'Format daftar foto produk tidak valid.',
            'images.max' => 'Maksimal 5 foto produk yang dapat diunggah.',
            'images.*.required' => 'File foto produk wajib dipilih.',
            'images.*.image' => 'File foto produk harus berupa gambar.',
            'images.*.mimes' => 'Foto produk harus berformat JPG, PNG, atau WEBP.',
            'images.*.max' => 'Ukuran setiap foto produk maksimal 5 MB.',

            'remove_image_ids.array' => 'Format daftar foto yang dihapus tidak valid.',
            'remove_image_ids.max' => 'Maksimal 5 foto yang dapat dihapus sekaligus.',
            'remove_image_ids.*.required' => 'ID foto yang akan dihapus tidak valid.',
            'remove_image_ids.*.integer' => 'ID foto yang akan dihapus harus berupa angka.',
            'remove_image_ids.*.distinct' => 'Daftar ID foto yang dihapus tidak boleh duplikat.',

            // Simple / single variant fields
            'sku.required' => 'Kode SKU wajib diisi.',
            'sku.required_without' => 'Kode SKU wajib diisi.',
            'sku.string' => 'Kode SKU harus berupa teks.',
            'sku.max' => 'Kode SKU maksimal 255 karakter.',
            'sku.unique' => 'Kode SKU ini sudah digunakan oleh produk lain.',

            'base_unit_id.required' => 'Satuan dasar wajib dipilih.',
            'base_unit_id.required_without' => 'Satuan dasar wajib dipilih.',
            'base_unit_id.integer' => 'Satuan dasar yang dipilih tidak valid.',
            'base_unit_id.exists' => 'Satuan dasar yang dipilih tidak ditemukan atau sudah tidak aktif.',

            'barcode.string' => 'Barcode harus berupa teks.',
            'barcode.max' => 'Barcode maksimal 255 karakter.',
            'barcode.unique' => 'Barcode ini sudah digunakan oleh produk atau satuan lain.',

            'cost.numeric' => 'Harga modal (HPP) harus berupa angka.',
            'cost.min' => 'Harga modal (HPP) minimal bernilai 0.',
            'default_price.numeric' => 'Harga jual dasar harus berupa angka.',
            'default_price.min' => 'Harga jual dasar minimal bernilai 0.',

            // Multi-variant fields
            'variants.array' => 'Format daftar varian tidak valid.',
            'variants.min' => 'Produk harus memiliki minimal satu varian.',

            'variants.*.sku.required' => 'Kode SKU varian wajib diisi.',
            'variants.*.sku.string' => 'Kode SKU varian harus berupa teks.',
            'variants.*.sku.max' => 'Kode SKU varian maksimal 255 karakter.',
            'variants.*.sku.unique' => 'Kode SKU varian sudah digunakan oleh produk lain.',

            'variants.*.name.string' => 'Nama varian harus berupa teks.',
            'variants.*.name.max' => 'Nama varian maksimal 255 karakter.',

            'variants.*.base_unit_id.required' => 'Satuan dasar wajib dipilih.',
            'variants.*.base_unit_id.integer' => 'Satuan dasar yang dipilih tidak valid.',
            'variants.*.base_unit_id.exists' => 'Satuan dasar yang dipilih tidak ditemukan atau sudah tidak aktif.',

            'variants.*.barcode.string' => 'Barcode varian harus berupa teks.',
            'variants.*.barcode.max' => 'Barcode varian maksimal 255 karakter.',
            'variants.*.barcode.unique' => 'Barcode varian sudah digunakan oleh produk atau satuan lain.',

            'variants.*.cost.numeric' => 'Harga modal (HPP) varian harus berupa angka.',
            'variants.*.cost.min' => 'Harga modal (HPP) varian minimal bernilai 0.',
            'variants.*.default_price.numeric' => 'Harga jual dasar varian harus berupa angka.',
            'variants.*.default_price.min' => 'Harga jual dasar varian minimal bernilai 0.',

            'variants.*.images.array' => 'Format daftar foto varian tidak valid.',
            'variants.*.images.max' => 'Maksimal 5 foto untuk setiap varian.',
            'variants.*.images.*.required' => 'File foto varian wajib dipilih.',
            'variants.*.images.*.image' => 'File foto varian harus berupa gambar.',
            'variants.*.images.*.mimes' => 'Foto varian harus berformat JPG, PNG, atau WEBP.',
            'variants.*.images.*.max' => 'Ukuran setiap foto varian maksimal 5 MB.',

            // Additional units (StoreVariantUnitRequest, StoreVariantRequest, StoreProductRequest)
            'unit_id.required' => 'Satuan tambahan wajib dipilih.',
            'unit_id.integer' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',
            'unit_id.exists' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',
            'additional_units.*.unit_id.required' => 'Satuan tambahan wajib dipilih.',
            'additional_units.*.unit_id.integer' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',
            'additional_units.*.unit_id.exists' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',
            'variants.*.additional_units.*.unit_id.required' => 'Satuan tambahan wajib dipilih.',
            'variants.*.additional_units.*.unit_id.integer' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',
            'variants.*.additional_units.*.unit_id.exists' => 'Satuan tambahan yang dipilih tidak valid atau sudah tidak aktif.',

            'conversion_value.required' => 'Nilai isi konversi wajib diisi.',
            'conversion_value.numeric' => 'Nilai isi konversi harus lebih besar dari 0.',
            'conversion_value.gt' => 'Nilai isi konversi harus lebih besar dari 0.',
            'additional_units.*.conversion_value.required' => 'Nilai isi konversi wajib diisi.',
            'additional_units.*.conversion_value.numeric' => 'Nilai isi konversi harus lebih besar dari 0.',
            'additional_units.*.conversion_value.gt' => 'Nilai isi konversi harus lebih besar dari 0.',
            'variants.*.additional_units.*.conversion_value.required' => 'Nilai isi konversi wajib diisi.',
            'variants.*.additional_units.*.conversion_value.numeric' => 'Nilai isi konversi harus lebih besar dari 0.',
            'variants.*.additional_units.*.conversion_value.gt' => 'Nilai isi konversi harus lebih besar dari 0.',

            'additional_units.*.barcode.max' => 'Barcode satuan tambahan maksimal 255 karakter.',
            'additional_units.*.barcode.unique' => 'Barcode satuan tambahan sudah digunakan oleh produk atau satuan lain.',
            'variants.*.additional_units.*.barcode.max' => 'Barcode satuan tambahan maksimal 255 karakter.',
            'variants.*.additional_units.*.barcode.unique' => 'Barcode satuan tambahan sudah digunakan oleh produk atau satuan lain.',

            'additional_units.*.cost.numeric' => 'Harga modal (HPP) satuan tambahan harus berupa angka minimal 0.',
            'additional_units.*.cost.min' => 'Harga modal (HPP) satuan tambahan harus berupa angka minimal 0.',
            'variants.*.additional_units.*.cost.numeric' => 'Harga modal (HPP) satuan tambahan harus berupa angka minimal 0.',
            'variants.*.additional_units.*.cost.min' => 'Harga modal (HPP) satuan tambahan harus berupa angka minimal 0.',

            'additional_units.*.default_price.numeric' => 'Harga jual satuan tambahan harus berupa angka minimal 0.',
            'additional_units.*.default_price.min' => 'Harga jual satuan tambahan harus berupa angka minimal 0.',
            'variants.*.additional_units.*.default_price.numeric' => 'Harga jual satuan tambahan harus berupa angka minimal 0.',
            'variants.*.additional_units.*.default_price.min' => 'Harga jual satuan tambahan harus berupa angka minimal 0.',

            // Alokasi cabang
            'branch_overrides.array' => 'Format alokasi cabang tidak valid.',
            'branch_overrides.*.branch_id.required' => 'Cabang pada alokasi produk wajib dipilih.',
            'branch_overrides.*.branch_id.integer' => 'Cabang yang dipilih tidak valid.',
            'branch_overrides.*.branch_id.exists' => 'Cabang yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'branch_overrides.*.branch_id.distinct' => 'Cabang yang sama tidak boleh diatur lebih dari sekali.',
            'branch_overrides.*.override_type.required' => 'Status alokasi cabang wajib dipilih.',
            'branch_overrides.*.override_type.in' => 'Status alokasi cabang harus berupa Dijual atau Nonaktif.',

            // Harga khusus & grosir
            'price_list_id.integer' => 'Daftar harga yang dipilih tidak valid.',
            'price_list_id.exists' => 'Daftar harga yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'branch_id.integer' => 'Cabang yang dipilih tidak valid.',
            'branch_id.exists' => 'Cabang yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'min_qty.numeric' => 'Minimum kuantitas grosir harus berupa angka.',
            'min_qty.gt' => 'Minimum kuantitas grosir harus lebih besar dari 0.',
            'price.required' => 'Nominal harga atau persentase margin wajib diisi.',
            'price.numeric' => 'Nominal harga atau persentase margin harus berupa angka.',
            'price.min' => 'Nominal harga atau persentase margin minimal bernilai 0.',
            'pricing_mode.in' => 'Metode penentuan harga tidak valid.',
            'reason.max' => 'Catatan internal maksimal 255 karakter.',
        ];
    }

    /**
     * Label atribut fallback Bahasa Indonesia agar pesan rule generik tetap mudah dibaca.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'type' => 'jenis produk',
            'name' => 'nama produk',
            'description' => 'deskripsi produk',
            'brand_id' => 'merek',
            'category_ids' => 'kategori',
            'category_ids.*' => 'kategori',
            'supplier_ids' => 'pemasok',
            'supplier_ids.*' => 'pemasok',
            'modifier_group_ids' => 'pilihan & topping',
            'modifier_group_ids.*' => 'pilihan & topping',
            'tax_rate' => 'tarif PPN',
            'min_stock' => 'batas stok minimum',
            'weight' => 'berat produk',
            'images' => 'foto produk',
            'images.*' => 'foto produk',
            'remove_image_ids' => 'foto yang dihapus',
            'remove_image_ids.*' => 'foto yang dihapus',
            'sku' => 'kode SKU',
            'base_unit_id' => 'satuan dasar',
            'barcode' => 'barcode',
            'cost' => 'harga modal (HPP)',
            'default_price' => 'harga jual dasar',
            'variants' => 'varian produk',
            'variants.*.sku' => 'kode SKU varian',
            'variants.*.name' => 'nama varian',
            'variants.*.base_unit_id' => 'satuan dasar varian',
            'variants.*.barcode' => 'barcode varian',
            'variants.*.cost' => 'harga modal (HPP) varian',
            'variants.*.default_price' => 'harga jual dasar varian',
            'variants.*.images' => 'foto varian',
            'variants.*.images.*' => 'foto varian',
            'unit_id' => 'satuan tambahan',
            'conversion_value' => 'nilai isi konversi',
            'additional_units.*.unit_id' => 'satuan tambahan',
            'additional_units.*.conversion_value' => 'nilai isi konversi',
            'additional_units.*.barcode' => 'barcode satuan tambahan',
            'additional_units.*.cost' => 'harga modal (HPP) satuan tambahan',
            'additional_units.*.default_price' => 'harga jual satuan tambahan',
            'variants.*.additional_units.*.unit_id' => 'satuan tambahan',
            'variants.*.additional_units.*.conversion_value' => 'nilai isi konversi',
            'variants.*.additional_units.*.barcode' => 'barcode satuan tambahan',
            'variants.*.additional_units.*.cost' => 'harga modal (HPP) satuan tambahan',
            'variants.*.additional_units.*.default_price' => 'harga jual satuan tambahan',
            'branch_overrides.*.branch_id' => 'cabang alokasi',
            'branch_overrides.*.override_type' => 'status alokasi cabang',
            'price_list_id' => 'daftar harga',
            'branch_id' => 'cabang',
            'min_qty' => 'minimum kuantitas',
            'price' => 'harga khusus',
            'pricing_mode' => 'metode penentuan harga',
            'reason' => 'catatan internal',
        ];
    }

    /**
     * Format ringkasan validasi HTTP 422 dalam Bahasa Indonesia tanpa akhiran Inggris "(and X more errors)".
     */
    protected function failedValidation(Validator $validator): void
    {
        $messages = $validator->errors()->all();
        $first = $messages[0] ?? 'Periksa kembali data yang Anda masukkan.';
        $extraCount = max(0, count($messages) - 1);
        $summary = $extraCount > 0
            ? "{$first} (dan {$extraCount} kesalahan lainnya)"
            : $first;

        throw new HttpResponseException(
            response()->json([
                'message' => $summary,
                'errors' => $validator->errors()->toArray(),
            ], 422),
        );
    }
}
