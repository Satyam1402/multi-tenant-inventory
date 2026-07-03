<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InvalidOrderStatusException;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private InventoryService $inventoryService,
        private ShippingService $shippingService
    ) {}

    /**
     * List orders for the current tenant (tenant scoping is automatic via
     * the Order model's BelongsToTenant global scope).
     *
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $query = Order::query()->with('items.product');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $direction = strtolower($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $query->orderBy('created_at', $direction)
            ->paginate($perPage)
            ->appends($filters);
    }

    /**
     * Find a single order belonging to the current tenant.
     */
    public function find(int $id): Order
    {
        return Order::with('items.product')->findOrFail($id);
    }

    /**
     * Create an order for the current tenant, or - if $idempotencyKey was
     * already used successfully by this same user/tenant - return the order
     * that was created the first time instead of creating a duplicate.
     *
     * Runs entirely inside a DB transaction: every product row is locked
     * (lockForUpdate) before its stock is checked/deducted, so two
     * concurrent requests for the last unit of stock cannot both succeed.
     * Any failure (missing product, insufficient stock, ...) rolls back
     * the whole order - no partial order/items/stock changes are left behind.
     *
     * @param  array<int, array{product_id:int, quantity:int}>  $items
     * @return array{order: Order, created: bool} `created` is false when an
     *                                            existing order was returned for a repeated idempotency key.
     */
    public function createOrder(array $items, ?string $idempotencyKey = null): array
    {
        $tenantId = app('tenant_id');
        $userId = auth()->id();

        if ($idempotencyKey) {
            $existingOrder = $this->findOrderForIdempotencyKey($tenantId, $userId, $idempotencyKey);

            if ($existingOrder) {
                return ['order' => $existingOrder, 'created' => false];
            }
        }

        try {
            $order = DB::transaction(function () use ($items, $idempotencyKey, $tenantId, $userId) {
                $total = 0;
                $lockedItems = [];

                foreach ($items as $item) {
                    // Lock the row now so no other transaction can deduct from
                    // (or read a stale view of) this product's stock until we commit.
                    $product = Product::where('id', $item['product_id'])
                        ->lockForUpdate()
                        ->first();

                    if (! $product) {
                        throw (new ModelNotFoundException)->setModel(Product::class, [$item['product_id']]);
                    }

                    $lockedItems[] = [
                        'product' => $product,
                        'quantity' => $item['quantity'],
                    ];

                    $total += $product->price * $item['quantity'];
                }

                $order = Order::create([
                    'user_id' => $userId,
                    'order_number' => $this->generateOrderNumber(),
                    'total' => $total,
                    'status' => 'Pending',
                ]);

                foreach ($lockedItems as $entry) {
                    $product = $entry['product'];
                    $quantity = $entry['quantity'];

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'price' => $product->price,
                        'subtotal' => $product->price * $quantity,
                    ]);

                    // Throws InsufficientStockException (caught by the controller,
                    // which rolls back this whole transaction) if stock ran out.
                    $this->inventoryService->decreaseStock($product, $quantity, 'OUT');
                }

                if ($idempotencyKey) {
                    // Claim the key now that the order exists, in the same
                    // transaction. The unique index on (tenant_id, user_id, key)
                    // makes this atomic under concurrency: if another request
                    // for the same key committed first, this insert throws and
                    // everything above (order, items, stock deduction) rolls
                    // back - only one order per key can ever survive.
                    IdempotencyKey::create([
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'key' => $idempotencyKey,
                        'order_id' => $order->id,
                    ]);
                }

                Log::info('Order created', [
                    'order_id' => $order->id,
                    'tenant_id' => $order->tenant_id,
                    'user_id' => $userId,
                    'total' => $order->total,
                ]);

                return $order->fresh('items.product');
            });
        } catch (UniqueConstraintViolationException $e) {
            $existingOrder = $this->findOrderForIdempotencyKey($tenantId, $userId, $idempotencyKey);

            if ($existingOrder) {
                return ['order' => $existingOrder, 'created' => false];
            }

            // Defensive fallback: the key is claimed but no order is linked to
            // it yet (a concurrent request is still mid-flight). The client
            // should retry rather than receive a duplicate order.
            throw new IdempotencyConflictException(
                'A request with this Idempotency-Key is already being processed.'
            );
        }

        return ['order' => $order, 'created' => true];
    }

    private function findOrderForIdempotencyKey(int $tenantId, int $userId, string $key): ?Order
    {
        $record = IdempotencyKey::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('key', $key)
            ->first();

        if (! $record) {
            return null;
        }

        return Order::with('items.product')->find($record->order_id);
    }

    /**
     * Confirm a pending order, then request shipment from the (simulated)
     * external shipping provider.
     *
     * The shipping HTTP call intentionally happens after the DB transaction
     * commits - network I/O must never run while a row lock is held.
     * A shipping failure never rolls back or blocks the confirmation; it is
     * simply recorded on the order via `shipping_status`.
     */
    public function confirmOrder(int $id): Order
    {
        $order = DB::transaction(function () use ($id) {
            $order = Order::where('id', $id)->lockForUpdate()->first();

            if (! $order) {
                throw (new ModelNotFoundException)->setModel(Order::class, [$id]);
            }

            if ($order->status !== 'Pending') {
                throw new InvalidOrderStatusException(
                    "Only pending orders can be confirmed. Current status: {$order->status}."
                );
            }

            $order->status = 'Confirmed';
            $order->save();

            Log::info('Order confirmed', [
                'order_id' => $order->id,
                'tenant_id' => $order->tenant_id,
                'user_id' => auth()->id(),
            ]);

            return $order;
        });

        $this->shippingService->requestShipment($order);

        return $order->fresh('items.product');
    }

    /**
     * Cancel an order and restore the stock of every item it contained.
     */
    public function cancelOrder(int $id): Order
    {
        return DB::transaction(function () use ($id) {
            $order = Order::where('id', $id)->lockForUpdate()->with('items')->first();

            if (! $order) {
                throw (new ModelNotFoundException)->setModel(Order::class, [$id]);
            }

            if ($order->status === 'Cancelled') {
                throw new InvalidOrderStatusException('This order has already been cancelled.');
            }

            foreach ($order->items as $item) {
                $product = Product::where('id', $item->product_id)->lockForUpdate()->first();

                // The product row may have been hard-deleted since the order
                // was placed; nothing to restore stock on in that case.
                if ($product) {
                    $this->inventoryService->restoreStock($product, $item->quantity);
                }
            }

            $order->status = 'Cancelled';
            $order->save();

            Log::info('Order cancelled', [
                'order_id' => $order->id,
                'tenant_id' => $order->tenant_id,
                'user_id' => auth()->id(),
            ]);

            return $order->fresh('items.product');
        });
    }

    /**
     * Generate a globally unique order number (order_number has no tenant
     * scoping at the DB level, so uniqueness must be checked tenant-wide).
     */
    private function generateOrderNumber(): string
    {
        do {
            $orderNumber = 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
        } while (Order::withoutTenant()->where('order_number', $orderNumber)->exists());

        return $orderNumber;
    }
}
