<?php

namespace App\Actions\Order;

use App\Enums\OrderStatus;
use App\Jobs\SendOrderConfirmationEmail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlaceOrderAction
{
    /**
     * Place an order atomically.
     *
     * All requested product rows are locked with SELECT ... FOR UPDATE inside one
     * transaction, so two customers racing for the last unit are serialised: the
     * second one waits for the first to commit, then sees the reduced stock and fails.
     * Rows are locked in primary-key order to avoid deadlocks between concurrent orders.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     *
     * @throws ValidationException (422) when a product is unavailable or stock is insufficient
     */
    public function execute(User $customer, array $items): Order
    {
        $requested = $this->normalise($items);
        $indexOf = $this->originalIndexes($items);

        return DB::transaction(function () use ($customer, $requested, $indexOf) {
            /** @var Collection<int, Product> $products */
            $products = Product::query()
                ->whereIn('id', $requested->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $this->assertAvailable($requested, $products, $indexOf);

            $lines = [];
            $totalCents = 0;

            foreach ($requested as $productId => $quantity) {
                $product = $products[$productId];

                $lineCents = Money::toCents($product->price) * $quantity;
                $totalCents += $lineCents;

                $lines[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_sku' => $product->sku,
                    'unit_price' => $product->price,
                    'quantity' => $quantity,
                    'line_total' => Money::fromCents($lineCents),
                ];

                $product->decrement('stock_quantity', $quantity);
            }

            $order = $customer->orders()->create([
                'status' => OrderStatus::Pending,
                'total' => Money::fromCents($totalCents),
            ]);

            $order->items()->createMany($lines);

            // Queued only once the transaction commits (ShouldQueueAfterCommit).
            SendOrderConfirmationEmail::dispatch($order);

            return $order->load('items');
        });
    }

    /**
     * Merge duplicate product lines: [product_id => total quantity], sorted by id.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return Collection<int, int>
     */
    private function normalise(array $items): Collection
    {
        return collect($items)
            ->groupBy(fn ($item) => (int) $item['product_id'])
            ->map(fn ($lines) => (int) $lines->sum('quantity'))
            ->sortKeys();
    }

    /**
     * product_id => position in the client's payload, so errors point at "items.N".
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return array<int, int>
     */
    private function originalIndexes(array $items): array
    {
        $indexes = [];

        foreach (array_values($items) as $i => $item) {
            $indexes[(int) $item['product_id']] ??= $i;
        }

        return $indexes;
    }

    /**
     * @param  Collection<int, int>  $requested
     * @param  Collection<int, Product>  $products
     * @param  array<int, int>  $indexOf
     */
    private function assertAvailable(Collection $requested, Collection $products, array $indexOf): void
    {
        $errors = [];

        foreach ($requested as $productId => $quantity) {
            $product = $products->get($productId);
            $index = $indexOf[$productId];

            if (! $product || ! $product->isActive()) {
                $errors["items.{$index}.product_id"][] = "Product #{$productId} is not available.";
            } elseif ($product->stock_quantity < $quantity) {
                $errors["items.{$index}.quantity"][] = sprintf(
                    'Insufficient stock for "%s" (SKU %s): requested %d, available %d.',
                    $product->name, $product->sku, $quantity, $product->stock_quantity
                );
            }
        }

        if ($errors !== []) {
            // Thrown inside the transaction => rolled back, locks released.
            throw ValidationException::withMessages($errors);
        }
    }
}
