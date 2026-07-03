<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Don't actually sleep between shipping retries in tests.
        config(['services.shipping.retry_delay_ms' => 0]);
    }

    private function tokenFor(User $user): string
    {
        return auth()->login($user);
    }

    private function authHeader(string $token): array
    {
        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_staff_can_create_order_and_stock_is_deducted(): void
    {
        Http::fake(['*' => Http::response(['id' => 'ship_1'], 200)]);

        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100, 'stock' => 10]);
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.status', 'Pending')
            ->assertJsonPath('data.total', 300);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 7]);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'old_stock' => 10,
            'new_stock' => 7,
            'change_type' => 'OUT',
        ]);
    }

    public function test_order_creation_fails_for_product_belonging_to_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $productB = Product::factory()->for($tenantB)->create(['stock' => 10]);

        $staffA = User::factory()->for($tenantA)->staff()->create();
        $token = $this->tokenFor($staffA);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $productB->id, 'quantity' => 1]],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');
        $this->assertDatabaseHas('products', ['id' => $productB->id, 'stock' => 10]);
    }

    public function test_order_creation_fails_when_stock_is_insufficient(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 2]);
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ]);

        $response->assertStatus(422)->assertJson(['success' => false]);

        // Nothing should have been persisted - the whole transaction rolled back.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 2]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_quantity_must_be_greater_than_zero(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $response = $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 0]],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');
    }

    public function test_order_list_is_scoped_to_the_current_tenant(): void
    {
        Http::fake();

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $productA = Product::factory()->for($tenantA)->create(['stock' => 10]);
        $productB = Product::factory()->for($tenantB)->create(['stock' => 10]);

        $staffA = User::factory()->for($tenantA)->staff()->create();
        $staffB = User::factory()->for($tenantB)->staff()->create();

        $this->withHeaders($this->authHeader($this->tokenFor($staffA)))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $productA->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $this->withHeaders($this->authHeader($this->tokenFor($staffB)))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $productB->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $response = $this->withHeaders($this->authHeader($this->tokenFor($staffA)))->getJson('/api/v1/orders');

        $response->assertStatus(200)->assertJsonCount(1, 'data.orders');
    }

    public function test_cannot_view_another_tenants_order(): void
    {
        Http::fake();

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $productB = Product::factory()->for($tenantB)->create(['stock' => 10]);
        $staffB = User::factory()->for($tenantB)->staff()->create();

        $orderResponse = $this->withHeaders($this->authHeader($this->tokenFor($staffB)))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $productB->id, 'quantity' => 1]]]);
        $orderId = $orderResponse->json('data.id');

        $staffA = User::factory()->for($tenantA)->staff()->create();

        $this->withHeaders($this->authHeader($this->tokenFor($staffA)))
            ->getJson("/api/v1/orders/{$orderId}")
            ->assertStatus(404);
    }

    public function test_admin_can_confirm_pending_order_and_shipping_success_is_recorded(): void
    {
        Http::fake(['*' => Http::response(['id' => 'ship_ok'], 200)]);

        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $response = $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/confirm");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'Confirmed')
            ->assertJsonPath('data.shipping_status', 'shipped');

        Http::assertSent(fn ($request) => $request->url() === config('services.shipping.url'));
    }

    public function test_shipping_failure_does_not_block_order_confirmation(): void
    {
        Http::fake(['*' => Http::response(['error' => 'carrier down'], 500)]);

        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $response = $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/confirm");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'Confirmed')
            ->assertJsonPath('data.shipping_status', 'failed');
    }

    public function test_staff_cannot_confirm_order(): void
    {
        Http::fake();

        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(403);
    }

    public function test_confirming_an_already_confirmed_order_fails(): void
    {
        Http::fake();

        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $this->withHeaders($this->authHeader($token))->patchJson("/api/v1/orders/{$orderId}/confirm")->assertStatus(200);

        $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(422);
    }

    public function test_admin_can_cancel_order_and_stock_is_restored(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 4]]])
            ->json('data.id');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 6]);

        $response = $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/cancel");

        $response->assertStatus(200)->assertJsonPath('data.status', 'Cancelled');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 10]);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'old_stock' => 6,
            'new_stock' => 10,
            'change_type' => 'RESTORE',
        ]);
    }

    public function test_staff_cannot_cancel_order(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $staff = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($staff);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/cancel")
            ->assertStatus(403);
    }

    public function test_cancelling_an_already_cancelled_order_fails(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $admin = User::factory()->for($tenant)->admin()->create();
        $token = $this->tokenFor($admin);

        $orderId = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->json('data.id');

        $this->withHeaders($this->authHeader($token))->patchJson("/api/v1/orders/{$orderId}/cancel")->assertStatus(200);

        $this->withHeaders($this->authHeader($token))
            ->patchJson("/api/v1/orders/{$orderId}/cancel")
            ->assertStatus(422);
    }

    /**
     * True multi-connection concurrency (two requests hitting MySQL at the
     * exact same instant) was verified manually against the running dev
     * server with real parallel curl processes: only one request for the
     * last unit of stock succeeded, the other got a clean 422, and final
     * stock landed at exactly 0 (see project notes). SQLite's in-memory
     * single-connection test database cannot express that scenario.
     *
     * What *is* testable here, deterministically, is the invariant that
     * makes that outcome possible: the service-level guard never allows a
     * second deduction to oversell stock, even when called back-to-back for
     * the same last unit.
     */
    public function test_stock_can_never_go_negative_even_under_repeated_contention(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 1]);
        $orderService = app(OrderService::class);
        $admin = User::factory()->for($tenant)->admin()->create();
        $this->tokenFor($admin); // establishes auth()->user() for the service's auth()->id() calls

        // Calling the service directly bypasses TenantMiddleware, which is
        // normally what binds this for the BelongsToTenant global scope/auto-fill.
        app()->instance('tenant_id', $tenant->id);

        $result = $orderService->createOrder([['product_id' => $product->id, 'quantity' => 1]]);
        $this->assertSame('Pending', $result['order']->status);
        $this->assertTrue($result['created']);

        $this->expectException(InsufficientStockException::class);

        try {
            $orderService->createOrder([['product_id' => $product->id, 'quantity' => 1]]);
        } finally {
            $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 0]);
            $this->assertDatabaseCount('orders', 1);
        }
    }
}
