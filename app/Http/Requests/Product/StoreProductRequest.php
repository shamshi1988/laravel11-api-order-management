<?php

namespace App\Http\Requests\Product;

use App\Enums\ProductStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // authorization handled by ProductPolicy on the route
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // unique across soft-deleted rows too, matching the DB unique index
            'sku' => ['required', 'string', 'max:64', 'alpha_dash', Rule::unique('products', 'sku')],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
        ];
    }
}
