<?php

namespace Tests\Feature;

use App\Actions\Order\CancelOrderAction;
use App\Actions\Order\PlaceOrderAction;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CancelStaleOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // don't send confirmation mails while placing orders
    }

    /**
     * Place a real order (stock is reduced), then age it.
     */
    private function placeOrder(array $lines, int $minutesAgo): Order
    {
        $order = app(PlaceOrderAction::class)->execute(
            User::factory()->customer()->create(),
            collect($lines)->map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1]])->all()
        );

        $order->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $order;
    }

    public function test_cancels_pending_orders_older_than_30_minutes_and_restores_stock(): void
    {
        $a = Product::factory()->withStock(10)->create();
        $b = Product::factory()->withStock(5)->create();
        $stale = $this->placeOrder([[$a, 3], [$b, 2]], 31);

        $this->assertSame(7, $a->fresh()->stock_quantity);
        $this->assertSame(3, $b->fresh()->stock_quantity);

        $this->artisan('orders:cancel-stale')
            ->expectsOutputToContain('Cancelled 1 stale order(s)')
            ->assertSuccessful();

        $stale->refresh();
        $this->assertSame(OrderStatus::Cancelled, $stale->status);
        $this->assertNotNull($stale->cancelled_at);
        $this->assertSame(10, $a->fresh()->stock_quantity);
        $this->assertSame(5, $b->fresh()->stock_quantity);
    }

    public function test_leaves_recent_pending_and_non_pending_orders_untouched(): void
    {
        $product = Product::factory()->withStock(100)->create();
        $fresh = $this->placeOrder([[$product, 1]], 29);
        $paid = $this->placeOrder([[$product, 1]], 120);
        $shipped = $this->placeOrder([[$product, 1]], 120);
        $paid->forceFill(['status' => OrderStatus::Paid])->save();
        $shipped->forceFill(['status' => OrderStatus::Shipped])->save();

        $this->artisan('orders:cancel-stale')->assertSuccessful();

        $this->assertSame(OrderStatus::Pending, $fresh->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
        $this->assertSame(OrderStatus::Shipped, $shipped->fresh()->status);
        $this->assertSame(97, $product->fresh()->stock_quantity);
    }

    public function test_running_twice_does_not_restock_twice(): void
    {
        $product = Product::factory()->withStock(10)->create();
        $this->placeOrder([[$product, 4]], 45);

        $this->artisan('orders:cancel-stale')->assertSuccessful();
        $this->artisan('orders:cancel-stale')->expectsOutputToContain('Cancelled 0 stale order(s)')->assertSuccessful();

        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_order_paid_after_being_selected_is_not_cancelled(): void
    {
        $product = Product::factory()->withStock(10)->create();
        $order = $this->placeOrder([[$product, 2]], 60);

        // Simulate the webhook winning the race: the in-memory copy still says "pending"
        Order::whereKey($order->id)->update(['status' => OrderStatus::Paid->value]);

        $this->assertFalse(app(CancelOrderAction::class)->execute($order));
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame(8, $product->fresh()->stock_quantity);
    }

    public function test_stock_is_restored_for_soft_deleted_products(): void
    {
        $product = Product::factory()->withStock(5)->create();
        $this->placeOrder([[$product, 5]], 31);
        $product->delete();

        $this->artisan('orders:cancel-stale')->assertSuccessful();

        $this->assertSame(5, Product::withTrashed()->find($product->id)->stock_quantity);
    }

    public function test_minutes_option_overrides_the_default(): void
    {
        $product = Product::factory()->withStock(10)->create();
        $order = $this->placeOrder([[$product, 1]], 10);

        $this->artisan('orders:cancel-stale', ['--minutes' => 5])->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_command_is_registered_in_the_scheduler_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e) => str_contains($e->command ?? '', 'orders:cancel-stale'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }
}
