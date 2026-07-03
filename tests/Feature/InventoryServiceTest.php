<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private function withAuthenticatedUser(Product $product): void
    {
        $admin = User::factory()->for($product->tenant)->admin()->create();
        auth()->login($admin);
    }

    public function test_check_stock_returns_true_when_enough_stock(): void
    {
        $product = Product::factory()->for(Tenant::factory())->create(['stock' => 5]);

        $this->assertTrue(app(InventoryService::class)->checkStock($product, 5));
        $this->assertFalse(app(InventoryService::class)->checkStock($product, 6));
    }

    public function test_decrease_stock_reduces_stock_and_logs_out(): void
    {
        $product = Product::factory()->for(Tenant::factory())->create(['stock' => 10]);
        $this->withAuthenticatedUser($product);

        app(InventoryService::class)->decreaseStock($product, 4, 'OUT');

        $this->assertSame(6, $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'old_stock' => 10,
            'new_stock' => 6,
            'change_type' => 'OUT',
        ]);
    }

    public function test_decrease_stock_throws_when_insufficient_and_never_goes_negative(): void
    {
        $product = Product::factory()->for(Tenant::factory())->create(['stock' => 2]);
        $this->withAuthenticatedUser($product);

        $this->expectException(InsufficientStockException::class);

        try {
            app(InventoryService::class)->decreaseStock($product, 3, 'OUT');
        } finally {
            $this->assertSame(2, $product->fresh()->stock);
            $this->assertDatabaseCount('inventory_logs', 0);
        }
    }

    public function test_restore_stock_increases_stock_and_logs_restore(): void
    {
        $product = Product::factory()->for(Tenant::factory())->create(['stock' => 3]);
        $this->withAuthenticatedUser($product);

        app(InventoryService::class)->restoreStock($product, 7);

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'old_stock' => 3,
            'new_stock' => 10,
            'change_type' => 'RESTORE',
        ]);
    }
}
