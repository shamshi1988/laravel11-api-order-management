<?php

namespace Database\Seeders;

use App\Actions\Order\PlaceOrderAction;
use App\Enums\OrderStatus;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Creates historic orders through the real PlaceOrderAction (so stock stays
 * consistent), then marks them paid/shipped and back-dates them across the last
 * 30 days, giving the sales report something to show.
 */
class OrderSeeder extends Seeder
{
    public function run(PlaceOrderAction $placeOrder): void
    {
        $customers = User::where('role', 'customer')->get();
        $products = Product::active()->where('stock_quantity', '>=', 5)->get();

        if ($customers->isEmpty() || $products->count() < 3) {
            return;
        }

        foreach (range(1, 25) as $_) {
            $items = $products->random(fake()->numberBetween(1, 3))
                ->map(fn (Product $p) => ['product_id' => $p->id, 'quantity' => fake()->numberBetween(1, 2)])
                ->values()
                ->all();

            $order = $placeOrder->execute($customers->random(), $items);

            $createdAt = now()->subDays(fake()->numberBetween(1, 30))->subMinutes(fake()->numberBetween(0, 1440));
            $status = fake()->randomElement([OrderStatus::Paid, OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Cancelled]);

            // Cancelled orders give their stock back, like the real cancel flow
            if ($status === OrderStatus::Cancelled) {
                foreach ($order->items as $item) {
                    Product::whereKey($item->product_id)->increment('stock_quantity', $item->quantity);
                }
            }

            $order->forceFill([
                'status' => $status,
                'paid_at' => $status === OrderStatus::Cancelled ? null : $createdAt->copy()->addMinutes(5),
                'cancelled_at' => $status === OrderStatus::Cancelled ? $createdAt->copy()->addMinutes(30) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();
        }
    }
}
