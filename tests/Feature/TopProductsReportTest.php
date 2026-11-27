<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TopProductsReportTest extends TestCase
{
    use RefreshDatabase;

    private const URI = '/api/reports/top-products';

    /**
     * Create an order with the given [Product, qty] lines.
     */
    private function order(OrderStatus $status, string $createdAt, array $lines): Order
    {
        $order = Order::factory()->status($status)->create(['created_at' => Carbon::parse($createdAt)]);

        foreach ($lines as [$product, $qty]) {
            OrderItem::factory()->for($order)->forProduct($product, $qty)->create();
        }

        return $order;
    }

    public function test_returns_top_five_products_by_quantity_sold_in_range(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $p = Product::factory()->count(7)->create(['price' => '10.00'])->values();

        // In range, sold (paid/shipped)
        $this->order(OrderStatus::Paid, '2026-11-10 10:00', [[$p[0], 10], [$p[1], 2]]);
        $this->order(OrderStatus::Shipped, '2026-11-11 10:00', [[$p[0], 5], [$p[2], 8]]);
        $this->order(OrderStatus::Paid, '2026-11-12 23:59:59', [[$p[3], 7], [$p[4], 6], [$p[5], 1], [$p[6], 4]]);
        $this->order(OrderStatus::Paid, '2026-11-12 08:00', [[$p[1], 3]]);

        // Excluded: pending / cancelled / outside range
        $this->order(OrderStatus::Pending, '2026-11-10 10:00', [[$p[5], 100]]);
        $this->order(OrderStatus::Cancelled, '2026-11-10 10:00', [[$p[6], 100]]);
        $this->order(OrderStatus::Paid, '2026-11-09 23:59:59', [[$p[5], 100]]);
        $this->order(OrderStatus::Paid, '2026-11-13 00:00:00', [[$p[6], 100]]);

        $response = $this->getJson(self::URI.'?from=2026-11-10&to=2026-11-12')->assertOk();

        $response->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.product_id', $p[0]->id)
            ->assertJsonPath('data.0.quantity_sold', 15)
            ->assertJsonPath('data.0.orders_count', 2)
            ->assertJsonPath('data.0.revenue', '150.00')
            ->assertJsonPath('meta.counted_statuses', ['paid', 'shipped']);

        $this->assertSame(
            [[$p[0]->id, 15], [$p[2]->id, 8], [$p[3]->id, 7], [$p[4]->id, 6], [$p[1]->id, 5]],
            collect($response->json('data'))->map(fn ($r) => [$r['product_id'], $r['quantity_sold']])->all()
        );
    }

    public function test_report_runs_in_a_single_query_regardless_of_data_size(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $products = Product::factory()->count(10)->create();
        foreach (range(1, 20) as $i) {
            $this->order(OrderStatus::Paid, '2026-11-10 10:00', [[$products->random(), $i]]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::URI.'?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonCount(5, 'data');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries, 'Report must be served by exactly one SQL query (no N+1).');
        $this->assertStringContainsString('group by', strtolower($queries[0]['query']));
    }

    public function test_soft_deleted_products_are_still_reported(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->create();
        $this->order(OrderStatus::Paid, '2026-11-10 10:00', [[$product, 3]]);
        $product->delete();

        $this->getJson(self::URI.'?from=2026-11-10&to=2026-11-10')
            ->assertOk()
            ->assertJsonPath('data.0.product_id', $product->id)
            ->assertJsonPath('data.0.quantity_sold', 3);
    }

    public function test_empty_range_returns_empty_list(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI.'?from=2020-01-01&to=2020-01-31')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_customer_cannot_access_report(): void
    {
        Sanctum::actingAs(User::factory()->customer()->create());

        $this->getJson(self::URI.'?from=2026-11-01&to=2026-11-30')->assertForbidden();
    }

    public function test_guest_cannot_access_report(): void
    {
        $this->getJson(self::URI.'?from=2026-11-01&to=2026-11-30')->assertUnauthorized();
    }

    public function test_date_range_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI)->assertStatus(422)->assertJsonValidationErrors(['from', 'to']);

        $this->getJson(self::URI.'?from=2026-11-30&to=2026-11-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->getJson(self::URI.'?from=30-11-2026&to=2026-11-31')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from', 'to']);
    }
}
