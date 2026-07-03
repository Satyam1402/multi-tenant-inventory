<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return auth()->login($user);
    }

    private function authHeader(string $token): array
    {
        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401)->assertJson(['success' => false]);
    }

    public function test_admin_can_create_product(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/products', [
            'name' => 'Laptop',
            'sku' => 'LAP-100',
            'price' => 999.99,
            'stock' => 10,
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.sku', 'LAP-100')
            ->assertJsonPath('data.status', true); // DB default applied and reflected via fresh model.

        $this->assertDatabaseHas('products', ['sku' => 'LAP-100', 'tenant_id' => $tenant->id]);
    }

    public function test_staff_cannot_create_product(): void
    {
        $tenant = Tenant::factory()->create();
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/products', [
            'name' => 'Laptop',
            'sku' => 'LAP-100',
            'price' => 999.99,
            'stock' => 10,
        ]);

        $response->assertStatus(403)->assertJson(['success' => false]);
    }

    public function test_product_creation_validates_required_fields(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/products', []);

        $response->assertStatus(422)->assertJsonValidationErrors(['name', 'sku', 'price', 'stock']);
    }

    public function test_sku_must_be_unique_within_the_same_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        Product::factory()->for($tenant)->create(['sku' => 'DUP-001']);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/products', [
            'name' => 'Another Product',
            'sku' => 'DUP-001',
            'price' => 10,
            'stock' => 5,
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('sku');
    }

    public function test_same_sku_is_allowed_across_different_tenants(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        Product::factory()->for($tenantA)->create(['sku' => 'SHARED-SKU']);

        $adminB = User::factory()->for($tenantB)->admin()->create();
        $token = $this->tokenFor($adminB);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/products', [
            'name' => 'Product B',
            'sku' => 'SHARED-SKU',
            'price' => 10,
            'stock' => 5,
        ]);

        $response->assertStatus(201);
    }

    public function test_product_list_is_scoped_to_the_current_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        Product::factory()->for($tenantA)->count(2)->create();
        Product::factory()->for($tenantB)->count(3)->create();

        $userA = User::factory()->for($tenantA)->staff()->create();
        $token = $this->tokenFor($userA);

        $response = $this->withHeaders($this->authHeader($token))->getJson('/api/v1/products');

        $response->assertStatus(200)->assertJsonCount(2, 'data.products');
    }

    public function test_cannot_view_another_tenants_product(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $productB = Product::factory()->for($tenantB)->create();

        $userA = User::factory()->for($tenantA)->staff()->create();
        $token = $this->tokenFor($userA);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/v1/products/{$productB->id}")
            ->assertStatus(404);
    }

    public function test_admin_can_update_product(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))
            ->putJson("/api/v1/products/{$product->id}", ['price' => 250]);

        $response->assertStatus(200)->assertJsonPath('data.price', 250);
    }

    public function test_cannot_update_another_tenants_product(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $productB = Product::factory()->for($tenantB)->create();

        $adminA = User::factory()->for($tenantA)->admin()->create();
        $token = $this->tokenFor($adminA);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/v1/products/{$productB->id}", ['price' => 1])
            ->assertStatus(404);
    }

    public function test_admin_can_delete_product(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create();
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $this->withHeaders($this->authHeader($token))
            ->deleteJson("/api/v1/products/{$product->id}")
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_staff_cannot_delete_product(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create();
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $this->withHeaders($this->authHeader($token))
            ->deleteJson("/api/v1/products/{$product->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_products_can_be_filtered_by_name_and_price_range(): void
    {
        $tenant = Tenant::factory()->create();
        Product::factory()->for($tenant)->create(['name' => 'Gaming Laptop', 'price' => 1500]);
        Product::factory()->for($tenant)->create(['name' => 'Office Laptop', 'price' => 500]);
        Product::factory()->for($tenant)->create(['name' => 'Mouse', 'price' => 20]);

        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/v1/products?name=Laptop&min_price=1000');

        $response->assertStatus(200)->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.name', 'Gaming Laptop');
    }

    public function test_products_can_be_sorted_by_price_descending(): void
    {
        $tenant = Tenant::factory()->create();
        Product::factory()->for($tenant)->create(['name' => 'Cheap', 'price' => 10]);
        Product::factory()->for($tenant)->create(['name' => 'Expensive', 'price' => 999]);

        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/v1/products?sort=price&direction=desc');

        $response->assertStatus(200)->assertJsonPath('data.products.0.name', 'Expensive');
    }

    public function test_products_are_paginated(): void
    {
        $tenant = Tenant::factory()->create();
        Product::factory()->for($tenant)->count(5)->create();

        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/v1/products?per_page=2');

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.pagination.total', 5)
            ->assertJsonPath('data.pagination.last_page', 3);
    }
}
