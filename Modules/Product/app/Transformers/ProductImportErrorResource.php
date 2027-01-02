<?php

declare(strict_types=1);

namespace Modules\Product\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Models\ProductImportError;

/**
 * @mixin ProductImportError
 */
class ProductImportErrorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'sheet_name' => (string) $this->sheet_name,
            'row_number' => (int) $this->row_number,
            'column_name' => $this->column_name,
            'identifier' => $this->identifier,
            'message' => (string) $this->message,
        ];
    }
}
