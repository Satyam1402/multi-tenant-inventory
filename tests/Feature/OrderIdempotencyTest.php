<?php

namespace Tests\Feature;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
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

    public function test_repeating_the_same_idempotency_key_returns_the_original_order(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100, 'stock' => 10]);
        $user = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($user);
        $headers = array_merge($this->authHeader($token), ['Idempotency-Key' => 'order-key-123']);
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 2]]];

        $first = $this->withHeaders($headers)->postJson('/api/v1/orders', $payload);
        $first->assertStatus(201)->assertJson(['success' => true]);
        $orderId = $first->json('data.id');

        $second = $this->withHeaders($headers)->postJson('/api/v1/orders', $payload);
        $second->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.id', $orderId);

        // Only one order and one stock deduction actually happened.
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 8]);
        $this->assertDatabaseCount('idempotency_keys', 1);
    }

    public function test_no_idempotency_key_always_creates_a_new_order(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100, 'stock' => 10]);
        $user = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($user);
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', $payload)->assertStatus(201);
        $this->withHeaders($this->authHeader($token))->postJson('/api/v1/orders', $payload)->assertStatus(201);

        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    public function test_different_idempotency_keys_create_separate_orders(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100, 'stock' => 10]);
        $user = User::factory()->for($tenant)->staff()->create();
        $token = $this->tokenFor($user);
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        $this->withHeaders(array_merge($this->authHeader($token), ['Idempotency-Key' => 'key-A']))
            ->postJson('/api/v1/orders', $payload)->assertStatus(201);

        $this->withHeaders(array_merge($this->authHeader($token), ['Idempotency-Key' => 'key-B']))
            ->postJson('/api/v1/orders', $payload)->assertStatus(201);

        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('idempotency_keys', 2);
    }

    public function test_same_key_from_a_different_user_does_not_return_the_first_users_order(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['price' => 100, 'stock' => 10]);
        $userA = User::factory()->for($tenant)->staff()->create();
        $userB = User::factory()->for($tenant)->staff()->create();
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];
        $sameKey = ['Idempotency-Key' => 'shared-key'];

        $firstOrderId = $this->withHeaders(array_merge($this->authHeader($this->tokenFor($userA)), $sameKey))
            ->postJson('/api/v1/orders', $payload)
            ->assertStatus(201)
            ->json('data.id');

        $secondResponse = $this->withHeaders(array_merge($this->authHeader($this->tokenFor($userB)), $sameKey))
            ->postJson('/api/v1/orders', $payload);

        $secondResponse->assertStatus(201);
        $this->assertNotSame($firstOrderId, $secondResponse->json('data.id'));
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_idempotency_key_is_rejected_when_too_long(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $user = User::factory()->for($tenant)->staff()->create();
        $headers = array_merge(
            $this->authHeader($this->tokenFor($user)),
            ['Idempotency-Key' => str_repeat('a', 256)]
        );

        $this->withHeaders($headers)
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_replaying_a_key_after_a_failed_attempt_is_allowed_to_create_a_new_order(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 1]);
        $user = User::factory()->for($tenant)->staff()->create();
        $headers = array_merge($this->authHeader($this->tokenFor($user)), ['Idempotency-Key' => 'retry-key']);

        // First attempt asks for more than is in stock - fails, rolls back
        // (including the idempotency claim, since it's in the same transaction).
        $this->withHeaders($headers)
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 5]]])
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);

        // Retrying the same key with a valid quantity now succeeds normally.
        $this->withHeaders($headers)
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertStatus(201);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('idempotency_keys', 1);
    }

    public function test_calling_the_service_twice_with_the_same_key_is_idempotent_at_the_service_layer(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->for($tenant)->create(['stock' => 10]);
        $user = User::factory()->for($tenant)->admin()->create();
        $this->tokenFor($user);
        app()->instance('tenant_id', $tenant->id);

        $orderService = app(OrderService::class);
        $items = [['product_id' => $product->id, 'quantity' => 1]];

        $first = $orderService->createOrder($items, 'svc-key');
        $second = $orderService->createOrder($items, 'svc-key');

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['order']->id, $second['order']->id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 9]);
    }

    /**
     * The application-level pre-check (findOrderForIdempotencyKey) is what
     * avoids redundant work in the common sequential-retry case, but the
     * actual safety guarantee under real concurrency is the unique index on
     * (tenant_id, user_id, key) - two simultaneous inserts for the same key
     * cannot both succeed, regardless of what either request's pre-check saw.
     * This asserts that database-level guarantee directly.
     */
    public function test_the_unique_index_prevents_two_idempotency_records_for_the_same_key(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->create();
        $product = Product::factory()->for($tenant)->create();
        app()->instance('tenant_id', $tenant->id);
        $order = Order::create([
            'user_id' => $user->id,
            'order_number' => 'ORD-TEST-1',
            'total' => 10,
            'status' => 'Pending',
        ]);

        IdempotencyKey::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'key' => 'race-key',
            'order_id' => $order->id,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        IdempotencyKey::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'key' => 'race-key',
            'order_id' => $order->id,
        ]);
    }
}
