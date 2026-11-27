<?php

namespace App\Jobs;

use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * ShouldQueueAfterCommit: never pushed if the surrounding transaction rolls back,
 * and the worker can never pick it up before the order row is committed.
 */
class SendOrderConfirmationEmail implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Total attempts before the job is marked as failed. */
    public int $tries = 3;

    /** Seconds to wait before retry #1, #2 (exponential-ish back-off). */
    public array $backoff = [10, 30];

    public int $timeout = 30;

    public function __construct(public readonly Order $order)
    {
    }

    public function handle(): void
    {
        $order = $this->order->loadMissing(['items', 'user']);

        Mail::to($order->user)->send(new OrderConfirmationMail($order));
    }

    /**
     * Called once all 3 attempts are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('Order confirmation email permanently failed', [
            'order_id' => $this->order->id,
            'error' => $exception?->getMessage(),
        ]);
    }
}
