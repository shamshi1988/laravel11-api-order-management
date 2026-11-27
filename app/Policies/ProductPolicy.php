<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return true; // customers get a filtered (active-only) list in ProductService
    }

    public function view(User $user, Product $product): Response
    {
        // Hide inactive products from customers entirely (404, not 403)
        return $user->isAdmin() || $product->isActive()
            ? Response::allow()
            : Response::denyAsNotFound('Resource not found.');
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Product $product): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->isAdmin();
    }
}
