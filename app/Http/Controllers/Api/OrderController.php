<?php

namespace App\Http\Controllers\Api;

use App\Actions\Order\PlaceOrderAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\ListOrdersRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class OrderController extends Controller
{
    public function index(ListOrdersRequest $request, OrderService $orders): AnonymousResourceCollection
    {
        return OrderResource::collection($orders->list($request->user(), $request->validated()));
    }

    public function store(StoreOrderRequest $request, PlaceOrderAction $placeOrder): JsonResponse
    {
        $order = $placeOrder->execute($request->user(), $request->validated('items'));

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Order $order): OrderResource
    {
        return new OrderResource($order->load('items'));
    }
}
