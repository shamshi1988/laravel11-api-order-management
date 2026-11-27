<?php

namespace App\Actions\Order;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class CancelOrderAction
{
    /**
     * Cancel a pending order and put its stock back, atomically.
     *
     * The order row is locked and its status re-checked inside the transaction,
     * so an order that the payment webhook marked "paid" a moment ago is left
     * alone (the webhook locks the same row). Product rows are locked in id order,
     * the same order PlaceOrderAction uses, to avoid deadlocks.
     *
     * @return bool true if the order was cancelled, false if it was no longer pending
     */
    public function execute(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            /** @var Order|null $locked */
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked || ! $locked->status->canTransitionTo(OrderStatus::Cancelled)) {
                return false;
            }

            $quantities = $locked->items()
                ->get(['product_id', 'quantity'])
                ->groupBy('product_id')
                ->map(fn ($items) => (int) $items->sum('quantity'));

            // Restock even soft-deleted products – the units physically exist.
            Product::withTrashed()
                ->whereKey($quantities->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(fn (Product $product) => $product->increment('stock_quantity', $quantities[$product->id]));

            $locked->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
            ])->save();

            $order->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
