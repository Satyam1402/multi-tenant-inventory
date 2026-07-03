<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class ProductService
{
    /**
     * Columns allowed for sorting, to avoid arbitrary column injection.
     */
    private const SORTABLE_COLUMNS = ['price', 'created_at', 'name'];

    private const DEFAULT_PER_PAGE = 15;

    private const MAX_PER_PAGE = 100;

    /**
     * List products for the current tenant with filtering, sorting and pagination.
     * Tenant scoping is applied automatically by the Product model's
     * BelongsToTenant global scope, so no manual tenant_id filter is needed here.
     *
     * @param array<string, mixed> $filters
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $query = Product::query();

        if (!empty($filters['name'])) {
            $query->where('name', 'like', '%' . $filters['name'] . '%');
        }

        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status', filter_var($filters['status'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['min_price']) && $filters['min_price'] !== '') {
            $query->where('price', '>=', $filters['min_price']);
        }

        if (isset($filters['max_price']) && $filters['max_price'] !== '') {
            $query->where('price', '<=', $filters['max_price']);
        }

        $sort = in_array($filters['sort'] ?? null, self::SORTABLE_COLUMNS, true)
            ? $filters['sort']
            : 'created_at';

        $direction = strtolower($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        $perPage = min(max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);

        return $query->orderBy($sort, $direction)
            ->paginate($perPage)
            ->appends($filters);
    }

    /**
     * Find a single product belonging to the current tenant.
     * Throws ModelNotFoundException (mapped to 404) if it belongs to another tenant.
     */
    public function find(int $id): Product
    {
        return Product::findOrFail($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): Product
    {
        // tenant_id is auto-filled by the BelongsToTenant trait on creating().
        $product = Product::create($data)->refresh();

        Log::info('Product created', [
            'product_id' => $product->id,
            'tenant_id' => $product->tenant_id,
            'user_id' => auth()->id(),
        ]);

        return $product;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): Product
    {
        $product = Product::findOrFail($id);
        $product->update($data);

        Log::info('Product updated', [
            'product_id' => $product->id,
            'tenant_id' => $product->tenant_id,
            'user_id' => auth()->id(),
            'changes' => $product->getChanges(),
        ]);

        return $product->fresh();
    }

    public function delete(int $id): void
    {
        $product = Product::findOrFail($id);
        $productId = $product->id;
        $tenantId = $product->tenant_id;

        $product->delete();

        Log::info('Product deleted', [
            'product_id' => $productId,
            'tenant_id' => $tenantId,
            'user_id' => auth()->id(),
        ]);
    }
}
