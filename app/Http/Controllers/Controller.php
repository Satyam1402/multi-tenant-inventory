<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'Multi-Tenant Inventory Management System API',
    description: 'REST API for a multi-tenant inventory/order management system with JWT authentication, '.
        'role-based authorization (Admin/Staff) and per-tenant data isolation. Every product/order/inventory '.
        "endpoint automatically scopes to the authenticated user's tenant.",
    contact: new OA\Contact(email: 'support@example.com')
)]
#[OA\Server(url: '/api/v1', description: 'API v1')]
#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'JWT',
    description: 'JWT access token obtained from POST /api/v1/login. Send as: Authorization: Bearer {token}'
)]
#[OA\Tag(name: 'Authentication', description: 'Register, login, current user, logout and token refresh.')]
#[OA\Tag(name: 'Products', description: 'Per-tenant product catalog CRUD. Admin manages, Admin & Staff view.')]
#[OA\Tag(
    name: 'Inventory',
    description: 'There are no standalone inventory endpoints. Stock is adjusted automatically and audited '.
        'in inventory_logs whenever an order is created (deduct), cancelled (restore), '.
        'and product `stock` is always visible on the Products endpoints.'
)]
#[OA\Tag(name: 'Orders', description: 'Order creation, listing, confirmation and cancellation.')]
class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;
}
