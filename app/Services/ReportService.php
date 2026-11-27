<?php

namespace App\Services;

use App\Enums\OrderStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportService
{
    /**
     * Top N products by quantity sold in [from, to], in ONE aggregate query.
     *
     * Only orders that represent a real sale count (paid, shipped); pending and
     * cancelled orders are excluded. Name/SKU come from the products table
     * (soft-deleted products are still reported, since they were sold).
     *
     * SELECT p.id, p.name, p.sku, SUM(oi.quantity), SUM(oi.line_total), COUNT(DISTINCT oi.order_id)
     * FROM order_items oi
     * JOIN orders o   ON o.id = oi.order_id
     * JOIN products p ON p.id = oi.product_id
     * WHERE o.status IN ('paid','shipped') AND o.created_at BETWEEN ? AND ?
     * GROUP BY p.id, p.name, p.sku
     * ORDER BY quantity_sold DESC, p.id ASC
     * LIMIT 5
     *
     * @return Collection<int, object{product_id:int, name:string, sku:string, quantity_sold:int|string, revenue:string, orders_count:int|string}>
     */
    public function topProductsByQuantity(Carbon $from, Carbon $to, int $limit = 5): Collection
    {
        $soldStatuses = array_map(fn (OrderStatus $s) => $s->value, OrderStatus::sold());

        return DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->whereIn('o.status', $soldStatuses)
            ->whereBetween('o.created_at', [$from, $to])
            ->groupBy('p.id', 'p.name', 'p.sku')
            ->orderByDesc('quantity_sold')
            ->orderBy('p.id')
            ->limit($limit)
            ->get([
                'p.id as product_id',
                'p.name',
                'p.sku',
                DB::raw('SUM(oi.quantity) as quantity_sold'),
                DB::raw('SUM(oi.line_total) as revenue'),
                DB::raw('COUNT(DISTINCT oi.order_id) as orders_count'),
            ]);
    }
}
