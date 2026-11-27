<?php

namespace Tests\Feature;

use App\Actions\Order\PlaceOrderAction;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Real race: two OS processes, two MySQL connections, one unit of stock.
 *
 * Uses DatabaseTruncation (not RefreshDatabase) because the forked processes
 * need to see committed rows through their own connections.
 */
class ConcurrentOrderTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        // Leave the DB empty for RefreshDatabase-based tests that run afterwards.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    public function test_two_customers_ordering_the_last_item_simultaneously_only_one_succeeds(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions are required for the concurrency test.');
        }

        $product = Product::factory()->withStock(1)->create();
        $customers = User::factory()->customer()->count(2)->create();

        $resultDir = storage_path('framework/testing/race-'.uniqid());
        @mkdir($resultDir, 0777, true);
        $startAt = microtime(true) + 1.0; // common start line for both children

        // Never share a socket with children.
        DB::disconnect();

        $pids = [];
        foreach ($customers as $i => $customer) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                // ---- child ----
                DB::purge();
                time_sleep_until($startAt);

                try {
                    app(PlaceOrderAction::class)->execute($customer, [
                        ['product_id' => $product->id, 'quantity' => 1],
                    ]);
                    $result = 'ok';
                } catch (ValidationException) {
                    $result = 'out_of_stock';
                } catch (\Throwable $e) {
                    $result = 'error: '.$e->getMessage();
                }

                file_put_contents("{$resultDir}/{$i}", $result);
                DB::disconnect();
                // Hard exit so PHPUnit shutdown handlers don't run in the child.
                posix_kill(getmypid(), SIGKILL);
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        DB::reconnect();

        $results = array_map(fn ($f) => file_get_contents($f), glob("{$resultDir}/*"));
        array_map('unlink', glob("{$resultDir}/*"));
        @rmdir($resultDir);

        sort($results);
        $this->assertSame(['ok', 'out_of_stock'], $results);
        $this->assertSame(0, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('orders', 1);
    }
}
