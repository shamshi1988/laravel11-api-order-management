<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps one aggregate row from ReportService::topProductsByQuantity().
 */
class TopProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'product_id' => (int) $this->resource->product_id,
            'name' => $this->resource->name,
            'sku' => $this->resource->sku,
            'quantity_sold' => (int) $this->resource->quantity_sold,
            'revenue' => Money::fromCents(Money::toCents($this->resource->revenue)),
            'orders_count' => (int) $this->resource->orders_count,
        ];
    }
}
