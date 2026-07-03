<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\InventoryLog;
use App\Models\Product;
use Illuminate\Support\Facades\Log;

/**
 * Centralizes all product stock mutations and their inventory_logs audit
 * trail. Controllers and other services must never touch Product::stock
 * directly - always go through this service.
 *
 * Callers are responsible for locking the given Product row
 * (Product::lockForUpdate()) inside a DB::transaction() before calling
 * these methods whenever concurrent access is possible, e.g. order
 * creation/cancellation.
 */
class InventoryService
{
    public function checkStock(Product $product, int $quantity): bool
    {
        return $product->stock >= $quantity;
    }

    /**
     * Deduct stock, e.g. when an order is placed. Never allows stock to go negative.
     */
    public function decreaseStock(Product $product, int $quantity, string $changeType = 'OUT'): Product
    {
        if (!$this->checkStock($product, $quantity)) {
            throw new InsufficientStockException(
                "Insufficient stock for product '{$product->name}' (SKU: {$product->sku}). ".
                "Available: {$product->stock}, requested: {$quantity}."
            );
        }

        $oldStock = $product->stock;
        $product->stock -= $quantity;
        $product->save();

        $this->log($product, $oldStock, $product->stock, $changeType);

        Log::info('Stock deducted', [
            'product_id' => $product->id,
            'tenant_id' => $product->tenant_id,
            'quantity' => $quantity,
            'old_stock' => $oldStock,
            'new_stock' => $product->stock,
            'user_id' => auth()->id(),
        ]);

        return $product;
    }

    /**
     * Add stock, e.g. restocking from a supplier.
     */
    public function increaseStock(Product $product, int $quantity, string $changeType = 'IN'): Product
    {
        $oldStock = $product->stock;
        $product->stock += $quantity;
        $product->save();

        $this->log($product, $oldStock, $product->stock, $changeType);

        return $product;
    }

    /**
     * Restore stock previously deducted, e.g. when an order is cancelled.
     */
    public function restoreStock(Product $product, int $quantity): Product
    {
        $oldStock = $product->stock;

        $product = $this->increaseStock($product, $quantity, 'RESTORE');

        Log::info('Stock restored', [
            'product_id' => $product->id,
            'tenant_id' => $product->tenant_id,
            'quantity' => $quantity,
            'old_stock' => $oldStock,
            'new_stock' => $product->stock,
            'user_id' => auth()->id(),
        ]);

        return $product;
    }

    private function log(Product $product, int $oldStock, int $newStock, string $changeType): void
    {
        InventoryLog::create([
            'product_id' => $product->id,
            'old_stock' => $oldStock,
            'new_stock' => $newStock,
            'change_type' => $changeType,
            'created_by' => auth()->id(),
        ]);
    }
}
