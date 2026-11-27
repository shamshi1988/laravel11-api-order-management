<?php

namespace App\Console\Commands;

use App\Actions\Order\CancelOrderAction;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CancelStaleOrders extends Command
{
    protected $signature = 'orders:cancel-stale
                            {--minutes= : Cancel pending orders older than this many minutes (default: config orders.pending_timeout_minutes)}';

    protected $description = 'Cancel unpaid (pending) orders older than N minutes and return their stock';

    public function handle(CancelOrderAction $cancelOrder): int
    {
        $minutes = (int) ($this->option('minutes') ?? config('orders.pending_timeout_minutes', 30));

        if ($minutes < 1) {
            $this->error('--minutes must be a positive integer.');

            return self::INVALID;
        }

        $cutoff = now()->subMinutes($minutes);
        $cancelled = 0;
        $skipped = 0;
        $failed = 0;

        // Uses the orders(status, created_at) index. chunkById is safe while we change status.
        Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('created_at', '<', $cutoff)
            ->select('id')
            ->chunkById(100, function ($orders) use ($cancelOrder, &$cancelled, &$skipped, &$failed) {
                foreach ($orders as $order) {
                    try {
                        // One transaction per order: a failure never undoes other cancellations.
                        $cancelOrder->execute($order) ? $cancelled++ : $skipped++;
                    } catch (Throwable $e) {
                        $failed++;
                        Log::error('Failed to cancel stale order', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        $this->info("Cancelled {$cancelled} stale order(s) older than {$minutes} minute(s); skipped {$skipped}; failed {$failed}.");

        if ($cancelled > 0) {
            Log::info('Stale pending orders cancelled', compact('cancelled', 'skipped', 'failed', 'minutes'));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
