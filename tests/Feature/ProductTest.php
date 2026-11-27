<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        return Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function actingAsCustomer(): User
    {
        return Sanctum::actingAs(User::factory()->customer()->create());
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Desk Lamp',
            'sku' => 'LAMP-001',
            'price' => 19.99,
            'stock_quantity' => 10,
            'status' => 'active',
        ], $overrides);
    }

    public function test_guest_cannot_list_products(): void
    {
        $this->getJson('/api/products')->assertUnauthorized();
    }

    public function test_admin_can_create_product(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/products', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('data.sku', 'LAMP-001')
            ->assertJsonPath('data.price', '19.99')
            ->assertJsonPath('data.stock_quantity', 10);

        $this->assertDatabaseHas('products', ['sku' => 'LAMP-001']);
    }

    public function test_sku_must_be_unique_even_against_soft_deleted_products(): void
    {
        $this->actingAsAdmin();
        Product::factory()->create(['sku' => 'LAMP-001'])->delete();

        $this->postJson('/api/products', $this->validPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');
    }

    public function test_create_validates_input(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/products', ['price' => -1, 'stock_quantity' => 'x', 'status' => 'bogus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'sku', 'price', 'stock_quantity', 'status']);
    }

    public function test_admin_can_update_product(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create(['sku' => 'OLD-1']);

        $this->patchJson("/api/products/{$product->id}", ['price' => 42.5, 'status' => 'inactive', 'sku' => 'OLD-1'])
            ->assertOk()
            ->assertJsonPath('data.price', '42.50')
            ->assertJsonPath('data.status', 'inactive');
    }

    public function test_admin_can_soft_delete_product(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();

        $this->deleteJson("/api/products/{$product->id}")->assertNoContent();

        $this->assertSoftDeleted($product);
        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    public function test_admin_list_includes_inactive_and_can_filter_by_status(): void
    {
        $this->actingAsAdmin();
        Product::factory()->count(2)->create();
        Product::factory()->inactive()->count(3)->create();

        $this->getJson('/api/products')->assertOk()->assertJsonPath('meta.total', 5);
        $this->getJson('/api/products?status=inactive')->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_customer_cannot_create_update_or_delete_products(): void
    {
        $this->actingAsCustomer();
        $product = Product::factory()->create();

        $this->postJson('/api/products', $this->validPayload())->assertForbidden();
        $this->patchJson("/api/products/{$product->id}", ['price' => 1])->assertForbidden();
        $this->deleteJson("/api/products/{$product->id}")->assertForbidden();

        $this->assertNotSoftDeleted($product);
    }

    public function test_customer_only_sees_active_products_even_with_status_filter(): void
    {
        $this->actingAsCustomer();
        Product::factory()->count(2)->create();
        Product::factory()->inactive()->count(3)->create();
        Product::factory()->create()->delete();

        $this->getJson('/api/products?status=inactive')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonMissing(['status' => 'inactive']);
    }

    public function test_customer_cannot_view_inactive_product(): void
    {
        $this->actingAsCustomer();
        $product = Product::factory()->inactive()->create();

        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    public function test_listing_is_paginated(): void
    {
        $this->actingAsCustomer();
        Product::factory()->count(25)->create();

        $this->getJson('/api/products?per_page=10&page=2')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 25)
            ->assertJsonStructure(['data', 'links', 'meta']);
    }

    public function test_customer_can_search_by_name_or_sku(): void
    {
        $this->actingAsCustomer();
        Product::factory()->create(['name' => 'Blue Coffee Mug', 'sku' => 'MUG-100']);
        Product::factory()->create(['name' => 'Tea Pot', 'sku' => 'POT-200']);
        Product::factory()->inactive()->create(['name' => 'Old Coffee Grinder', 'sku' => 'GRN-300']);

        $this->getJson('/api/products?search=coffee')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sku', 'MUG-100');

        $this->getJson('/api/products?search=POT-2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Tea Pot');
    }
}
