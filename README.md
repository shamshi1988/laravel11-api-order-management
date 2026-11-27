# Order Management API

A small order management REST API built with **Laravel 11**, **PHP 8.2+** (PHP 8.3 in Docker), **MySQL 8** and **Laravel Sanctum**, fully dockerised.

- Token auth with two roles: **admin** and **customer**
- Products: admin CRUD with soft delete, customer listing of active products with search and pagination
- Orders: multi-product orders with **transactional stock reservation and row locking** (`SELECT … FOR UPDATE`)
- Queued order-confirmation email (log mailer) with **3 attempts**
- **HMAC-SHA256 signed, idempotent** payment webhook
- Admin **top-5 products report** served by a single aggregate query
- Scheduled command that **cancels unpaid orders after 30 minutes** and restocks them

---

## Contents

1. [Tech stack](#tech-stack)
2. [Setup with Docker](#setup-with-docker)
3. [Running the tests](#running-the-tests)
4. [Seeded accounts](#seeded-accounts)
5. [API endpoints](#api-endpoints)
6. [Error format](#error-format)
7. [Payment webhook signing](#payment-webhook-signing)
8. [Queue and scheduler](#queue-and-scheduler)
9. [Design notes](#design-notes)
10. [Project structure](#project-structure)
11. [Troubleshooting](#troubleshooting)

---

## Tech stack

| Concern        | Choice                                                         |
|----------------|----------------------------------------------------------------|
| Framework      | Laravel 11                                                     |
| Runtime        | PHP 8.3-FPM (image `docker/php/Dockerfile`), nginx 1.27         |
| Database       | MySQL 8.0 (app DB `order_mgt`, test DB `order_mgt_test`)        |
| Auth           | Laravel Sanctum personal access tokens                         |
| Queue          | `database` driver, dedicated `queue` container                 |
| Scheduler      | dedicated `scheduler` container running `schedule:work`        |
| Mail           | `log` mailer (emails are written to `storage/logs/laravel.log`) |
| Tests          | PHPUnit 11 against real MySQL                                  |

Docker services (`docker-compose.yml`):

| Service     | Purpose                                 | Host port |
|-------------|-----------------------------------------|-----------|
| `nginx`     | HTTP entry point                        | `8120`    |
| `app`       | PHP-FPM                                 | –         |
| `mysql`     | MySQL 8                                 | `33070`   |
| `queue`     | `php artisan queue:work`                | –         |
| `scheduler` | `php artisan schedule:work`             | –         |

Ports can be changed with `APP_PORT` and `FORWARD_DB_PORT` in `.env`.

---

## Setup with Docker

**Requirements:** Docker with the Compose plugin. PHP and Composer on the host are **not** required.

```bash
# 1. Clone
git clone <your-repo-url> order-mgt-api
cd order-mgt-api

# 2. Environment
cp .env.example .env
#    then set PAYMENT_WEBHOOK_SECRET in .env to a long random string, e.g.
#    openssl rand -hex 32

# 3. Build and start the containers
#    (HOST_UID/HOST_GID make the PHP user match your host user so storage/ stays writable)
HOST_UID=$(id -u) HOST_GID=$(id -g) docker compose up -d --build

# 4. Install PHP dependencies inside the container
docker compose exec app composer install

# 5. App key, migrations and demo data
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed

# 6. Restart the worker and scheduler so they pick up vendor/ and .env
docker compose restart queue scheduler

# 7. Smoke test
curl http://localhost:8120/up
```

The API is now available at **http://localhost:8120/api**.

> **Laravel 11 and Composer security advisories.** Laravel 11 is past its security-support window, and current Composer versions refuse to install it because of published advisories. The assignment requires Laravel 11, so `composer.json` sets `"config.audit.block-insecure": false`. `composer audit` will still list the advisories. For a production system, upgrade to a supported Laravel version.

To reset the database with fresh demo data:

```bash
docker compose exec app php artisan migrate:fresh --seed
```

---

## Running the tests

Tests run against a **real MySQL database** (`order_mgt_test`), not SQLite, so that row locking (`FOR UPDATE`) behaves exactly as in production. The test database is created automatically by `docker/mysql/init.sql` the first time the MySQL volume is initialised.

```bash
docker compose exec app php artisan test
```

```
Tests:    64 passed
```

| Test class                   | What it covers                                                                                          |
|------------------------------|---------------------------------------------------------------------------------------------------------|
| `AuthTest`                   | register/login/logout/me, no role escalation, 401/422 error format                                       |
| `ProductTest`                | admin CRUD + soft delete, unique SKU, customer sees only active products, search, pagination, 403s       |
| `OrderTest`                  | **placing an order reduces stock**, **over-ordering returns 422** and rolls back, price snapshot, **customer cannot view another customer's order (403)** |
| `ConcurrentOrderTest`        | two forked processes race for the last unit; exactly one succeeds (row locking)                          |
| `OrderConfirmationJobTest`   | job dispatched after commit, mail content, **3 attempts on a real database queue** then `failed_jobs`    |
| `PaymentWebhookTest`         | **wrong/missing/tampered signature returns 401**, **repeated webhook changes nothing**, amount mismatch, cancelled orders |
| `TopProductsReportTest`      | ranking, status and date filtering, **exactly one SQL query**, admin-only                                |
| `CancelStaleOrdersTest`      | cancels pending orders older than 30 minutes, restocks, race with payment, scheduler registration         |

---

## Seeded accounts

| Role     | Email                  | Password   |
|----------|------------------------|------------|
| Admin    | `admin@example.com`    | `password` |
| Customer | `customer@example.com` | `password` |

The seeder also creates 3 more customers, 27 products (4 inactive; `HUB-001` has a stock of 1 for "last item" testing) and 25 historical paid, shipped and cancelled orders spread over the last 30 days so the report has data.

---

## API endpoints

Base URL: `http://localhost:8120/api`. Send `Accept: application/json`. Authenticated endpoints need `Authorization: Bearer <token>`.

A ready-made **Postman collection** is in [`docs/postman/order-management-api.postman_collection.json`](docs/postman/order-management-api.postman_collection.json). Import it, then run **Login (admin)** and **Login (customer)** first: tokens, the new order's id/total, and webhook signatures are filled in automatically. You can run the whole collection end to end with Newman:

```bash
docker run --rm --network host -v "$PWD/docs/postman:/etc/newman" \
  postman/newman:6-alpine run order-management-api.postman_collection.json
```

### Auth

| Method | Endpoint             | Auth  | Description                                                          |
|--------|----------------------|-------|----------------------------------------------------------------------|
| POST   | `/auth/register`     | –     | Register a **customer**. Body: `name, email, password, password_confirmation`. Returns 201 with `data` and `token`. |
| POST   | `/auth/login`        | –     | Body: `email, password` (`device_name` optional). Returns 200 with `data` and `token`; wrong credentials return 401. |
| GET    | `/auth/me`           | any   | Current user                                                         |
| POST   | `/auth/logout`       | any   | Revokes the current token (204)                                      |

Register and login are rate limited to 10 requests per minute. Admins cannot be created through the API; they come from the seeder.

```bash
curl -X POST http://localhost:8120/api/auth/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"email":"customer@example.com","password":"password"}'
```

```json
{
  "data": { "id": 2, "name": "Customer One", "email": "customer@example.com", "role": "customer", "created_at": "…" },
  "token": "3|q1w2e3…",
  "token_type": "Bearer"
}
```

### Products

| Method    | Endpoint           | Admin                          | Customer                                      |
|-----------|--------------------|--------------------------------|-----------------------------------------------|
| GET       | `/products`        | all products                   | **active only**                               |
| GET       | `/products/{id}`   | any product                    | active only; returns 404 for inactive or deleted |
| POST      | `/products`        | create (201)                   | 403                                           |
| PUT/PATCH | `/products/{id}`   | update (200)                   | 403                                           |
| DELETE    | `/products/{id}`   | **soft** delete (204)          | 403                                           |

Query parameters for `GET /products`:

| Param      | Description                                                    |
|------------|----------------------------------------------------------------|
| `search`   | partial match on **name or SKU**                               |
| `per_page` | 1–100, default 15                                              |
| `page`     | page number                                                    |
| `status`   | `active` or `inactive`; **admin only** (ignored for customers)  |

Create/update body:

```json
{ "name": "Desk Lamp", "sku": "LAMP-001", "price": 19.99, "stock_quantity": 25, "status": "active" }
```

`sku` is unique, also against soft-deleted products. `price` is returned as a string (`"19.99"`) to avoid floating-point issues.

### Orders

| Method | Endpoint          | Who                                  | Description                                               |
|--------|-------------------|--------------------------------------|-----------------------------------------------------------|
| POST   | `/orders`         | customer (admin gets 403)            | Place an order. Returns 201, or 422 if out of stock or unavailable. |
| GET    | `/orders`         | customer: **own** / admin: all       | Paginated; filters `status`, `per_page`, `page`           |
| GET    | `/orders/{id}`    | owner or admin                       | **403** for another customer's order                      |

```bash
curl -X POST http://localhost:8120/api/orders \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"items":[{"product_id":1,"quantity":2},{"product_id":2,"quantity":1}]}'
```

```json
{
  "data": {
    "id": 27,
    "status": "pending",
    "total": "141.48",
    "items": [
      { "product_id": 1, "product_name": "Wireless Mouse", "product_sku": "MOUSE-001", "unit_price": "25.99", "quantity": 2, "line_total": "51.98" },
      { "product_id": 2, "product_name": "Mechanical Keyboard", "product_sku": "KEYB-001", "unit_price": "89.50", "quantity": 1, "line_total": "89.50" }
    ],
    "paid_at": null,
    "cancelled_at": null,
    "created_at": "…"
  }
}
```

Out of stock (422):

```json
{
  "message": "Insufficient stock for \"USB-C Hub\" (SKU HUB-001): requested 2, available 1.",
  "errors": { "items.0.quantity": ["Insufficient stock for \"USB-C Hub\" (SKU HUB-001): requested 2, available 1."] }
}
```

Order status is the PHP enum `App\Enums\OrderStatus`: `pending`, `paid`, `cancelled`, `shipped`.

### Payment webhook

| Method | Endpoint             | Auth                       |
|--------|----------------------|----------------------------|
| POST   | `/webhooks/payment`  | `X-Signature` HMAC header  |

```json
{ "transaction_id": "txn_abc123", "order_id": 27, "amount": "141.48", "status": "succeeded" }
```

`status` is `succeeded` (default) or `failed`. Responses:

| Case                                    | HTTP | `data.outcome`             | Effect                       |
|-----------------------------------------|------|----------------------------|------------------------------|
| Valid, order pending, amount matches    | 200  | `applied`                  | order becomes `paid`, `paid_at` set |
| Same `transaction_id` again             | 200  | (original) + `duplicate: true` | **nothing changes**     |
| Provider reports `failed`               | 200  | `ignored_failed`           | recorded, order unchanged    |
| Order not pending (cancelled, paid…)    | 200  | `ignored_not_pending`      | recorded, order unchanged    |
| Amount ≠ order total                    | 200  | `ignored_amount_mismatch`  | recorded, order unchanged    |
| Missing / wrong / tampered signature    | 401  | –                          | nothing                      |
| Invalid body                            | 422  | –                          | nothing                      |

Valid signed notifications always get 200, so the provider does not retry them.

### Reports (admin)

| Method | Endpoint                                              | Description                                     |
|--------|-------------------------------------------------------|-------------------------------------------------|
| GET    | `/reports/top-products?from=YYYY-MM-DD&to=YYYY-MM-DD` | Top 5 products by quantity sold, range inclusive (UTC) |

Only `paid` and `shipped` orders count as sales. Customers get 403.

```json
{
  "data": [
    { "product_id": 2, "name": "Mechanical Keyboard", "sku": "KEYB-001", "quantity_sold": 12, "revenue": "1074.00", "orders_count": 7 }
  ],
  "meta": { "from": "2026-11-01T00:00:00+00:00", "to": "2026-11-30T23:59:59+00:00", "counted_statuses": ["paid", "shipped"], "limit": 5 }
}
```

---

## Error format

Every API error uses the same JSON shape (`app/Exceptions/ApiExceptionRenderer.php`):

```json
{ "message": "Human readable message", "errors": { "field": ["…"] } }
```

`errors` is only present for validation-style errors.

| Status | When                                                             |
|--------|------------------------------------------------------------------|
| 401    | missing or invalid token, bad login, invalid webhook signature   |
| 403    | authenticated but not allowed (policy or gate)                   |
| 404    | unknown endpoint or resource (`Resource not found.` / `Endpoint not found.`) |
| 422    | validation errors, insufficient stock, unavailable product       |
| 500    | unexpected errors (message hidden when `APP_DEBUG=false`)        |

---

## Payment webhook signing

`X-Signature` must be the **hex-encoded HMAC-SHA256 of the raw request body**, using `PAYMENT_WEBHOOK_SECRET` from `.env` as the key. A `sha256=` prefix is accepted. The comparison uses `hash_equals` (constant time). If the secret is not configured, every webhook is rejected (fail closed).

Sign and send from the shell:

```bash
SECRET=$(grep ^PAYMENT_WEBHOOK_SECRET .env | cut -d= -f2)
BODY='{"transaction_id":"txn_demo_1","order_id":27,"amount":"141.48","status":"succeeded"}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $2}')

curl -X POST http://localhost:8120/api/webhooks/payment \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -H "X-Signature: $SIG" -d "$BODY"
```

Run the same command twice: the second response has `"duplicate": true` and the order is not touched.

In Postman, set the collection variable `webhook_secret` to the same value; the pre-request script signs the body for you.

---

## Queue and scheduler

- **Order confirmation email:** `App\Jobs\SendOrderConfirmationEmail` is dispatched when an order is placed. It implements `ShouldQueueAfterCommit`, so it is only queued once the order transaction commits. It has `$tries = 3` and backoff `[10, 30]` seconds, and `failed()` logs the final failure. With `MAIL_MAILER=log`, the rendered email appears in `storage/logs/laravel.log`.
- **Stale orders:** `php artisan orders:cancel-stale [--minutes=30]` cancels `pending` orders older than `ORDER_PENDING_TIMEOUT_MINUTES` (default 30) and puts their stock back. It is registered in `routes/console.php` to run **every minute** with `withoutOverlapping()`, and the `scheduler` container runs it.

```bash
docker compose logs -f queue          # watch jobs being processed
docker compose logs -f scheduler      # watch scheduled runs
docker compose exec app php artisan orders:cancel-stale   # run manually
docker compose exec app php artisan schedule:list
docker compose exec app php artisan queue:failed          # inspect failed jobs
```

> `queue:work` keeps code in memory. After changing code, run `docker compose restart queue`.

---

## Design notes

### Layering

- **Controllers** are thin: they take a Form Request, call a Service or Action, and return an API Resource.
- **Validation** lives in `app/Http/Requests/*`.
- **Business logic** lives in `app/Actions/*` (`PlaceOrderAction`, `CancelOrderAction`, `HandlePaymentWebhookAction`) and `app/Services/*` (`AuthService`, `ProductService`, `OrderService`, `ReportService`).
- **Output** goes through `app/Http/Resources/*`.
- **Authorization** uses `ProductPolicy` and `OrderPolicy` (attached to routes with `->can()`) and the `view-reports` Gate.

### Stock and concurrency (`PlaceOrderAction`)

1. One `DB::transaction()`.
2. `SELECT … FOR UPDATE` on all requested product rows, **in primary-key order** so concurrent orders cannot deadlock.
3. Check active status and stock. On failure, throw a `ValidationException`, which rolls back, releases the locks and returns 422.
4. Decrement stock, then insert the order and its lines. Each line snapshots `product_name`, `product_sku`, `unit_price` and `line_total`, so later price changes never affect existing orders.
5. Money is summed in integer cents to avoid float rounding.

When two customers order the last unit, the second transaction blocks on the row lock until the first commits, then sees `stock_quantity = 0` and fails with 422. `ConcurrentOrderTest` proves this with two real processes. Without `lockForUpdate()` the test fails. The column is also `UNSIGNED` as a final safety net.

### Webhook idempotency (`HandlePaymentWebhookAction`)

- The order row is locked `FOR UPDATE`, then the handler checks whether this `transaction_id` already exists. Concurrent duplicates for the same order are serialised.
- `payments.transaction_id` has a **UNIQUE index**. If a concurrent duplicate still gets through, the unique-constraint violation is caught and treated as "already processed".
- The raw payload is stored for auditing.
- Status changes go through `OrderStatus::canTransitionTo()`, so a payment can never "un-cancel" an order.

### Stale order cancellation (`CancelOrderAction`)

The action locks the order, re-checks that it is still `pending` (a webhook may have just paid it), then locks the products in id order and restocks them, including soft-deleted products. Each order uses its own transaction, so one failure never undoes the others.

### Report query (`ReportService`)

```sql
SELECT p.id, p.name, p.sku,
       SUM(oi.quantity)            AS quantity_sold,
       SUM(oi.line_total)          AS revenue,
       COUNT(DISTINCT oi.order_id) AS orders_count
FROM order_items oi
JOIN orders   o ON o.id = oi.order_id
JOIN products p ON p.id = oi.product_id
WHERE o.status IN ('paid','shipped') AND o.created_at BETWEEN ? AND ?
GROUP BY p.id, p.name, p.sku
ORDER BY quantity_sold DESC, p.id
LIMIT 5;
```

It is one query (the test asserts that exactly one query runs). `EXPLAIN` shows a range scan on `orders(status, created_at)`, then index lookups on `order_items(order_id, product_id)` and the `products` primary key.

### Schema and indexes

| Table            | Keys and indexes                                                                                     |
|------------------|--------------------------------------------------------------------------------------------------------|
| `users`          | unique `email`, index `role`                                                                           |
| `products`       | unique `sku`, index `name`, index `(status, deleted_at, name)`, soft deletes                            |
| `orders`         | FK `user_id`, index `(user_id, created_at)`, index `(status, created_at)`                               |
| `order_items`    | FK `order_id` (cascade), FK `product_id` (restrict), unique `(order_id, product_id)`, index `(product_id, order_id, quantity)` |
| `payments`       | FK `order_id`, **unique `transaction_id`**                                                             |

---

## Project structure

```
app/
├── Actions/
│   ├── Order/PlaceOrderAction.php        # transactional, row-locked ordering
│   ├── Order/CancelOrderAction.php       # cancel + restock
│   └── Payment/HandlePaymentWebhookAction.php
├── Console/Commands/CancelStaleOrders.php
├── Enums/                                # OrderStatus, ProductStatus, UserRole, PaymentOutcome
├── Exceptions/ApiExceptionRenderer.php   # consistent JSON errors
├── Http/
│   ├── Controllers/Api/                  # thin controllers
│   ├── Middleware/VerifyWebhookSignature.php
│   ├── Requests/                         # Form Requests (validation)
│   └── Resources/                        # API Resources (output)
├── Jobs/SendOrderConfirmationEmail.php
├── Mail/OrderConfirmationMail.php
├── Models/
├── Policies/                             # ProductPolicy, OrderPolicy
├── Services/                             # Auth, Product, Order, Report
└── Support/Money.php
database/{migrations,factories,seeders}
docker/{php,nginx,mysql}
docs/postman/order-management-api.postman_collection.json
routes/{api.php,console.php}
tests/Feature/
```

---

## Troubleshooting

| Problem                                              | Fix                                                                                     |
|------------------------------------------------------|-----------------------------------------------------------------------------------------|
| `port is already allocated`                          | Change `APP_PORT` / `FORWARD_DB_PORT` in `.env`, then `docker compose up -d`             |
| `Permission denied` on `storage/logs/laravel.log`    | Rebuild with your UID: `HOST_UID=$(id -u) HOST_GID=$(id -g) docker compose up -d --build`          |
| Tests fail with `Unknown database 'order_mgt_test'`  | The init script only runs on a fresh volume. Either `docker compose down -v && docker compose up -d`, or create it: `docker compose exec mysql mysql -uroot -proot -e "CREATE DATABASE order_mgt_test; GRANT ALL ON order_mgt_test.* TO 'order_mgt'@'%';"` |
| Webhook always returns 401                           | Sign the **exact raw body** with the same `PAYMENT_WEBHOOK_SECRET`; run `php artisan config:clear` after changing `.env` |
| Code changes not picked up by jobs                   | `docker compose restart queue`                                                          |
