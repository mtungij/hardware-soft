# POS sales orders and outstanding balances

In POS, **Print Order** saves the cart as an awaiting-payment order, opens the selected company paper format, and clears the completed draft. Sales → Orders retains the order for reprinting, retrieval or cancellation. Scan an ORD reference in the POS barcode field or search by reference or customer. POS asks before replacing an occupied cart and displays the saved and current checkout details for confirmation.

An order stores a company number, branch, salesperson, customer snapshot, selling locations and price, VAT, discount and unit snapshots. Stock remains available for actual sales. Sales orders are excluded from cash, receivables, stock, sales and profit. Conversion revalidates the checkout against the confirmed details, including live inventory and payment permissions. It locks the order and links it to one sale with a unique foreign key. A failed sale leaves the order awaiting payment. A cancelled sale preserves its completed source order.

## Payments

The former POS amount synchronizer replaced manually entered payments below the total. POS now preserves the entered tender and uses a separate **Credit — Outstanding Balance** choice. Full payment, mixed tender and full credit use the existing sale transaction. Credit requires an active registered customer for POS. Existing positive customer credit limits apply to the resulting outstanding exposure under the configured blocking policy.

Checkout records only actual receipts. The existing cashbook, payment-method snapshots, stock ledger, sales records and receivable allocations remain the accounting sources. The application uses these ledgers for accounting and reporting. Later repayments use the existing customer payment and allocation records and receive a payment receipt number. Sales receipts separate checkout amounts, later repayments and the current balance. Sales report collections by method describe the selected sales cohort. Cashbook collections use the date the money was received.

## Permissions

The migration adds the following permissions to roles which already have the matching sales grants. It preserves all existing grants and role assignments. Staff using only direct sales grants can be assigned the new order permissions through Roles & Permissions.

| New permission | Existing role grant |
| --- | --- |
| sales_orders.view | sales.view |
| sales_orders.create | sales.create |
| sales_orders.print | sales.create |
| sales_orders.convert | sales.create |
| sales_orders.cancel | sales.cancel |

## Deployment and rollback

Take a verified database backup before upgrading. Use the normal HARDEX code and asset deployment process with `umask 022`. Apply these migrations after the POS quotation and SMS release prerequisites. Use the exact allowlist to keep Stock Projection pending.

```bash
php artisan migrate --force --path=database/migrations/2026_12_05_000001_create_sales_orders.php
php artisan migrate --force --path=database/migrations/2026_12_05_000002_add_sales_order_permissions.php
```

Then rebuild configuration, route and view caches as `www-data` within the normal deployment workflow. The feature uses existing PHP GD and mPDF dependencies. Worker and scheduler configuration stays in the established deployment workflow.

The additive schema can remain in place during an application-code rollback. Preserve new orders and completed sales when planning recovery. Restoring a backup requires reconciling every payment, sale and stock movement written after the backup. Test the rollout on a private restored fixture and review results before production deployment.

## Validation commands

```bash
php -d memory_limit=128M vendor/bin/pest tests/Feature/SalesOrderCreditTest.php
ORDER_BROWSER=1 node tests/Browser/PosQuotation.mjs
ORDER_BROWSER=1 QUOTE_BROWSER_CACHED=1 QUOTE_BROWSER_MULTI_LOCATION=1 QUOTE_BROWSER_LARGE=1 node tests/Browser/PosQuotation.mjs
php -d memory_limit=128M tests/MySql/SalesOrderConcurrency.php
```

Use a disposable checkout with the deferred Stock Projection migrations excluded from the test migration set. For MySQL, seed an isolated test schema and set the existing `TEST_SAFE_DB_DATABASE`, `TEST_SAFE_DB_USERNAME` and `TEST_SAFE_DB_SOCKET` guards. The concurrency script exercises four simultaneous checkouts and four simultaneous repayments on the socket-verified schema.

## Implementation map

- Order models, migrations, pricing snapshots, history and print pages are under `app/Models/SalesOrder*`, `app/Services/SalesOrderService.php`, `app/Http/Controllers/SalesOrderController.php` and `resources/views/sales-orders`.
- POS checkout and order retrieval are in the existing POS Volt component and its order modals. Sale posting and customer repayment remain in `InventoryService` and `AccountingService`.
- The existing receipt and invoice templates, sale payment screen, cashbook and sales and profit reports use the corresponding sale and payment records.
