<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Report\TopProductsReportRequest;
use App\Http\Resources\TopProductResource;
use App\Services\ReportService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReportController extends Controller
{
    public function topProducts(TopProductsReportRequest $request, ReportService $reports): AnonymousResourceCollection
    {
        $from = $request->from();
        $to = $request->to();

        return TopProductResource::collection($reports->topProductsByQuantity($from, $to, 5))
            ->additional(['meta' => [
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'counted_statuses' => array_map(fn (OrderStatus $s) => $s->value, OrderStatus::sold()),
                'limit' => 5,
            ]]);
    }
}
