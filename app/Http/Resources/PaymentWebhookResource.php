<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property \App\Models\Payment $resource
 */
class PaymentWebhookResource extends JsonResource
{
    public function __construct(\App\Models\Payment $payment, private readonly bool $duplicate)
    {
        parent::__construct($payment);
    }

    public function toArray(Request $request): array
    {
        return [
            'transaction_id' => $this->resource->transaction_id,
            'order_id' => $this->resource->order_id,
            'amount' => $this->resource->amount,
            'outcome' => $this->resource->outcome->value,
            'order_status' => $this->resource->order->status->value,
            'duplicate' => $this->duplicate,
        ];
    }
}
