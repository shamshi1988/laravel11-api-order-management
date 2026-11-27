<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URI = '/api/webhooks/payment';

    /**
     * Send the exact raw body that was signed.
     */
    private function sendWebhook(array $payload, ?string $signature = 'auto'): TestResponse
    {
        $body = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($signature === 'auto') {
            $signature = hash_hmac('sha256', $body, config('services.payment.webhook_secret'));
        }
        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', self::URI, [], [], [], $headers, $body);
    }

    private function pendingOrder(string $total = '49.98'): Order
    {
        return Order::factory()->create(['total' => $total]);
    }

    private function payload(Order $order, array $overrides = []): array
    {
        return array_merge([
            'transaction_id' => 'txn_123',
            'order_id' => $order->id,
            'amount' => $order->total,
            'status' => 'succeeded',
        ], $overrides);
    }

    public function test_valid_signed_webhook_marks_the_order_paid(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->payload($order))
            ->assertOk()
            ->assertJsonPath('data.outcome', 'applied')
            ->assertJsonPath('data.order_status', 'paid')
            ->assertJsonPath('data.duplicate', false);

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertDatabaseHas('payments', ['transaction_id' => 'txn_123', 'order_id' => $order->id, 'outcome' => 'applied']);
    }

    public function test_signature_with_sha256_prefix_is_accepted(): void
    {
        $order = $this->pendingOrder();
        $payload = $this->payload($order);
        $sig = 'sha256='.hash_hmac('sha256', json_encode($payload), config('services.payment.webhook_secret'));

        $this->sendWebhook($payload, $sig)->assertOk();
    }

    public function test_wrong_signature_is_rejected_with_401_and_changes_nothing(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->payload($order), hash_hmac('sha256', 'something else', 'wrong-secret'))
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Invalid webhook signature.']);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_missing_signature_is_rejected(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->payload($order), null)->assertUnauthorized();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_tampered_body_is_rejected(): void
    {
        $order = $this->pendingOrder();
        $signedFor = json_encode($this->payload($order, ['amount' => '0.01']));
        $sig = hash_hmac('sha256', $signedFor, config('services.payment.webhook_secret'));

        $this->sendWebhook($this->payload($order), $sig)->assertUnauthorized();
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_webhook_is_rejected_when_secret_is_not_configured(): void
    {
        $order = $this->pendingOrder();
        $payload = $this->payload($order);
        $sig = hash_hmac('sha256', json_encode($payload), '');
        config(['services.payment.webhook_secret' => null]);

        $this->sendWebhook($payload, $sig)->assertStatus(500);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_repeated_webhook_with_same_transaction_id_does_not_change_anything(): void
    {
        $order = $this->pendingOrder();
        $payload = $this->payload($order);

        $this->sendWebhook($payload)->assertOk()->assertJsonPath('data.duplicate', false);

        $order->refresh();
        $paidAt = $order->paid_at;
        $updatedAt = $order->updated_at;
        $paymentSnapshot = \DB::table('payments')->get()->toArray();

        $this->travel(5)->minutes();

        $this->sendWebhook($payload)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed.')
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.order_status', 'paid');

        $order->refresh();
        $this->assertTrue($paidAt->eq($order->paid_at));
        $this->assertTrue($updatedAt->eq($order->updated_at));
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertEquals($paymentSnapshot, \DB::table('payments')->get()->toArray());
    }

    public function test_replayed_transaction_does_not_resurrect_a_later_status_change(): void
    {
        $order = $this->pendingOrder();
        $payload = $this->payload($order);
        $this->sendWebhook($payload)->assertOk();

        $order->forceFill(['status' => OrderStatus::Shipped])->save();

        $this->sendWebhook($payload)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame(OrderStatus::Shipped, $order->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_failed_payment_is_recorded_but_order_stays_pending(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->payload($order, ['status' => 'failed']))
            ->assertOk()
            ->assertJsonPath('data.outcome', 'ignored_failed');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_amount_mismatch_does_not_mark_order_paid(): void
    {
        $order = $this->pendingOrder('49.98');

        $this->sendWebhook($this->payload($order, ['amount' => '10.00']))
            ->assertOk()
            ->assertJsonPath('data.outcome', 'ignored_amount_mismatch');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_cancelled_order_is_not_marked_paid(): void
    {
        $order = Order::factory()->status(OrderStatus::Cancelled)->create(['total' => '20.00']);

        $this->sendWebhook($this->payload($order))
            ->assertOk()
            ->assertJsonPath('data.outcome', 'ignored_not_pending')
            ->assertJsonPath('data.order_status', 'cancelled');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_invalid_payload_returns_422(): void
    {
        $this->sendWebhook(['order_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['transaction_id', 'order_id', 'amount']);
    }
}
