<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderStatusException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Services\OrderService;
use App\Traits\ApiResponser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class OrderController extends Controller
{
    use ApiResponser;

    public function __construct(protected OrderService $orderService) {}

    /**
     * Display a listing of the resource.
     */
    #[OA\Get(
        path: '/orders',
        summary: 'List orders for the current tenant',
        security: [['bearerAuth' => []]],
        tags: ['Orders'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', description: 'Pending | Confirmed | Cancelled', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'direction', in: 'query', description: 'asc | desc (by created_at)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of orders'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $orders = $this->orderService->list($request->only(['status', 'direction', 'per_page']));

        return $this->success([
            'orders' => OrderResource::collection($orders->items()),
            'pagination' => [
                'total' => $orders->total(),
                'per_page' => $orders->perPage(),
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
            ],
        ], 'Orders retrieved successfully.');
    }

    /**
     * Store a newly created resource in storage.
     */
    #[OA\Post(
        path: '/orders',
        summary: 'Create an order (Admin and Staff)',
        description: 'Every product must exist and belong to the current tenant. Stock is checked and '.
            'deducted atomically (DB transaction + row locking) - concurrent orders for the same product '.
            'cannot oversell it. Pass an `Idempotency-Key` header to safely retry the request: the same '.
            'key for the same user always returns the original order (200) instead of creating a duplicate (201).',
        security: [['bearerAuth' => []]],
        tags: ['Orders', 'Inventory'],
        parameters: [
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Client-generated unique token (e.g. a UUID) identifying this order creation attempt.',
                schema: new OA\Schema(type: 'string', maxLength: 255)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['items'],
                properties: [
                    new OA\Property(property: 'items', type: 'array', items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'product_id', type: 'integer', example: 1),
                            new OA\Property(property: 'quantity', type: 'integer', example: 2),
                        ],
                        type: 'object'
                    )),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Order created (status: Pending)'),
            new OA\Response(response: 200, description: 'Idempotency-Key already used - the original order is returned'),
            new OA\Response(response: 404, description: 'A product does not exist or does not belong to your tenant'),
            new OA\Response(response: 409, description: 'A request with this Idempotency-Key is already being processed'),
            new OA\Response(response: 422, description: 'Validation error or insufficient stock'),
        ]
    )]
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->orderService->createOrder($validated['items'], $validated['idempotency_key'] ?? null);
        } catch (ModelNotFoundException $e) {
            return $this->error('One or more products were not found.', null, 404);
        } catch (InsufficientStockException $e) {
            return $this->error($e->getMessage(), null, 422);
        } catch (IdempotencyConflictException $e) {
            return $this->error($e->getMessage(), null, 409);
        }

        return $result['created']
            ? $this->success(new OrderResource($result['order']), 'Order created successfully.', 201)
            : $this->success(new OrderResource($result['order']), 'Order already created for this idempotency key.', 200);
    }

    /**
     * Display the specified resource.
     */
    #[OA\Get(
        path: '/orders/{id}',
        summary: 'Get a single order belonging to the current tenant',
        security: [['bearerAuth' => []]],
        tags: ['Orders'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Order details, including items'),
            new OA\Response(response: 404, description: 'Not found (including orders belonging to another tenant)'),
        ]
    )]
    public function show(string $id): JsonResponse
    {
        try {
            $order = $this->orderService->find((int) $id);
        } catch (ModelNotFoundException $e) {
            return $this->error('Order not found.', null, 404);
        }

        return $this->success(new OrderResource($order), 'Order retrieved successfully.');
    }

    /**
     * Confirm a pending order. Admin only (enforced by route middleware).
     */
    #[OA\Patch(
        path: '/orders/{id}/confirm',
        summary: 'Confirm a pending order (Admin only)',
        description: 'Transitions Pending -> Confirmed, then requests shipment from the shipping provider. '.
            'A shipping failure does not block confirmation; see `shipping_status` on the response.',
        security: [['bearerAuth' => []]],
        tags: ['Orders', 'Inventory'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Order confirmed'),
            new OA\Response(response: 403, description: 'Forbidden - Staff cannot confirm orders'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 422, description: 'Order is not in Pending status'),
        ]
    )]
    public function confirm(string $id): JsonResponse
    {
        try {
            $order = $this->orderService->confirmOrder((int) $id);
        } catch (ModelNotFoundException $e) {
            return $this->error('Order not found.', null, 404);
        } catch (InvalidOrderStatusException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success(new OrderResource($order), 'Order confirmed successfully.');
    }

    /**
     * Cancel an order and restore its stock. Admin only (enforced by route middleware).
     */
    #[OA\Patch(
        path: '/orders/{id}/cancel',
        summary: 'Cancel an order and restore its stock (Admin only)',
        security: [['bearerAuth' => []]],
        tags: ['Orders', 'Inventory'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Order cancelled and stock restored'),
            new OA\Response(response: 403, description: 'Forbidden - Staff cannot cancel orders'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 422, description: 'Order is already cancelled'),
        ]
    )]
    public function cancel(string $id): JsonResponse
    {
        try {
            $order = $this->orderService->cancelOrder((int) $id);
        } catch (ModelNotFoundException $e) {
            return $this->error('Order not found.', null, 404);
        } catch (InvalidOrderStatusException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success(new OrderResource($order), 'Order cancelled successfully.');
    }
}
