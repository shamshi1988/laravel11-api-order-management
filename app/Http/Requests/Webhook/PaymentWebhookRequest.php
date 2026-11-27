<?php

namespace App\Http\Requests\Webhook;

use Illuminate\Foundation\Http\FormRequest;

class PaymentWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // authenticity is proven by VerifyWebhookSignature
    }

    public function rules(): array
    {
        return [
            'transaction_id' => ['required', 'string', 'max:191'],
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'status' => ['sometimes', 'string', 'in:succeeded,failed'],
        ];
    }
}
