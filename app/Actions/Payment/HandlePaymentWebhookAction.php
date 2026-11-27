<?php

namespace App\Actions\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentOutcome;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class HandlePaymentWebhookAction
{
    /**
     * Idempotently record a payment notification and mark the order paid.
     *
     * Idempotency is enforced twice:
     *  1. the order row is locked FOR UPDATE, then we look for an existing
     *     payment with this transaction_id – concurrent duplicates for the same
     *     order are serialised by that lock;
     *  2. payments.transaction_id has a UNIQUE index – the final safety net.
     *
     * @param  array{transaction_id: string, order_id: int, amount: string|float, status?: string}  $data
     * @param  array<string, mixed>  $payload  raw webhook body, stored for auditing
     * @return array{payment: Payment, duplicate: bool}
     */
    public function execute(array $data, array $payload): array
    {
        try {
            return DB::transaction(function () use ($data, $payload) {
                /** @var Order $order */
                $order = Order::whereKey($data['order_id'])->lockForUpdate()->firstOrFail();

                $existing = Payment::where('transaction_id', $data['transaction_id'])->first();
                if ($existing) {
                    return ['payment' => $existing->setRelation('order', $order), 'duplicate' => true];
                }

                $status = $data['status'] ?? 'succeeded';
                $outcome = $this->decide($order, $status, $data['amount']);

                $payment = $order->payments()->create([
                    'transaction_id' => $data['transaction_id'],
                    'amount' => Money::fromCents(Money::toCents($data['amount'])),
                    'status' => $status,
                    'outcome' => $outcome,
                    'payload' => $payload,
                ]);

                if ($outcome === PaymentOutcome::Applied) {
                    $order->forceFill(['status' => OrderStatus::Paid, 'paid_at' => now()])->save();
                }

                return ['payment' => $payment->setRelation('order', $order), 'duplicate' => false];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request recorded this transaction_id first.
            $payment = Payment::with('order')->where('transaction_id', $data['transaction_id'])->firstOrFail();

            return ['payment' => $payment, 'duplicate' => true];
        }
    }

    private function decide(Order $order, string $status, string|float|int $amount): PaymentOutcome
    {
        return match (true) {
            $status !== 'succeeded' => PaymentOutcome::IgnoredFailedPayment,
            ! $order->status->canTransitionTo(OrderStatus::Paid) => PaymentOutcome::IgnoredOrderNotPending,
            Money::toCents($amount) !== Money::toCents($order->total) => PaymentOutcome::IgnoredAmountMismatch,
            default => PaymentOutcome::Applied,
        };
    }
}
