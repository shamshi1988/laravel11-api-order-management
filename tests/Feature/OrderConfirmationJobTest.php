<?php

namespace Tests\Feature;

use App\Actions\Order\PlaceOrderAction;
use App\Jobs\SendOrderConfirmationEmail;
use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class OrderConfirmationJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_placing_an_order_dispatches_the_confirmation_job(): void
    {
        Queue::fake();
        $customer = Sanctum::actingAs(User::factory()->customer()->create());
        $product = Product::factory()->withStock(5)->create();

        $orderId = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertCreated()
            ->json('data.id');

        Queue::assertPushed(SendOrderConfirmationEmail::class, 1);
        Queue::assertPushed(fn (SendOrderConfirmationEmail $job) => $job->order->id === $orderId
            && $job->order->user_id === $customer->id);
    }

    public function test_no_job_is_dispatched_when_the_order_fails(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->customer()->create());
        $product = Product::factory()->withStock(1)->create();

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_job_is_configured_to_retry_three_times_after_commit(): void
    {
        $job = new SendOrderConfirmationEmail(Order::factory()->make());

        $this->assertSame(3, $job->tries);
        $this->assertNotEmpty($job->backoff);
        $this->assertInstanceOf(ShouldQueueAfterCommit::class, $job);
    }

    public function test_job_sends_the_confirmation_mail_to_the_customer(): void
    {
        Mail::fake();
        $customer = User::factory()->customer()->create();
        $order = app(PlaceOrderAction::class)->execute($customer, [
            ['product_id' => Product::factory()->withStock(3)->create(['price' => '10.00'])->id, 'quantity' => 2],
        ]);

        // QUEUE_CONNECTION=sync in tests, so the job already ran during execute()
        Mail::assertSent(OrderConfirmationMail::class, fn (OrderConfirmationMail $mail) => $mail->hasTo($customer->email)
            && $mail->order->is($order));
    }

    public function test_mail_renders_order_lines_and_total(): void
    {
        $order = Order::factory()->create(['total' => '20.00']);
        OrderItem::factory()->for($order)->create([
            'product_name' => 'Desk Lamp', 'product_sku' => 'LAMP-1',
            'unit_price' => '10.00', 'quantity' => 2, 'line_total' => '20.00',
        ]);

        $html = (new OrderConfirmationMail($order->load('items', 'user')))->render();

        $this->assertStringContainsString("Order #{$order->id}", (new OrderConfirmationMail($order))->envelope()->subject);
        $this->assertStringContainsString('Desk Lamp', $html);
        $this->assertStringContainsString('20.00', $html);
    }

    public function test_failed_handler_logs_after_retries_are_exhausted(): void
    {
        Log::spy();
        $order = Order::factory()->create();

        (new SendOrderConfirmationEmail($order))->failed(new RuntimeException('SMTP down'));

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn ($message, $context) => $context['order_id'] === $order->id && $context['error'] === 'SMTP down'
        );
    }

    public function test_job_is_attempted_three_times_on_the_real_queue_then_marked_failed(): void
    {
        config(['queue.default' => 'database']);
        $order = Order::factory()->create();

        $attempts = 0;
        Mail::shouldReceive('to')->andReturnUsing(function () use (&$attempts) {
            $attempts++;
            throw new RuntimeException('SMTP down');
        });

        SendOrderConfirmationEmail::dispatch($order);
        $this->assertDatabaseCount('jobs', 1);

        // Run the worker 3 times, jumping past the back-off delay each time.
        foreach (range(1, 3) as $_) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
            $this->travel(1)->minutes();
        }

        $this->assertSame(3, $attempts);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }
}
