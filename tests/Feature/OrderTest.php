<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_placing_an_order_reduces_stock_and_snapshots_prices(): void
    {
        $customer = Sanctum::actingAs(User::factory()->customer()->create());
        $mouse = Product::factory()->withStock(10)->create(['price' => '25.99']);
        $hub = Product::factory()->withStock(5)->create(['price' => '39.00']);

        $response = $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $mouse->id, 'quantity' => 3],
                ['product_id' => $hub->id, 'quantity' => 2],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total', '155.97') // 3*25.99 + 2*39.00
            ->assertJsonCount(2, 'data.items');

        $this->assertSame(7, $mouse->fresh()->stock_quantity);
        $this->assertSame(3, $hub->fresh()->stock_quantity);

        $order = Order::firstOrFail();
        $this->assertSame($customer->id, $order->user_id);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_id' => $mouse->id,
            'unit_price' => '25.99',
            'quantity' => 3,
            'line_total' => '77.97',
        ]);

        // Later price changes must not affect the stored order
        $mouse->update(['price' => '99.99']);
        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.total', '155.97')
            ->assertJsonPath('data.items.0.unit_price', '25.99');
    }

    public function test_ordering_more_than_stock_fails_with_422_and_changes_nothing(): void
    {
        Sanctum::actingAs(User::factory()->customer()->create());
        $ok = Product::factory()->withStock(10)->create();
        $scarce = Product::factory()->withStock(2)->create();

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $ok->id, 'quantity' => 1],
                ['product_id' => $scarce->id, 'quantity' => 3],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.1.quantity');

        // Whole transaction rolled back
        $this->assertSame(10, $ok->fresh()->stock_quantity);
        $this->assertSame(2, $scarce->fresh()->stock_quantity);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_cannot_order_inactive_deleted_or_unknown_products(): void
    {
        Sanctum::actingAs(User::factory()->customer()->create());
        $inactive = Product::factory()->inactive()->withStock(5)->create();
        $deleted = Product::factory()->withStock(5)->create();
        $deleted->delete();

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $inactive->id, 'quantity' => 1],
                ['product_id' => $deleted->id, 'quantity' => 1],
                ['product_id' => 999999, 'quantity' => 1],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id', 'items.1.product_id', 'items.2.product_id']);
    }

    public function test_order_payload_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->customer()->create());
        $product = Product::factory()->create();

        $this->postJson('/api/orders', ['items' => []])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', ['items' => [
            ['product_id' => $product->id, 'quantity' => 0],
            ['product_id' => $product->id, 'quantity' => 1],
        ]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity', 'items.0.product_id']);
    }

    public function test_admin_cannot_place_orders(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->create();

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertForbidden();
    }

    public function test_customer_cannot_view_another_customers_order(): void
    {
        $owner = User::factory()->customer()->create();
        $order = Order::factory()->for($owner)->create();

        Sanctum::actingAs(User::factory()->customer()->create());

        $this->getJson("/api/orders/{$order->id}")
            ->assertForbidden()
            ->assertJsonStructure(['message']);
    }

    public function test_customer_can_view_own_order_and_admin_can_view_any(): void
    {
        $owner = User::factory()->customer()->create();
        $order = Order::factory()->for($owner)->create();
        OrderItem::factory()->for($order)->create();

        Sanctum::actingAs($owner);
        $this->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('data.id', $order->id);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson("/api/orders/{$order->id}")->assertOk();
    }

    public function test_order_listing_is_scoped_to_the_customer(): void
    {
        $me = User::factory()->customer()->create();
        Order::factory()->for($me)->count(2)->create();
        Order::factory()->count(3)->create(); // other customers

        Sanctum::actingAs($me);
        $this->getJson('/api/orders')->assertOk()->assertJsonPath('meta.total', 2);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/orders')->assertOk()->assertJsonPath('meta.total', 5);
    }
}
