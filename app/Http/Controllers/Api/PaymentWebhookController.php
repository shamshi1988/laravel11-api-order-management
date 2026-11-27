<?php

namespace App\Http\Controllers\Api;

use App\Actions\Payment\HandlePaymentWebhookAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Webhook\PaymentWebhookRequest;
use App\Http\Resources\PaymentWebhookResource;
use Illuminate\Http\JsonResponse;

class PaymentWebhookController extends Controller
{
    public function __invoke(PaymentWebhookRequest $request, HandlePaymentWebhookAction $handle): JsonResponse
    {
        $result = $handle->execute($request->validated(), $request->json()->all());

        // Always 200 for a valid, signed notification (even duplicates/ignored ones)
        // so the provider stops retrying.
        return (new PaymentWebhookResource($result['payment'], $result['duplicate']))
            ->additional(['message' => $result['duplicate'] ? 'Already processed.' : 'Payment processed.'])
            ->response()
            ->setStatusCode(200);
    }
}
