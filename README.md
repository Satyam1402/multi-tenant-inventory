# Multi-Tenant Inventory Management System

A production-ready Laravel 10 REST API for managing products, stock and orders across multiple tenants (companies/vendors) that share a single application and database, with strict per-tenant data isolation and role-based authorization.

## Project Overview

Each **tenant** (e.g. "Vendor A", "Vendor B") has its own users, products and orders. A user belongs to exactly one tenant and has a role of `Admin` or `Staff`. Every authenticated request is automatically scoped to the caller's tenant — no query anywhere in the app can accidentally return another tenant's data.

Core features:

- JWT authentication (register, login, me, logout, refresh)
- Multi-tenant data isolation enforced at the model layer (global scope), not just in controllers
- Role-based authorization (`Admin` / `Staff`) via route middleware
- Product catalog with filtering, sorting, pagination, and per-tenant-unique SKUs
- Order creation/confirmation/cancellation with atomic stock deduction/restoration
- Concurrency-safe stock handling (`DB::transaction()` + `lockForUpdate()`) — two simultaneous orders for the last unit of stock cannot both succeed
- Full inventory audit trail (`inventory_logs`) for every stock change
- Simulated external shipping provider integration (Laravel HTTP Client, retries, structured logging) triggered on order confirmation
- Standardized JSON envelope and centralized exception handling for every response (success, validation, 401/403/404/500)
- Rate limiting (general API + a stricter limit on login/register)
- Versioned API (`/api/v1`)
- OpenAPI/Swagger documentation
- Feature test suite (auth, product CRUD, orders, inventory, tenant isolation, role authorization, concurrency)

## Architecture

```
HTTP Request
   -> Route middleware: auth:api -> tenant -> role:Admin|Staff
   -> Controller (thin - validates via Form Request, delegates to a Service, wraps result in JSON)
   -> Service (all business logic: Product/Order/Inventory/Shipping/Auth)
   -> Eloquent Model (BelongsToTenant global scope auto-filters every query by tenant_id)
   -> Database
```

Key architectural decisions:

| Concern | Approach | Why |
|---|---|---|
| Tenant isolation | `App\Models\Concerns\BelongsToTenant` trait + `App\Models\Scopes\TenantScope` global scope, fed by `app()->instance('tenant_id', ...)` bound in `TenantMiddleware` | Isolation is enforced at the model layer so it can never be forgotten in a controller/service — every `Product::query()`/`Order::query()` is automatically tenant-scoped. `app()->instance()` makes the resolved tenant available anywhere in the request without threading a `Request` object through every layer. |
| Role authorization | `role:Admin` / `role:Admin,Staff` route middleware | Declarative, visible directly in `routes/`, no per-action policy boilerplate needed for a two-role system. |
| Business logic | Service classes (`ProductService`, `OrderService`, `InventoryService`, `ShippingService`, `AuthService`) | Controllers stay thin (validate + delegate + respond); logic is unit/feature-testable independent of HTTP. |
| Stock mutation | All stock changes go through `InventoryService` (`increaseStock`/`decreaseStock`/`restoreStock`/`checkStock`), which also writes the `inventory_logs` audit row | Single source of truth — controllers/services never touch `Product::stock` directly. |
| Concurrency | `DB::transaction()` wraps order creation/confirmation/cancellation; every `Product`/`Order` row involved is fetched with `lockForUpdate()` before being read/mutated | Prevents overselling when two requests race for the same stock — the second transaction blocks until the first commits, then re-checks stock and fails cleanly instead of going negative. |
| Shipping | HTTP call happens **after** the confirmation transaction commits | Never hold a row lock open during network I/O. A shipping failure is logged and recorded on the order (`shipping_status`) but never rolls back or blocks the confirmation. |
| Errors | Single `App\Exceptions\Handler::render()` maps every exception (validation, auth, authorization, not-found, method-not-allowed, anything else) to `{success, message, errors}` JSON | One consistent response shape for API consumers, regardless of where the error originated. |

## Folder Structure

```
app/
  Exceptions/            Global Handler + domain exceptions (InsufficientStockException, InvalidOrderStatusException)
  Http/
    Controllers/Api/      AuthController, ProductController, OrderController (thin, OpenAPI-annotated)
    Middleware/           TenantMiddleware, RoleMiddleware, Authenticate
    Requests/             Form Requests (validation), BaseFormRequest (standard 422 shape)
    Resources/            ProductResource, OrderResource, OrderItemResource
  Models/
    Concerns/BelongsToTenant.php   Trait: auto-scopes queries + auto-fills tenant_id on create
    Scopes/TenantScope.php         The underlying global scope
    Tenant.php, User.php, Product.php, Order.php, OrderItem.php, InventoryLog.php
  Services/              ProductService, OrderService, InventoryService, ShippingService, AuthService
  Traits/ApiResponser.php Standard success()/error() JSON helpers used by controllers
database/
  migrations/            Schema (tenants, users, products, orders, order_items, inventory_logs, shipping_status)
  seeders/                TenantSeeder, UserSeeder, ProductSeeder
  factories/              TenantFactory, UserFactory, ProductFactory (used by the test suite)
routes/
  api_v1.php              All v1 endpoints (loaded under the `/api/v1` prefix by RouteServiceProvider)
tests/Feature/            AuthTest, ProductTest, OrderTest, InventoryServiceTest
docs/postman_collection.json   Importable Postman collection
```

## Installation

Requirements: PHP >= 8.1, Composer, MySQL (or any Laravel-supported DB).

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Configure your database in `.env` (see below), then:

```bash
php artisan migrate
php artisan db:seed
php artisan serve
```

The API is now available at `http://127.0.0.1:8000/api/v1`.

## Environment Variables

In addition to the standard Laravel/database variables, this project uses:

```env
# JWT (php-open-source-saver/jwt-auth)
JWT_SECRET=            # generated by `php artisan jwt:secret`
JWT_ALGO=HS256

# Simulated shipping provider (used by ShippingService on order confirmation)
SHIPPING_PROVIDER_URL=https://shipping-provider.test/api/shipments
SHIPPING_PROVIDER_TIMEOUT=5
SHIPPING_PROVIDER_RETRY_TIMES=3
SHIPPING_PROVIDER_RETRY_DELAY_MS=1000

# Swagger UI
L5_SWAGGER_GENERATE_ALWAYS=true   # regenerate docs on every request while developing
```

## JWT Setup

This project uses [`php-open-source-saver/jwt-auth`](https://github.com/PHP-Open-Source-Saver/jwt-auth) (already installed and configured):

```bash
php artisan jwt:secret
```

This writes `JWT_SECRET` into `.env`. The `api` auth guard (`config/auth.php`) is configured to use the `jwt` driver against the `users` provider. Send the token on every protected request:

```
Authorization: Bearer <access_token>
```

## Database Migration & Seeding

```bash
php artisan migrate
php artisan db:seed
```

`DatabaseSeeder` runs `TenantSeeder` -> `UserSeeder` -> `ProductSeeder`, producing:

| Tenant | Email | Password | Role |
|---|---|---|---|
| Vendor A | adminA@example.com | password | Admin |
| Vendor A | staffA@example.com | password | Staff |
| Vendor B | adminB@example.com | password | Admin |
| Vendor B | staffB@example.com | password | Staff |

Vendor A and Vendor B each get their own products, letting you immediately test tenant isolation (e.g. log in as `adminB` and confirm you cannot see or fetch Vendor A's products/orders).

## Running Tests

The test suite runs against an in-memory SQLite database (configured in `phpunit.xml`), so it never touches your real MySQL database:

```bash
php artisan test
# or
vendor/bin/phpunit
```

Coverage includes: authentication, product CRUD + validation + per-tenant SKU uniqueness, order creation/confirmation/cancellation, insufficient-stock handling, shipping success/failure simulation, tenant isolation (cross-tenant 404s), role authorization (Admin vs Staff), and a deterministic stock-never-goes-negative concurrency guard.

> **Note on concurrency**: true simultaneous multi-connection races were verified manually against a running server with real parallel HTTP requests and MySQL row locking (`lockForUpdate()`) — exactly one request succeeded, the other received a clean `422 Insufficient stock`, and final stock landed at exactly zero. SQLite's single-connection in-memory test database can't express genuine concurrent connections, so the automated test instead asserts the underlying invariant deterministically (stock can never be oversold, even under repeated back-to-back contention for the same last unit).

## Swagger / API Documentation

Swagger UI: **`/api/documentation`** (e.g. `http://127.0.0.1:8000/api/documentation`)
Raw OpenAPI JSON: `storage/api-docs/api-docs.json`

Regenerate after changing any `#[OA\...]` annotation in a controller:

```bash
php artisan l5-swagger:generate
```

Every endpoint (Authentication, Products, Orders — Inventory is documented on the Order endpoints that trigger stock changes) is annotated with its request body, query parameters, response codes and the JWT bearer security requirement.

## API Overview

All endpoints are under `/api/v1`. See Swagger for full request/response schemas.

| Method | Endpoint | Role | Description |
|---|---|---|---|
| POST | `/register` | Public | Register a user under a tenant |
| POST | `/login` | Public | Get a JWT access token |
| GET | `/me` | Any | Current authenticated user |
| POST | `/logout` | Any | Invalidate the current token |
| POST | `/refresh` | Any | Issue a new token |
| GET | `/products` | Admin, Staff | List (filter/sort/paginate) |
| GET | `/products/{id}` | Admin, Staff | View one |
| POST | `/products` | Admin | Create |
| PUT | `/products/{id}` | Admin | Update |
| DELETE | `/products/{id}` | Admin | Delete |
| GET | `/orders` | Admin, Staff | List |
| GET | `/orders/{id}` | Admin, Staff | View one |
| POST | `/orders` | Admin, Staff | Create (deducts stock) |
| PATCH | `/orders/{id}/confirm` | Admin | Confirm + trigger shipping |
| PATCH | `/orders/{id}/cancel` | Admin | Cancel + restore stock |

All responses follow:

```json
{ "success": true, "message": "...", "data": {} }
{ "success": false, "message": "...", "errors": {} }
```

A ready-to-import Postman collection is at `docs/postman_collection.json`.

## Assumptions

- A user belongs to exactly one tenant for its lifetime (no cross-tenant user migration flow).
- `Admin` and `Staff` are the only two roles; there is no super-admin/cross-tenant role.
- SKUs must be unique **within** a tenant, not globally; `order_number` is globally unique.
- The shipping provider is simulated (no real courier integration) — `SHIPPING_PROVIDER_URL` can be pointed at a real provider later without changing `ShippingService`'s interface.
- Cancelling a `Confirmed` order is allowed (restores stock); only cancelling an **already-cancelled** order is rejected, per the stated requirement.
- Rate limits (60/min general, 5/min login/register) are per authenticated user id (general) or IP (auth), suitable for a single-instance deployment; a multi-instance production deployment would back `RateLimiter` with Redis instead of the default cache driver.
