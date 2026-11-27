<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class OrderService
{
    /**
     * Admins see every order; customers only their own.
     *
     * @param  array{status?: string, per_page?: int}  $filters
     */
    public function list(User $user, array $filters): LengthAwarePaginator
    {
        return Order::query()
            ->with('items')
            ->when(! $user->isAdmin(), fn ($q) => $q->whereBelongsTo($user))
            ->when($user->isAdmin(), fn ($q) => $q->with('user'))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();
    }
}
