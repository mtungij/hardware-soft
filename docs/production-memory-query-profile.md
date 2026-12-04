# Dashboard query profile

This profile uses the synthetic MySQL 8.4.13 fixture with 240,000 stock movements, 24,000 sales, 96,000 sale items, 1,200 purchases and 24,000 sale payments. Both sources rendered the staff Dashboard with four CLI-server workers limited to 128 MiB per request. Each table ranks fingerprints by total Laravel database time in the captured request of a dedicated profiling run. The fingerprint is the SHA-256 digest of the parameterized SQL, abbreviated in the table and shown in full below.

Execution and repeat counts describe the observed request. An exact repeat has the same SQL and bindings. Rows examined, rows returned and MySQL statement time come from replaying each observed binding variant against the same private database. The profiler also executes `EXPLAIN ANALYZE` for safe SELECTs. Rows examined follows the server's statement counters. The iterator plan also shows the rows and loops below each materialized aggregate. Session writes were observed without replay. Profile overhead is excluded from the matched HTTP benchmark.

## Ranked queries

### Starting patch

| Rank | Application origin | Fingerprint | Runs | Duplicates | Laravel SQL ms | Rows examined | Rows returned | Access plan |
|---:|---|---|---:|---:|---:|---:|---:|---|
| 1 | FinancialReportService::stockValueByLocation | `7b46090ba0282294` | 1 | 0 | 1,492.06 | 1,200 | 2 | `<derived2>` ALL using `—` · `stock_movements` index using `stock_movements_dashboard_cover` · `products` eq_ref using `PRIMARY` |
| 2 | Dashboard stockOverview | `95f3dc9c1897445a` | 1 | 0 | 1,251.40 | 2,416 | 8 | `products` ALL using `—` · `<derived3>` ref using `<auto_key0>` · `stock_movements` index using `stock_movements_dashboard_cover` |
| 3 | Dashboard salesByCategoryChart | `e76d3c4c6477b647` | 1 | 0 | 1,002.06 | 312,001 | 1 | `sales` ref using `sales_dashboard_period` · `sale_items` ref using `sale_items_dashboard_cover` · `products` eq_ref using `PRIMARY` · `categories` eq_ref using `PRIMARY` |
| 4 | Dashboard topWholesaleCustomers | `17ea5b1161f0c78c` | 1 | 0 | 739.37 | 144,005 | 5 | `sales` ref using `sales_company_sale_number_unique` · `customers` eq_ref using `PRIMARY` · `sale_items` ref using `sale_items_dashboard_cover` |
| 5 | Dashboard topSellingProducts | `0a0cd796d3bd8fb0` | 1 | 0 | 541.28 | 120,006 | 6 | `sales` ref using `sales_dashboard_period` · `sale_items` ref using `sale_items_dashboard_cover` |
| 6 | FinancialReportService::stockReceivedToday | `709bedd251cb499c` | 1 | 0 | 486.23 | 240,000 | 1 | `stock_movements` index using `stock_movements_dashboard_cover` |
| 7 | Dashboard stockDistributionChart | `3cffc00388836674` | 1 | 0 | 452.94 | 240,000 | 2 | `stock_movements` index using `stock_movements_dashboard_cover` |
| 8 | Dashboard salesBreakdown | `75f007276dc10aef` | 1 | 0 | 251.65 | 44,000 | 1 | `sales` ref using `sales_company_sale_number_unique` · `sale_items` ref using `sale_items_dashboard_cover` |
| 9 | Dashboard recentTransactions | `71694afdcff577c0` | 1 | 0 | 246.84 | 24,005 | 5 | `sales` ref using `sales_company_sale_number_unique` |
| 10 | Dashboard Direct Stock In Today card | `f462df686b3219bd` | 1 | 0 | 244.65 | 240,000 | 1 | `stock_movements` ref using `stock_movements_dashboard_cover` |
| 11 | Dashboard topWholesaleProducts | `d957203614522024` | 1 | 0 | 226.92 | 48,005 | 5 | `sales` ref using `sales_dashboard_period` · `sale_items` ref using `sale_items_dashboard_cover` |
| 12 | Dashboard monthlyRevenueExpenseChart | `fbe2bcf5b1b7433e` | 1 | 0 | 191.24 | 24,000 | 5 | `sales` ref using `sales_company_sale_number_unique` |
| 13 | Dashboard todaySales | `b684c7b14d20c7ab` | 1 | 0 | 160.97 | 24,000 | 1 | `sales` ref using `sales_company_sale_number_unique` |
| 14 | Dashboard monthlySales | `2785f8161fcc147c` | 1 | 0 | 86.96 | 24,000 | 1 | `sales` ref using `sales_company_sale_number_unique` |
| 15 | Dashboard pending sales payments | `2a92f8578d0c7436` | 1 | 0 | 75.54 | 24,000 | 1 | `sales` ref using `sales_company_sale_number_unique` |
| 16 | Dashboard branch availability | `6ba0a3cff670045e` | 20 | 19 | 43.31 | 100 | 20 | `None` — using `—` · `cat` index using `name` · `sch` eq_ref using `catalog_id` · `tbl` eq_ref using `schema_id` · `col` eq_ref using `PRIMARY` · `ts` eq_ref using `PRIMARY` · `stat` const using `PRIMARY` |
| 17 | app/Http/Middleware/SetStaffLocale.php:37 | `6f6d540e90f98b5f` | 1 | 0 | 25.30 | 7,000 | 7 | `sales` range using `sales_dashboard_period` · `sale_items` ref using `sale_items_dashboard_cover` |
| 18 | Dashboard salesTrendChart revenue | `b9775d3b0385be33` | 1 | 0 | 12.88 | 1,400 | 7 | `sales` range using `sales_dashboard_period` |
| 19 | app/Services/PwaBrandingService.php:22 / app/Support/CompanyFeatures.php:19 | `7f907d7d0c80f10f` | 14 | 13 | 12.20 | 14 | 14 | `companies` const using `PRIMARY` |
| 20 | app/Http/Middleware/SetStaffLocale.php:37 | `9525c082936a548a` | 1 | 0 | 9.38 | 1,306 | 1,296 | `roles` ALL using `—` · `role_has_permissions` ref using `role_has_permissions_role_id_foreign` |

The Laravel kernel took 8376.73 ms. It recorded 7670.22 ms of database calls and 706.51 ms outside those calls. Livewire rendering took 7898.43 ms including database calls.

### Intermediate optimization pass

| Rank | Application origin | Fingerprint | Runs | Duplicates | Laravel SQL ms | Rows examined | Rows returned | Access plan |
|---:|---|---|---:|---:|---:|---:|---:|---|
| 1 | FinancialReportService::stockValueByLocation | `098268d92408a512` | 1 | 0 | 1,574.54 | — | 2 | `products` ALL using `—` · `<derived2>` ref using `<auto_key0>` · `stock_movements` index using `stock_movements_dashboard_cover` |
| 2 | resources/views/livewire/dashboard.blade.php:360 | `fe1b5881b4c43f5d` | 1 | 0 | 1,119.41 | — | 6 | `<derived2>` ALL using `—` · `<derived3>` ALL using `—` · `sale_items` ref using `sale_items_company_id_foreign` · `sales` eq_ref using `PRIMARY` |
| 3 | Dashboard salesByCategoryChart | `a42ee66b64bbc795` | 1 | 0 | 969.68 | — | 1 | `products` index using `products_category_id_foreign` · `categories` eq_ref using `PRIMARY` · `<derived2>` ref using `<auto_key0>` · `sale_items` ref using `sale_items_company_id_foreign` · `sales` eq_ref using `PRIMARY` |
| 4 | Dashboard stockOverview | `ba574c3f1c3917df` | 1 | 0 | 641.04 | — | 8 | `products` ALL using `—` · `<derived3>` ref using `<auto_key0>` · `<derived4>` ALL using `—` · `stock_movements` index using `stock_movements_dashboard_cover` |
| 5 | Dashboard stockDistributionChart | `3cffc00388836674` | 1 | 0 | 577.14 | — | 2 | `stock_movements` index using `stock_movements_dashboard_cover` |
| 6 | Dashboard topWholesaleCustomers | `cfa13ebc528c5db8` | 1 | 0 | 319.17 | — | 5 | `<derived2>` ALL using `—` · `customers` eq_ref using `PRIMARY` · `sales` ref using `sales_company_sale_number_unique` · `sale_items` ref using `sale_items_dashboard_cover` |
| 7 | Dashboard recentTransactions | `71694afdcff577c0` | 1 | 0 | 273.58 | — | 5 | `sales` ref using `sales_company_sale_number_unique` |
| 8 | Dashboard salesBreakdown | `75f007276dc10aef` | 1 | 0 | 199.73 | — | 1 | `sales` ref using `sales_company_sale_number_unique` · `sale_items` ref using `sale_items_dashboard_cover` |
| 9 | Dashboard monthlyRevenueExpenseChart | `fbe2bcf5b1b7433e` | 1 | 0 | 172.73 | — | 5 | `sales` ref using `sales_company_sale_number_unique` |
| 10 | Dashboard salesHeaderTotals | `a49928300c1103b6` | 1 | 0 | 136.67 | — | 1 | `sales` ref using `sales_company_sale_number_unique` |
| 11 | Dashboard pending sales payments | `2a92f8578d0c7436` | 1 | 0 | 94.28 | — | 1 | `sales` ref using `sales_company_sale_number_unique` |
| 12 | resources/views/livewire/dashboard.blade.php:221 | `23f0000577c92106` | 1 | 0 | 34.85 | — | 7 | `sales` range using `sales_dashboard_period` · `sale_items` ref using `sale_items_dashboard_cover` |
| 13 | PwaBrandingService::company | `7f907d7d0c80f10f` | 14 | 13 | 32.46 | — | 14 | `companies` const using `PRIMARY` |
| 14 | app/Http/Middleware/SetStaffLocale.php:37 SetStaffLocale::handle | `9525c082936a548a` | 1 | 0 | 12.53 | — | 1,296 | `roles` ALL using `—` · `role_has_permissions` ref using `role_has_permissions_role_id_foreign` |
| 15 | Dashboard salesTrendChart revenue | `d750fbd50b494162` | 1 | 0 | 11.49 | — | 7 | `sales` range using `sales_dashboard_period` |
| 16 | FinancialReportService::stockReceivedToday | `f558d87c7a49b7d0` | 1 | 0 | 8.90 | — | 1 | `stock_movements` range using `stock_movements_dashboard_receipts` |
| 17 | InventorySettings::current | `e6ae0fc91365c465` | 5 | 4 | 8.25 | — | 5 | `settings` ref using `settings_company_id_foreign` |
| 18 | Laravel database session middleware | `722746ee45951f01` | 1 | 0 | 6.98 | — | — | Write observed only |
| 19 | Dashboard recentTransactions | `19cf37a89c877a59` | 1 | 0 | 5.65 | — | 5 | `purchases` ALL using `—` |
| 20 | Dashboard monthlyRevenueExpenseChart | `d47c356a832d2c67` | 1 | 0 | 5.48 | — | 5 | `purchases` ALL using `—` |

The Laravel kernel took 7115.16 ms. It recorded 6313.39 ms of database calls and 801.77 ms outside those calls. Livewire rendering took 6472.27 ms including database calls. Dashboard rendering spent 233.59 ms outside database calls. The replayed top SELECTs recorded 0.00 ms of MySQL statement execution.

## Existing indexes considered by MySQL

The access plans identify the chosen indexes. This catalog also includes indexes MySQL considered in the captured plans. The receipt index was present only for the release candidate plans.

| Index | Table and ordered columns |
|---|---|
| `customers_company_id_foreign` | `customers (company_id)` |
| `products_category_id_foreign` | `products (category_id)` |
| `products_company_barcode_unique` | `products (company_id,barcode)` |
| `products_company_sku_unique` | `products (company_id,sku)` |
| `purchases_company_id_foreign` | `purchases (company_id)` |
| `role_has_permissions_role_id_foreign` | `role_has_permissions (role_id)` |
| `sale_items_company_id_foreign` | `sale_items (company_id)` |
| `sale_items_dashboard_cover` | `sale_items (sale_id,company_id,sale_type,product_id,quantity,unit_cost,line_total)` |
| `sale_items_product_id_foreign` | `sale_items (product_id)` |
| `sales_company_idempotency_key_unique` | `sales (company_id,idempotency_key)` |
| `sales_company_sale_number_unique` | `sales (company_id,sale_number)` |
| `sales_customer_id_foreign` | `sales (customer_id)` |
| `sales_dashboard_period` | `sales (company_id,status,sale_date)` |
| `settings_company_id_foreign` | `settings (company_id)` |
| `sm_company_idem_uq` | `stock_movements (company_id,idempotency_key)` |
| `stk_move_posting_ix` | `stock_movements (company_id,posting_reference)` |
| `stock_movements_dashboard_cover` | `stock_movements (company_id,stock_location_id,product_id,branch_id,movement_date,movement_type,quantity_in,quantity_out,quantity,unit_cost)` |
| `stock_movements_dashboard_receipts` | `stock_movements (company_id,movement_date,movement_type,stock_location_id,branch_id,quantity_in,quantity_out,quantity)` |
| `stock_movements_stock_location_id_foreign` | `stock_movements (stock_location_id)` |

## SQL and execution plans

### Starting patch

<details>
<summary>1. FinancialReportService::stockValueByLocation — 7b46090ba0282294</summary>

Fingerprint `7b46090ba02822944cf94b79dd7831644b52daac65bddc3fb8936cf49fb53eb4`.

```sql
select stock_location_id, SUM(signed_quantity) AS quantity,
                SUM(signed_quantity * CASE WHEN incoming_quantity > 0
                    THEN ROUND(1.0 * incoming_value / incoming_quantity, 6) ELSE 0 END) AS value from (select `stock_location_id`, `product_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity, SUM(CASE WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) AND unit_cost IS NOT NULL
                THEN quantity ELSE 0 END) AS incoming_quantity, SUM(CASE WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                THEN quantity * unit_cost ELSE 0 END) AS incoming_value from `stock_movements` force index (stock_movements_dashboard_cover) where `company_id` = ? and `stock_location_id` in (?, ?, ?, ?) and ((`stock_location_id` in (?, ?, ?) and `branch_id` = ?) or (`stock_location_id` in (?) and `branch_id` = ?)) and `product_id` in (select `id` from `products` where `company_id` = ? and `products`.`company_id` = ? and `products`.`deleted_at` is null) and `stock_movements`.`company_id` = ? group by `stock_location_id`, `product_id`) as `stock_balances` where `signed_quantity` > ? group by `stock_location_id`
```

```text
-> Table scan on <temporary>  (actual time=1450..1450 rows=2 loops=1)
    -> Aggregate using temporary table  (actual time=1450..1450 rows=2 loops=1)
        -> Table scan on stock_balances  (cost=170890..170907 rows=1185) (actual time=1448..1449 rows=1200 loops=1)
            -> Materialize  (cost=170890..170890 rows=1185) (actual time=1448..1448 rows=1200 loops=1)
                -> Filter: (sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end)) > '0')  (cost=170771 rows=1185) (actual time=0.933..1444 rows=1200 loops=1)
                    -> Group aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end)), sum((case when ((stock_movements.movement_type in ('purchase_in','purchase_receipt','internal_sale_in','transfer_in','transfer_cancel_in','adjustment_in','return_in','direct_stock_in','opening_stock','production_output','curing_release_in')) and (stock_movements.unit_cost is not null)) then stock_movements.quantity else 0 end)), sum((case when (stock_movements.movement_type in ('purchase_in','purchase_receipt','internal_sale_in','transfer_in','transfer_cancel_in','adjustment_in','return_in','direct_stock_in','opening_stock','production_output','curing_release_in')) then (stock_movements.quantity * stock_movements.unit_cost) else 0 end))  (cost=170771 rows=1185) (actual time=0.931..1443 rows=1200 loops=1)
                        -> Nested loop inner join  (cost=168592 rows=21787) (actual time=0.072..640 rows=240000 loops=1)
                            -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('2','1','3','4')) and (((stock_movements.branch_id = '1') and (stock_movements.stock_location_id in ('2','1','3'))) or ((stock_movements.branch_id = '2') and (stock_movements.stock_location_id = '4'))))  (cost=92338 rows=217871) (actual time=0.0566..405 rows=240000 loops=1)
                                -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=92338 rows=217871) (actual time=0.0533..294 rows=240000 loops=1)
                            -> Filter: ((products.company_id = '1') and (products.deleted_at is null))  (cost=0.25 rows=0.1) (actual time=622e-6..737e-6 rows=1 loops=240000)
                                -> Single-row index lookup on products using PRIMARY (id=stock_movements.product_id)  (cost=0.25 rows=1) (actual time=333e-6..368e-6 rows=1 loops=240000)
```

</details>

<details>
<summary>2. Dashboard stockOverview — 95f3dc9c1897445a</summary>

Fingerprint `95f3dc9c1897445ac9f06bcb8e4660989e98b559b1456614b4c8ed8aae5145d9`.

```sql
select `id`, `current_stock`, in_catalog * low_stock AS low_stock_in_catalog,
            SUM(in_catalog) OVER () AS total_products,
            SUM(CASE WHEN status = ? THEN in_catalog ELSE 0 END) OVER () AS active_products,
            SUM(CASE WHEN current_stock <= 0 THEN in_catalog ELSE 0 END) OVER () AS out_of_stock_products,
            SUM(in_catalog * low_stock) OVER () AS low_stock_products,
            SUM(CASE WHEN store_quantity > 0 THEN 1 ELSE 0 END) OVER () AS main_store_stock_items,
            SUM(CASE WHEN dispensing_quantity > 0 THEN 1 ELSE 0 END) OVER () AS dispensing_stock_items from (select `products`.`id`, `products`.`name`, `products`.`status`, COALESCE(stock_balances.signed_quantity, 0) AS current_stock, stock_balances.store_quantity, stock_balances.dispensing_quantity, CASE WHEN COALESCE(stock_balances.signed_quantity, 0) <= COALESCE(products.reorder_level, 0) THEN 1 ELSE 0 END AS low_stock, 1 AS in_catalog from `products` left join (select `product_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity, SUM(CASE WHEN stock_location_id IN (?) THEN (CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) ELSE 0 END) AS store_quantity, SUM(CASE WHEN stock_location_id IN (?, ?, ?) THEN (CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) ELSE 0 END) AS dispensing_quantity from `stock_movements` force index (stock_movements_dashboard_cover) where `stock_location_id` in (?, ?, ?, ?) and `stock_movements`.`company_id` = ? group by `product_id`) as `stock_balances` on `stock_balances`.`product_id` = `products`.`id` where `products`.`company_id` = ? and `products`.`deleted_at` is null) as `stock` order by `low_stock_in_catalog` desc, `name` asc, `id` asc limit 8
```

```text
-> Limit: 8 row(s)  (actual time=1054..1054 rows=8 loops=1)
    -> Sort: low_stock_in_catalog DESC, stock.`name`, stock.id  (actual time=1054..1054 rows=8 loops=1)
        -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1051..1052 rows=1208 loops=1)
            -> Temporary table  (cost=0..0 rows=0) (actual time=1051..1051 rows=1208 loops=1)
                -> Window aggregate with buffering: sum(```(case when (stock_balances.dispensing_quantity > 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1049..1051 rows=1208 loops=1)
                    -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1043..1043 rows=1208 loops=1)
                        -> Temporary table  (cost=0..0 rows=0) (actual time=1043..1043 rows=1208 loops=1)
                            -> Window aggregate with buffering: sum(```(case when (stock_balances.store_quantity > 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1041..1043 rows=1208 loops=1)
                                -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1036..1036 rows=1208 loops=1)
                                    -> Temporary table  (cost=0..0 rows=0) (actual time=1036..1036 rows=1208 loops=1)
                                        -> Window aggregate with buffering: sum(```(1 * (case when (coalesce(stock_balances.signed_quantity,0) <= coalesce(products.reorder_level,0)) then 1 else 0 end))```) OVER ()   (cost=0 rows=0) (actual time=1034..1035 rows=1208 loops=1)
                                            -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1027..1028 rows=1208 loops=1)
                                                -> Temporary table  (cost=0..0 rows=0) (actual time=1027..1027 rows=1208 loops=1)
                                                    -> Window aggregate with buffering: sum(```(case when (coalesce(stock_balances.signed_quantity,0) <= 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1025..1027 rows=1208 loops=1)
                                                        -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1019..1019 rows=1208 loops=1)
                                                            -> Temporary table  (cost=0..0 rows=0) (actual time=1019..1019 rows=1208 loops=1)
                                                                -> Window aggregate with buffering: sum(```(case when (products.````status```` = 'active') then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1016..1018 rows=1208 loops=1)
                                                                    -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1011..1011 rows=1208 loops=1)
                                                                        -> Temporary table  (cost=0..0 rows=0) (actual time=1011..1011 rows=1208 loops=1)
                                                                            -> Window aggregate with buffering: sum(1) OVER ()   (cost=0 rows=0) (actual time=1009..1010 rows=1208 loops=1)
                                                                                -> Nested loop left join  (cost=5571 rows=0) (actual time=1000..1003 rows=1208 loops=1)
                                                                                    -> Filter: ((products.company_id = '1') and (products.deleted_at is null))  (cost=125 rows=121) (actual time=0.0338..1.53 rows=1208 loops=1)
                                                                                        -> Table scan on products  (cost=125 rows=1208) (actual time=0.0317..1.3 rows=1208 loops=1)
                                                                                    -> Index lookup on stock_balances using <auto_key0> (product_id=products.id)  (cost=0.251..45.2 rows=180) (actual time=0.829..0.829 rows=0.993 loops=1208)
                                                                                        -> Materialize  (cost=0..0 rows=0) (actual time=1000..1000 rows=1200 loops=1)
                                                                                            -> Table scan on <temporary>  (actual time=999..999 rows=1200 loops=1)
                                                                                                -> Aggregate using temporary table  (actual time=999..999 rows=1200 loops=1)
                                                                                                    -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('1','2','3','4')))  (cost=92430 rows=217871) (actual time=0.0412..259 rows=240000 loops=1)
                                                                                                        -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=92430 rows=217871) (actual time=0.04..212 rows=240000 loops=1)
```

</details>

<details>
<summary>3. Dashboard salesByCategoryChart — e76d3c4c6477b647</summary>

Fingerprint `e76d3c4c6477b647bc571c21b264a0e1c6c8aedc159ba1c2f7c27d92931b099c`.

```sql
select coalesce(categories.name, 'Uncategorized') as category_name, sum(sale_items.line_total) as total_sales from `sale_items` inner join (select `sales`.`id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` inner join `products` on `products`.`id` = `sale_items`.`product_id` left join `categories` on `categories`.`id` = `products`.`category_id` where `sale_items`.`company_id` = ? group by `category_name` order by `total_sales` desc limit 8
```

```text
-> Limit: 8 row(s)  (actual time=870..870 rows=1 loops=1)
    -> Sort: total_sales DESC, limit input to 8 row(s) per chunk  (actual time=870..870 rows=1 loops=1)
        -> Table scan on <temporary>  (actual time=870..870 rows=1 loops=1)
            -> Aggregate using temporary table  (actual time=870..870 rows=1 loops=1)
                -> Nested loop left join  (cost=42075 rows=47292) (actual time=0.0907..725 rows=96000 loops=1)
                    -> Nested loop inner join  (cost=25523 rows=47292) (actual time=0.0834..675 rows=96000 loops=1)
                        -> Nested loop inner join  (cost=8971 rows=47292) (actual time=0.0682..270 rows=96000 loops=1)
                            -> Covering index lookup on sales using sales_dashboard_period (company_id='1', status='completed')  (cost=1200 rows=11918) (actual time=0.045..21.2 rows=24000 loops=1)
                            -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.255 rows=3.97) (actual time=0.00768..0.00988 rows=4 loops=24000)
                        -> Single-row index lookup on products using PRIMARY (id=sale_items.product_id)  (cost=0.25 rows=1) (actual time=0.00397..0.00401 rows=1 loops=96000)
                    -> Single-row index lookup on categories using PRIMARY (id=products.category_id)  (cost=0.25 rows=1) (actual time=273e-6..310e-6 rows=1 loops=96000)
```

</details>

<details>
<summary>4. Dashboard topWholesaleCustomers — 17ea5b1161f0c78c</summary>

Fingerprint `17ea5b1161f0c78c0f4448a15dcb4d3435f2f8a5408928dcbcf6c301b488eece`.

```sql
select `customers`.`id`, `customers`.`name`, sum(sale_items.line_total) as wholesale_total from `customers` inner join (select `sales`.`id`, `sales`.`customer_id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`customer_id` = `customers`.`id` inner join `sale_items` on `sale_items`.`sale_id` = `dashboard_sales`.`id` where `sale_items`.`sale_type` = ? and `customers`.`company_id` = ? group by `customers`.`id`, `customers`.`name` order by `wholesale_total` desc limit 5
```

```text
-> Limit: 5 row(s)  (actual time=799..799 rows=5 loops=1)
    -> Sort: wholesale_total DESC, limit input to 5 row(s) per chunk  (actual time=799..799 rows=5 loops=1)
        -> Table scan on <temporary>  (actual time=796..797 rows=4000 loops=1)
            -> Aggregate using temporary table  (actual time=796..796 rows=4000 loops=1)
                -> Nested loop inner join  (cost=4591 rows=7864) (actual time=0.228..688 rows=24000 loops=1)
                    -> Nested loop inner join  (cost=2004 rows=3973) (actual time=0.201..362 rows=24000 loops=1)
                        -> Filter: ((sales.`status` = 'completed') and (sales.customer_id is not null))  (cost=614 rows=3973) (actual time=0.18..158 rows=24000 loops=1)
                            -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=614 rows=11918) (actual time=0.175..139 rows=24000 loops=1)
                        -> Filter: (customers.company_id = '1')  (cost=0.25 rows=1) (actual time=0.00795..0.00811 rows=1 loops=24000)
                            -> Single-row index lookup on customers using PRIMARY (id=sales.customer_id)  (cost=0.25 rows=1) (actual time=0.00755..0.0076 rows=1 loops=24000)
                    -> Filter: (sale_items.sale_type = 'wholesale')  (cost=0.255 rows=1.98) (actual time=0.0114..0.0131 rows=1 loops=24000)
                        -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id)  (cost=0.255 rows=3.96) (actual time=0.00907..0.0116 rows=4 loops=24000)
```

</details>

<details>
<summary>5. Dashboard topSellingProducts — 0a0cd796d3bd8fb0</summary>

Fingerprint `0a0cd796d3bd8fb0cb1a522bf46fc79326929aa6b42339e8ef67a84b9faa4d1d`.

```sql
select sale_items.product_id, sum(sale_items.quantity) as quantity_sold, sum(sale_items.line_total) as total_sales, sum(sale_items.line_total - (sale_items.quantity * sale_items.unit_cost)) as profit_amount from `sale_items` inner join (select `sales`.`id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? group by `sale_items`.`product_id` order by `quantity_sold` desc limit 6
```

```text
-> Limit: 6 row(s)  (actual time=387..387 rows=6 loops=1)
    -> Sort: quantity_sold DESC, limit input to 6 row(s) per chunk  (actual time=387..387 rows=6 loops=1)
        -> Table scan on <temporary>  (actual time=387..387 rows=1200 loops=1)
            -> Aggregate using temporary table  (actual time=387..387 rows=1200 loops=1)
                -> Nested loop inner join  (cost=8971 rows=47292) (actual time=0.0667..240 rows=96000 loops=1)
                    -> Covering index lookup on sales using sales_dashboard_period (company_id='1', status='completed')  (cost=1200 rows=11918) (actual time=0.0412..16.7 rows=24000 loops=1)
                    -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.255 rows=3.97) (actual time=0.00705..0.0088 rows=4 loops=24000)
```

</details>

<details>
<summary>6. FinancialReportService::stockReceivedToday — 709bedd251cb499c</summary>

Fingerprint `709bedd251cb499c1583852d3bb78e217c0ec46a14ca9a731c814eb3ee98b495`.

```sql
select SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity from `stock_movements` force index (stock_movements_dashboard_cover) where `stock_location_id` in (?, ?, ?, ?) and `movement_type` in (?, ?) and date(`movement_date`) = ? and `stock_movements`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=79358 rows=1) (actual time=531..531 rows=1 loops=1)
    -> Aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end))  (cost=79358 rows=1) (actual time=531..531 rows=1 loops=1)
        -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('2','1','3','4')) and (stock_movements.movement_type in ('purchase_in','purchase_receipt')) and (cast(stock_movements.movement_date as date) = '2026-11-25'))  (cost=75001 rows=43574) (actual time=0.0798..528 rows=1714 loops=1)
            -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=75001 rows=217871) (actual time=0.0705..276 rows=240000 loops=1)
```

</details>

<details>
<summary>7. Dashboard stockDistributionChart — 3cffc00388836674</summary>

Fingerprint `3cffc003888366749db54fce6125e7032ae52fcf36069708be60e39d2cfcde46`.

```sql
select `stock_location_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity from `stock_movements` force index (stock_movements_dashboard_cover) where `stock_location_id` in (?, ?, ?, ?) and `stock_movements`.`company_id` = ? group by `stock_location_id`
```

```text
-> Group aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end))  (cost=114218 rows=1) (actual time=356..674 rows=2 loops=1)
    -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('1','2','3','4')))  (cost=92430 rows=217871) (actual time=0.0848..334 rows=240000 loops=1)
        -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=92430 rows=217871) (actual time=0.0824..279 rows=240000 loops=1)
```

</details>

<details>
<summary>8. Dashboard salesBreakdown — 75f007276dc10aef</summary>

Fingerprint `75f007276dc10aefba49934928852d7f536826702b16eac32c7f13a45917c8ef`.

```sql
select SUM(CASE WHEN sale_items.sale_type = 'retail' THEN sale_items.line_total ELSE 0 END) AS retail_month,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' THEN sale_items.line_total ELSE 0 END) AS wholesale_month,
            SUM(CASE WHEN sale_items.sale_type = 'retail' AND dashboard_sales.sale_date >= ? THEN sale_items.line_total ELSE 0 END) AS retail_today,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' AND dashboard_sales.sale_date >= ? THEN sale_items.line_total ELSE 0 END) AS wholesale_today, SUM(sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0)) AS profit_month,
            SUM(CASE WHEN dashboard_sales.sale_date >= ? THEN sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0) ELSE 0 END) AS profit_today from `sale_items` inner join (select `sales`.`id`, `sales`.`sale_date` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`sale_date` >= ? and `sales`.`sale_date` < ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=724 rows=1) (actual time=217..217 rows=1 loops=1)
    -> Aggregate: sum((case when (sale_items.sale_type = 'retail') then sale_items.line_total else 0 end)), sum((case when (sale_items.sale_type = 'wholesale') then sale_items.line_total else 0 end)), sum((case when ((sale_items.sale_type = 'retail') and (sales.sale_date >= '2026-11-25')) then sale_items.line_total else 0 end)), sum((case when ((sale_items.sale_type = 'wholesale') and (sales.sale_date >= '2026-11-25')) then sale_items.line_total else 0 end)), sum((sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0)))), sum((case when (sales.sale_date >= '2026-11-25') then (sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0))) else 0 end))  (cost=724 rows=1) (actual time=217..217 rows=1 loops=1)
        -> Nested loop inner join  (cost=549 rows=1751) (actual time=0.176..170 rows=20000 loops=1)
            -> Filter: ((sales.`status` = 'completed') and (sales.sale_date >= DATE'2026-11-01') and (sales.sale_date < DATE'2026-11-26'))  (cost=261 rows=441) (actual time=0.152..110 rows=5000 loops=1)
                -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=261 rows=11918) (actual time=0.148..99.1 rows=24000 loops=1)
            -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.256 rows=3.97) (actual time=0.00794..0.0103 rows=4 loops=5000)
```

</details>

<details>
<summary>9. Dashboard recentTransactions — 71694afdcff577c0</summary>

Fingerprint `71694afdcff577c0ccfcbcce74d4e5e9dcfab876b2acffd5874a11844c3665a9`.

```sql
select * from `sales` where `sales`.`company_id` = ? and `sales`.`company_id` = ? order by `created_at` desc limit 5
```

```text
-> Limit: 5 row(s)  (cost=1409 rows=5) (actual time=206..206 rows=5 loops=1)
    -> Sort: sales.created_at DESC, limit input to 5 row(s) per chunk  (cost=1409 rows=11918) (actual time=206..206 rows=5 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=1409 rows=11918) (actual time=1.04..177 rows=24000 loops=1)
```

</details>

<details>
<summary>10. Dashboard Direct Stock In Today card — f462df686b3219bd</summary>

Fingerprint `f462df686b3219bd0bd47e93ae2324983caf700babd54458107c3334c9f294a5`.

```sql
select count(*) as `aggregate` from `stock_movements` where `company_id` = ? and `movement_type` = ? and date(`movement_date`) = ? and `stock_movements`.`company_id` = ?
```

```text
-> Aggregate: count(0)  (cost=2451 rows=1) (actual time=158..158 rows=1 loops=1)
    -> Filter: ((stock_movements.movement_type = 'direct_stock_in') and (cast(stock_movements.movement_date as date) = '2026-11-25'))  (cost=1362 rows=10894) (actual time=158..158 rows=0 loops=1)
        -> Covering index lookup on stock_movements using stock_movements_dashboard_cover (company_id='1')  (cost=1362 rows=108935) (actual time=0.0326..129 rows=240000 loops=1)
```

</details>

<details>
<summary>11. Dashboard topWholesaleProducts — d957203614522024</summary>

Fingerprint `d9572036145220243415e7b836a390c92472388427d7a2a7a95b2a43696be5d1`.

```sql
select product_id, sum(quantity) as quantity_sold, sum(line_total) as wholesale_total from `sale_items` where `sale_type` = ? and `sale_id` in (select `sales`.`id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) and `sale_items`.`company_id` = ? group by `product_id` order by `wholesale_total` desc limit 5
```

```text
-> Limit: 5 row(s)  (actual time=279..279 rows=5 loops=1)
    -> Sort: wholesale_total DESC, limit input to 5 row(s) per chunk  (actual time=279..279 rows=5 loops=1)
        -> Table scan on <temporary>  (actual time=279..279 rows=1200 loops=1)
            -> Aggregate using temporary table  (actual time=279..279 rows=1200 loops=1)
                -> Nested loop inner join  (cost=6565 rows=23655) (actual time=0.0648..235 rows=24000 loops=1)
                    -> Covering index lookup on sales using sales_dashboard_period (company_id='1', status='completed')  (cost=1200 rows=11918) (actual time=0.0421..24.9 rows=24000 loops=1)
                    -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1', sale_type='wholesale')  (cost=0.252 rows=1.98) (actual time=0.00703..0.00835 rows=1 loops=24000)
```

</details>

<details>
<summary>12. Dashboard monthlyRevenueExpenseChart — fbe2bcf5b1b7433e</summary>

Fingerprint `fbe2bcf5b1b7433e390a1233697fb02a03f5f69d30d5184e9f53fadd976758d5`.

```sql
select SUBSTR(sale_date, 1, 7) AS calendar_month, SUM(total_amount) AS amount from `sales` where `sales`.`company_id` = ? and `status` = ? and `sale_date` >= ? and `sale_date` < ? and `sales`.`company_id` = ? group by `calendar_month`
```

```text
-> Table scan on <temporary>  (actual time=183..183 rows=5 loops=1)
    -> Aggregate using temporary table  (actual time=183..183 rows=5 loops=1)
        -> Filter: ((sales.`status` = 'completed') and (sales.sale_date >= DATE'2026-06-01') and (sales.sale_date < DATE'2026-12-01'))  (cost=261 rows=441) (actual time=0.163..135 rows=24000 loops=1)
            -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=261 rows=11918) (actual time=0.158..119 rows=24000 loops=1)
```

</details>

<details>
<summary>13. Dashboard todaySales — b684c7b14d20c7ab</summary>

Fingerprint `b684c7b14d20c7abb751cab0416ff5a814f61d9d51c50c14a03a7b6edf2ff5da`.

```sql
select sum(`total_amount`) as `aggregate` from `sales` where `sales`.`company_id` = ? and `status` = ? and date(`sale_date`) = ? and `sales`.`company_id` = ?
```

```text
-> Aggregate: sum(sales.total_amount)  (cost=1011 rows=1) (actual time=147..147 rows=1 loops=1)
    -> Filter: ((sales.`status` = 'completed') and (cast(sales.sale_date as date) = '2026-11-25'))  (cost=614 rows=3973) (actual time=0.174..146 rows=200 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=614 rows=11918) (actual time=0.166..132 rows=24000 loops=1)
```

</details>

<details>
<summary>14. Dashboard monthlySales — 2785f8161fcc147c</summary>

Fingerprint `2785f8161fcc147c2a362d01b30e04bf2499e6cc95daae25d77444a07cb9cc80`.

```sql
select sum(`total_amount`) as `aggregate` from `sales` where `sales`.`company_id` = ? and `status` = ? and month(`sale_date`) = ? and year(`sale_date`) = ? and `sales`.`company_id` = ?
```

```text
-> Aggregate: sum(sales.total_amount)  (cost=1011 rows=1) (actual time=129..129 rows=1 loops=1)
    -> Filter: ((sales.`status` = 'completed') and (month(sales.sale_date) = '11') and (year(sales.sale_date) = '2026'))  (cost=614 rows=3973) (actual time=0.165..127 rows=5000 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=614 rows=11918) (actual time=0.159..116 rows=24000 loops=1)
```

</details>

<details>
<summary>15. Dashboard pending sales payments — 2a92f8578d0c7436</summary>

Fingerprint `2a92f8578d0c7436240e2ccdd9aedfbdb371cf9641a5527bcfd79b0c00326593`.

```sql
select count(*) as `aggregate` from `sales` where `status` = ? and `payment_status` in (?, ?) and `sales`.`company_id` = ?
```

```text
-> Aggregate: count(0)  (cost=614 rows=1) (actual time=120..120 rows=1 loops=1)
    -> Filter: ((sales.`status` = 'completed') and (sales.payment_status in ('unpaid','partial')))  (cost=415 rows=1986) (actual time=120..120 rows=0 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=415 rows=11918) (actual time=0.148..105 rows=24000 loops=1)
```

</details>

<details>
<summary>16. Dashboard branch availability — 6ba0a3cff670045e</summary>

Fingerprint `6ba0a3cff670045e8e4038018a4e50b08fa92138de40bd8f380e4bbbbc0ebb43`.

```sql
select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'branches' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
```

```text
-> Rows fetched before execution  (cost=0..0 rows=1) (actual time=78e-6..184e-6 rows=1 loops=1)
-> Select #2 (subquery in projection; run only once)
    -> Limit: 1 row(s)  (cost=2.47 rows=0.637) (actual time=0.0614..0.0615 rows=1 loops=1)
        -> Nested loop left join  (cost=2.47 rows=0.637) (actual time=0.0605..0.0605 rows=1 loops=1)
            -> Nested loop left join  (cost=2.25 rows=0.637) (actual time=0.0551..0.0551 rows=1 loops=1)
                -> Nested loop left join  (cost=2.02 rows=0.637) (actual time=0.0536..0.0536 rows=1 loops=1)
                    -> Nested loop inner join  (cost=1.8 rows=0.637) (actual time=0.0473..0.0473 rows=1 loops=1)
                        -> Nested loop inner join  (cost=1.45 rows=1) (actual time=0.0237..0.0237 rows=1 loops=1)
                            -> Covering index scan on cat using name  (cost=1.1 rows=1) (actual time=0.0125..0.0125 rows=1 loops=1)
                            -> Single-row covering index lookup on sch using catalog_id (catalog_id=cat.id, name=database())  (cost=0.35 rows=1) (actual time=0.0102..0.0102 rows=1 loops=1)
                        -> Filter: ((tbl.`type` in ('BASE TABLE','SYSTEM VERSIONED')) and (0 <> can_access_table(sch.`name`,tbl.`name`)) and (0 <> is_visible_dd_object(tbl.hidden)))  (cost=0.314 rows=0.637) (actual time=0.0228..0.0228 rows=1 loops=1)
                            -> Single-row index lookup on tbl using schema_id (schema_id=sch.id, name='branches')  (cost=0.314 rows=1) (actual time=0.0168..0.0168 rows=1 loops=1)
                    -> Single-row covering index lookup on col using PRIMARY (id=tbl.collation_id)  (cost=0.407 rows=1) (actual time=0.00593..0.00593 rows=1 loops=1)
                -> Single-row covering index lookup on ts using PRIMARY (id=tbl.tablespace_id)  (cost=0.407 rows=1) (actual time=0.00103..0.00103 rows=0 loops=1)
            -> Constant row from stat  (cost=0.407..0.407 rows=1) (actual time=0.00392..0.00392 rows=0 loops=1)
```

</details>

<details>
<summary>17. app/Http/Middleware/SetStaffLocale.php:37 — 6f6d540e90f98b5f</summary>

Fingerprint `6f6d540e90f98b5f282e14407c4005de894ba589bb09ee29f12ae269f5370bbc`.

```sql
select `trend_sales`.`sale_date`, SUM(sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0)) AS profit from `sale_items` inner join (select `sales`.`id`, `sales`.`sale_date` from `sales` where `sales`.`company_id` = ? and `status` = ? and `sale_date` between ? and ? and `sales`.`company_id` = ?) as `trend_sales` on `trend_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? group by `trend_sales`.`sale_date`
```

```text
-> Group aggregate: sum((sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0))))  (cost=1750 rows=74.5) (actual time=2.36..13.1 rows=7 loops=1)
    -> Nested loop inner join  (cost=1194 rows=5555) (actual time=0.1..10.9 rows=5600 loops=1)
        -> Filter: ((sales.company_id = '1') and (sales.`status` = 'completed') and (sales.sale_date between '2026-11-19' and '2026-11-25'))  (cost=281 rows=1400) (actual time=0.0759..1.46 rows=1400 loops=1)
            -> Covering index range scan on sales using sales_dashboard_period over (company_id = 1 AND status = 'completed' AND '2026-11-19' <= sale_date <= '2026-11-25')  (cost=281 rows=1400) (actual time=0.0681..0.852 rows=1400 loops=1)
        -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.256 rows=3.97) (actual time=0.00511..0.00634 rows=4 loops=1400)
```

</details>

<details>
<summary>18. Dashboard salesTrendChart revenue — b9775d3b0385be33</summary>

Fingerprint `b9775d3b0385be33f3993e3b04ca16ece7a3b8762ad5c0c57f4e37974971021f`.

```sql
select `sale_date`, SUM(total_amount) AS total_amount from `sales` where `sales`.`company_id` = ? and `status` = ? and `sale_date` between ? and ? and `sales`.`company_id` = ? group by `sale_date`
```

```text
-> Group aggregate: sum(sales.total_amount)  (cost=770 rows=154) (actual time=1.4..9.11 rows=7 loops=1)
    -> Index range scan on sales using sales_dashboard_period over (company_id = 1 AND status = 'completed' AND '2026-11-19' <= sale_date <= '2026-11-25'), with index condition: ((sales.company_id = '1') and (sales.`status` = 'completed') and (sales.sale_date between '2026-11-19' and '2026-11-25'))  (cost=630 rows=1400) (actual time=0.23..8.78 rows=1400 loops=1)
```

</details>

<details>
<summary>19. app/Services/PwaBrandingService.php:22 / app/Support/CompanyFeatures.php:19 — 7f907d7d0c80f10f</summary>

Fingerprint `7f907d7d0c80f10f769eac6c89fb8ee649db1e201c4e072d022473a0c0499e9f`.

```sql
select * from `companies` where `companies`.`id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=0..0 rows=1) (actual time=0.00154..0.00163 rows=1 loops=1)
    -> Rows fetched before execution  (cost=0..0 rows=1) (actual time=109e-6..109e-6 rows=1 loops=1)
```

</details>

<details>
<summary>20. app/Http/Middleware/SetStaffLocale.php:37 — 9525c082936a548a</summary>

Fingerprint `9525c082936a548ac48b08156c464016ca1f69da56d42f543382466000fd85e6`.

```sql
select `roles`.*, `role_has_permissions`.`permission_id` as `pivot_permission_id`, `role_has_permissions`.`role_id` as `pivot_role_id` from `roles` inner join `role_has_permissions` on `roles`.`id` = `role_has_permissions`.`role_id` where `role_has_permissions`.`permission_id` in (1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62, 63, 64, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 79, 80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 94, 95, 96, 97, 98, 99, 100, 101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112, 113, 114, 115, 116, 117, 118, 119, 120, 121, 122, 123, 124, 125, 126, 127, 128, 129, 130, 131, 132, 133, 134, 135, 136, 137, 138, 139, 140, 141, 142, 143, 144, 145, 146, 147, 148, 149, 150, 151, 152, 153, 154, 155, 156, 157, 158, 159, 160, 161, 162, 163, 164, 165, 166, 167, 168, 169, 170, 171, 172, 173, 174, 175, 176, 177, 178, 179, 180, 181, 182, 183, 184, 185, 186, 187, 188, 189, 190, 191, 192, 193, 194, 195, 196, 197, 198, 199, 200, 201, 202, 203, 204, 205, 206, 207, 208, 209, 210, 211, 212, 213, 214, 215, 216, 217, 218, 219, 220, 221, 222, 223, 224, 225, 226, 227, 228, 229, 230, 231, 232, 233, 234, 235, 236, 237, 238, 239, 240, 241, 242, 243, 244, 245, 246, 247, 248, 249, 250, 251, 252, 253, 254, 255, 256, 257, 258, 259, 260, 261, 262, 263, 264, 265, 266, 267, 268, 269, 270, 271, 272, 273, 274, 275, 276, 277, 278, 279, 280, 281, 282, 283, 284, 285, 286, 287, 288, 289, 290, 291, 292, 293, 294, 295, 296, 297, 298, 299, 300, 301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311, 312, 313, 314, 315, 316, 317, 318, 319, 320, 321, 322, 323, 324, 325, 326, 327, 328, 329, 330, 331, 332, 333, 334, 335, 336, 337, 338, 339, 340, 341, 342, 343, 344, 345, 346, 347, 348, 349, 350, 351, 352, 353, 354, 355, 356, 357, 358, 359, 360, 361, 362, 363, 364, 365, 366, 367, 368)
```

```text
-> Nested loop inner join  (cost=149 rows=1227) (actual time=0.055..1.19 rows=1296 loops=1)
    -> Table scan on roles  (cost=1.25 rows=10) (actual time=0.0298..0.0533 rows=10 loops=1)
    -> Filter: (role_has_permissions.permission_id in (1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61,62,63,64,65,66,67,68,69,70,71,72,73,74,75,76,77,78,79,80,81,82,83,84,85,86,87,88,89,90,91,92,93,94,95,96,97,98,99,100,101,102,103,104,105,106,107,108,109,110,111,112,113,114,115,116,117,118,119,120,121,122,123,124,125,126,127,128,129,130,131,132,133,134,135,136,137,138,139,140,141,142,143,144,145,146,147,148,149,150,151,152,153,154,155,156,157,158,159,160,161,162,163,164,165,166,167,168,169,170,171,172,173,174,175,176,177,178,179,180,181,182,183,184,185,186,187,188,189,190,191,192,193,194,195,196,197,198,199,200,201,202,203,204,205,206,207,208,209,210,211,212,213,214,215,216,217,218,219,220,221,222,223,224,225,226,227,228,229,230,231,232,233,234,235,236,237,238,239,240,241,242,243,244,245,246,247,248,249,250,251,252,253,254,255,256,257,258,259,260,261,262,263,264,265,266,267,268,269,270,271,272,273,274,275,276,277,278,279,280,281,282,283,284,285,286,287,288,289,290,291,292,293,294,295,296,297,298,299,300,301,302,303,304,305,306,307,308,309,310,311,312,313,314,315,316,317,318,319,320,321,322,323,324,325,326,327,328,329,330,331,332,333,334,335,336,337,338,339,340,341,342,343,344,345,346,347,348,349,350,351,352,353,354,355,356,357,358,359,360,361,362,363,364,365,366,367,368))  (cost=1.58 rows=123) (actual time=0.0282..0.103 rows=130 loops=10)
        -> Covering index lookup on role_has_permissions using role_has_permissions_role_id_foreign (role_id=roles.id)  (cost=1.58 rows=144) (actual time=0.0276..0.0773 rows=130 loops=10)
```

</details>

### Intermediate optimization pass

<details>
<summary>1. FinancialReportService::stockValueByLocation — 098268d92408a512</summary>

Fingerprint `098268d92408a5120cdb99e25fba0a7d22c2f7336892b8c0be78115bae185eb1`.

```sql
select stock_location_id, SUM(signed_quantity) AS quantity,
                SUM(signed_quantity * CASE WHEN incoming_quantity > 0
                    THEN ROUND(1.0 * incoming_value / incoming_quantity, 6) ELSE 0 END) AS value from (select `stock_location_id`, `product_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity, SUM(CASE WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) AND unit_cost IS NOT NULL
                THEN quantity ELSE 0 END) AS incoming_quantity, SUM(CASE WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                THEN quantity * unit_cost ELSE 0 END) AS incoming_value from `stock_movements` force index (stock_movements_dashboard_cover) where `company_id` = ? and `stock_location_id` in (?, ?, ?, ?) and ((`stock_location_id` in (?, ?, ?) and `branch_id` = ?) or (`stock_location_id` in (?) and `branch_id` = ?)) and `stock_movements`.`company_id` = ? group by `stock_location_id`, `product_id`) as `stock_balances` inner join (select `id` from `products` where `company_id` = ? and `products`.`company_id` = ? and `products`.`deleted_at` is null) as `valuation_products` on `valuation_products`.`id` = `stock_balances`.`product_id` where `signed_quantity` > ? group by `stock_location_id`
```

```text
-> Table scan on <temporary>  (actual time=1709..1709 rows=2 loops=1)
    -> Aggregate using temporary table  (actual time=1709..1709 rows=2 loops=1)
        -> Nested loop inner join  (cost=21137 rows=155711) (actual time=1701..1705 rows=1200 loops=1)
            -> Filter: ((products.company_id = '1') and (products.deleted_at is null))  (cost=125 rows=121) (actual time=0.051..1.78 rows=1208 loops=1)
                -> Table scan on products  (cost=125 rows=1208) (actual time=0.0481..1.49 rows=1208 loops=1)
            -> Index lookup on stock_balances using <auto_key0> (product_id=products.id)  (cost=120824..120869 rows=180) (actual time=1.41..1.41 rows=0.993 loops=1208)
                -> Materialize  (cost=120823..120823 rows=1289) (actual time=1701..1701 rows=1200 loops=1)
                    -> Filter: (sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end)) > '0')  (cost=120694 rows=1289) (actual time=2.52..1692 rows=1200 loops=1)
                        -> Group aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end)), sum((case when ((stock_movements.movement_type in ('purchase_in','purchase_receipt','internal_sale_in','transfer_in','transfer_cancel_in','adjustment_in','return_in','direct_stock_in','opening_stock','production_output','curing_release_in')) and (stock_movements.unit_cost is not null)) then stock_movements.quantity else 0 end)), sum((case when (stock_movements.movement_type in ('purchase_in','purchase_receipt','internal_sale_in','transfer_in','transfer_cancel_in','adjustment_in','return_in','direct_stock_in','opening_stock','production_output','curing_release_in')) then (stock_movements.quantity * stock_movements.unit_cost) else 0 end))  (cost=120694 rows=1289) (actual time=2.52..1690 rows=1200 loops=1)
                            -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('2','1','3','4')) and (((stock_movements.branch_id = '1') and (stock_movements.stock_location_id in ('2','1','3'))) or ((stock_movements.branch_id = '2') and (stock_movements.stock_location_id = '4'))))  (cost=98930 rows=217640) (actual time=0.0863..571 rows=240000 loops=1)
                                -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=98930 rows=217640) (actual time=0.0831..429 rows=240000 loops=1)
```

</details>

<details>
<summary>2. resources/views/livewire/dashboard.blade.php:360 — fe1b5881b4c43f5d</summary>

Fingerprint `fe1b5881b4c43f5d0e6350327ff30e77bb833f6be07f5ac8a1a593091ca27026`.

```sql
select * from (select `product_totals`.*, ROW_NUMBER() OVER (ORDER BY quantity_sold DESC, product_id) AS sales_rank,
            ROW_NUMBER() OVER (ORDER BY CASE WHEN wholesale_total IS NULL THEN 1 ELSE 0 END,
                wholesale_total DESC, product_id) AS wholesale_rank from (select sale_items.product_id, SUM(sale_items.quantity) AS quantity_sold,
            SUM(sale_items.line_total) AS total_sales, sum(sale_items.line_total - (sale_items.quantity * sale_items.unit_cost)) AS profit_amount,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' THEN sale_items.quantity END) AS wholesale_quantity,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' THEN sale_items.line_total END) AS wholesale_total from `sale_items` inner join (select `sales`.`id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? group by `sale_items`.`product_id`) as `product_totals`) as `ranked_products` where `sales_rank` <= ? or (`wholesale_total` is not null and `wholesale_rank` <= ?)
```

```text
-> Filter: ((ranked_products.sales_rank <= '6') or ((ranked_products.wholesale_total is not null) and (ranked_products.wholesale_rank <= '5')))  (cost=0.124..524 rows=4223) (actual time=1277..1277 rows=6 loops=1)
    -> Table scan on ranked_products  (cost=2.5..2.5 rows=0) (actual time=1277..1277 rows=1200 loops=1)
        -> Materialize  (cost=0..0 rows=0) (actual time=1277..1277 rows=1200 loops=1)
            -> Window aggregate: row_number() OVER (ORDER BY `(case when (product_totals.wholesale_total is null) then 1 else 0 end)`,product_totals.wholesale_total desc,product_totals.product_id )   (actual time=1275..1276 rows=1200 loops=1)
                -> Sort: `(case when (product_totals.wholesale_total is null) then 1 else 0 end)`, product_totals.wholesale_total DESC, product_totals.product_id  (actual time=1275..1276 rows=1200 loops=1)
                    -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1275..1275 rows=1200 loops=1)
                        -> Temporary table  (cost=0..0 rows=0) (actual time=1275..1275 rows=1200 loops=1)
                            -> Window aggregate: row_number() OVER (ORDER BY product_totals.quantity_sold desc,product_totals.product_id )   (cost=0 rows=0) (actual time=1274..1275 rows=1200 loops=1)
                                -> Sort: product_totals.quantity_sold DESC, product_totals.product_id  (cost=2.6..2.6 rows=0) (actual time=1274..1274 rows=1200 loops=1)
                                    -> Table scan on product_totals  (cost=2.5..2.5 rows=0) (actual time=1273..1274 rows=1200 loops=1)
                                        -> Materialize  (cost=0..0 rows=0) (actual time=1273..1273 rows=1200 loops=1)
                                            -> Table scan on <temporary>  (actual time=1273..1273 rows=1200 loops=1)
                                                -> Aggregate using temporary table  (actual time=1273..1273 rows=1200 loops=1)
                                                    -> Nested loop inner join  (cost=22178 rows=7920) (actual time=0.183..942 rows=96000 loops=1)
                                                        -> Index lookup on sale_items using sale_items_company_id_foreign (company_id='1')  (cost=5546 rows=47520) (actual time=0.158..625 rows=96000 loops=1)
                                                        -> Filter: ((sales.company_id = '1') and (sales.`status` = 'completed'))  (cost=0.25 rows=0.167) (actual time=0.00287..0.00301 rows=1 loops=96000)
                                                            -> Single-row index lookup on sales using PRIMARY (id=sale_items.sale_id)  (cost=0.25 rows=1) (actual time=0.00197..0.00201 rows=1 loops=96000)
```

</details>

<details>
<summary>3. Dashboard salesByCategoryChart — a42ee66b64bbc795</summary>

Fingerprint `a42ee66b64bbc79566aa8a52c05a109011a443a7e9ec8535f63e9aebc335d66f`.

```sql
select COALESCE(categories.name, 'Uncategorized') AS category_name, SUM(product_sales.total_sales) AS total_sales from (select `sale_items`.`product_id`, SUM(sale_items.line_total) AS total_sales from `sale_items` inner join (select `sales`.`id` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? group by `sale_items`.`product_id`) as `product_sales` inner join `products` on `products`.`id` = `product_sales`.`product_id` left join `categories` on `categories`.`id` = `products`.`category_id` group by `category_name` order by `total_sales` desc limit 8
```

```text
-> Limit: 8 row(s)  (actual time=1402..1402 rows=1 loops=1)
    -> Sort: total_sales DESC, limit input to 8 row(s) per chunk  (actual time=1402..1402 rows=1 loops=1)
        -> Table scan on <temporary>  (actual time=1402..1402 rows=1 loops=1)
            -> Aggregate using temporary table  (actual time=1402..1402 rows=1 loops=1)
                -> Nested loop inner join  (cost=3571 rows=0) (actual time=1396..1400 rows=1200 loops=1)
                    -> Nested loop left join  (cost=547 rows=1208) (actual time=0.0742..1.72 rows=1208 loops=1)
                        -> Covering index scan on products using products_category_id_foreign  (cost=125 rows=1208) (actual time=0.0575..0.916 rows=1208 loops=1)
                        -> Single-row index lookup on categories using PRIMARY (id=products.category_id)  (cost=0.25 rows=1) (actual time=370e-6..411e-6 rows=1 loops=1208)
                    -> Index lookup on product_sales using <auto_key0> (product_id=products.id)  (cost=0.25..2.5 rows=10) (actual time=1.16..1.16 rows=0.993 loops=1208)
                        -> Materialize  (cost=0..0 rows=0) (actual time=1395..1395 rows=1200 loops=1)
                            -> Table scan on <temporary>  (actual time=1393..1393 rows=1200 loops=1)
                                -> Aggregate using temporary table  (actual time=1393..1393 rows=1200 loops=1)
                                    -> Nested loop inner join  (cost=22178 rows=7920) (actual time=0.148..1183 rows=96000 loops=1)
                                        -> Index lookup on sale_items using sale_items_company_id_foreign (company_id='1')  (cost=5546 rows=47520) (actual time=0.124..787 rows=96000 loops=1)
                                        -> Filter: ((sales.company_id = '1') and (sales.`status` = 'completed'))  (cost=0.25 rows=0.167) (actual time=0.0034..0.00357 rows=1 loops=96000)
                                            -> Single-row index lookup on sales using PRIMARY (id=sale_items.sale_id)  (cost=0.25 rows=1) (actual time=0.0024..0.00244 rows=1 loops=96000)
```

</details>

<details>
<summary>4. Dashboard stockOverview — ba574c3f1c3917df</summary>

Fingerprint `ba574c3f1c3917df08332fb4ce369caa25821c54ab8ca13a60d8a52402fce936`.

```sql
select `id`, `current_stock`, in_catalog * low_stock AS low_stock_in_catalog,
            SUM(in_catalog) OVER () AS total_products,
            SUM(CASE WHEN status = ? THEN in_catalog ELSE 0 END) OVER () AS active_products,
            SUM(CASE WHEN current_stock <= 0 THEN in_catalog ELSE 0 END) OVER () AS out_of_stock_products,
            SUM(in_catalog * low_stock) OVER () AS low_stock_products,
            SUM(CASE WHEN store_quantity > 0 THEN 1 ELSE 0 END) OVER () AS main_store_stock_items,
            SUM(CASE WHEN dispensing_quantity > 0 THEN 1 ELSE 0 END) OVER () AS dispensing_stock_items from (select `products`.`id`, `products`.`name`, `products`.`status`, COALESCE(stock_balances.signed_quantity, 0) AS current_stock, stock_balances.store_quantity, stock_balances.dispensing_quantity, CASE WHEN COALESCE(stock_balances.signed_quantity, 0) <= COALESCE(products.reorder_level, 0) THEN 1 ELSE 0 END AS low_stock, 1 AS in_catalog from `products` left join (select `product_id`, SUM(signed_quantity) AS signed_quantity, SUM(CASE WHEN stock_location_id IN (?) THEN signed_quantity ELSE 0 END) AS store_quantity, SUM(CASE WHEN stock_location_id IN (?, ?, ?) THEN signed_quantity ELSE 0 END) AS dispensing_quantity from (select `stock_location_id`, `product_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity from `stock_movements` force index (stock_movements_dashboard_cover) where `stock_location_id` in (?, ?, ?, ?) and `stock_movements`.`company_id` = ? group by `stock_location_id`, `product_id`) as `location_balances` group by `product_id`) as `stock_balances` on `stock_balances`.`product_id` = `products`.`id` where `products`.`company_id` = ? and `products`.`deleted_at` is null) as `stock` order by `low_stock_in_catalog` desc, `name` asc, `id` asc limit 8
```

```text
-> Limit: 8 row(s)  (actual time=1110..1110 rows=8 loops=1)
    -> Sort: low_stock_in_catalog DESC, stock.`name`, stock.id  (actual time=1110..1110 rows=8 loops=1)
        -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1104..1105 rows=1208 loops=1)
            -> Temporary table  (cost=0..0 rows=0) (actual time=1104..1104 rows=1208 loops=1)
                -> Window aggregate with buffering: sum(```(case when (stock_balances.dispensing_quantity > 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1100..1103 rows=1208 loops=1)
                    -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1092..1092 rows=1208 loops=1)
                        -> Temporary table  (cost=0..0 rows=0) (actual time=1092..1092 rows=1208 loops=1)
                            -> Window aggregate with buffering: sum(```(case when (stock_balances.store_quantity > 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1086..1091 rows=1208 loops=1)
                                -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1071..1071 rows=1208 loops=1)
                                    -> Temporary table  (cost=0..0 rows=0) (actual time=1071..1071 rows=1208 loops=1)
                                        -> Window aggregate with buffering: sum(```(1 * (case when (coalesce(stock_balances.signed_quantity,0) <= coalesce(products.reorder_level,0)) then 1 else 0 end))```) OVER ()   (cost=0 rows=0) (actual time=1067..1070 rows=1208 loops=1)
                                            -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1060..1061 rows=1208 loops=1)
                                                -> Temporary table  (cost=0..0 rows=0) (actual time=1060..1060 rows=1208 loops=1)
                                                    -> Window aggregate with buffering: sum(```(case when (coalesce(stock_balances.signed_quantity,0) <= 0) then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1057..1059 rows=1208 loops=1)
                                                        -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1050..1051 rows=1208 loops=1)
                                                            -> Temporary table  (cost=0..0 rows=0) (actual time=1050..1050 rows=1208 loops=1)
                                                                -> Window aggregate with buffering: sum(```(case when (products.````status```` = 'active') then 1 else 0 end)```) OVER ()   (cost=0 rows=0) (actual time=1047..1049 rows=1208 loops=1)
                                                                    -> Table scan on <temporary>  (cost=2.5..2.5 rows=0) (actual time=1041..1041 rows=1208 loops=1)
                                                                        -> Temporary table  (cost=0..0 rows=0) (actual time=1041..1041 rows=1208 loops=1)
                                                                            -> Window aggregate with buffering: sum(1) OVER ()   (cost=0 rows=0) (actual time=1038..1040 rows=1208 loops=1)
                                                                                -> Nested loop left join  (cost=5566 rows=0) (actual time=1023..1030 rows=1208 loops=1)
                                                                                    -> Filter: ((products.company_id = '1') and (products.deleted_at is null))  (cost=125 rows=121) (actual time=0.0583..2.58 rows=1208 loops=1)
                                                                                        -> Table scan on products  (cost=125 rows=1208) (actual time=0.0556..2.22 rows=1208 loops=1)
                                                                                    -> Index lookup on stock_balances using <auto_key0> (product_id=products.id)  (cost=0.251..45.2 rows=180) (actual time=0.849..0.849 rows=0.993 loops=1208)
                                                                                        -> Materialize  (cost=0..0 rows=0) (actual time=1023..1023 rows=1200 loops=1)
                                                                                            -> Table scan on <temporary>  (actual time=1021..1021 rows=1200 loops=1)
                                                                                                -> Aggregate using temporary table  (actual time=1021..1021 rows=1200 loops=1)
                                                                                                    -> Table scan on location_balances  (cost=120823..120842 rows=1289) (actual time=1015..1016 rows=1200 loops=1)
                                                                                                        -> Materialize  (cost=120823..120823 rows=1289) (actual time=1015..1015 rows=1200 loops=1)
                                                                                                            -> Group aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end))  (cost=120694 rows=1289) (actual time=1.83..1009 rows=1200 loops=1)
                                                                                                                -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('1','2','3','4')))  (cost=98930 rows=217640) (actual time=0.0793..524 rows=240000 loops=1)
                                                                                                                    -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=98930 rows=217640) (actual time=0.0772..444 rows=240000 loops=1)
```

</details>

<details>
<summary>5. Dashboard stockDistributionChart — 3cffc00388836674</summary>

Fingerprint `3cffc003888366749db54fce6125e7032ae52fcf36069708be60e39d2cfcde46`.

```sql
select `stock_location_id`, SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity from `stock_movements` force index (stock_movements_dashboard_cover) where `stock_location_id` in (?, ?, ?, ?) and `stock_movements`.`company_id` = ? group by `stock_location_id`
```

```text
-> Group aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end))  (cost=120694 rows=1) (actual time=327..530 rows=2 loops=1)
    -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('1','2','3','4')))  (cost=98930 rows=217640) (actual time=0.0917..268 rows=240000 loops=1)
        -> Covering index scan on stock_movements using stock_movements_dashboard_cover  (cost=98930 rows=217640) (actual time=0.0767..219 rows=240000 loops=1)
```

</details>

<details>
<summary>6. Dashboard topWholesaleCustomers — cfa13ebc528c5db8</summary>

Fingerprint `cfa13ebc528c5db8921e4511132e7384904a19cf629081326bac39681b750a41`.

```sql
select `customers`.`id`, `customers`.`name`, `wholesale_totals`.`wholesale_total` from `customers` inner join (select `sales`.`customer_id`, SUM(sale_items.line_total) AS wholesale_total from `sales` inner join `sale_items` on `sale_items`.`sale_id` = `sales`.`id` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sale_items`.`sale_type` = ? and `sales`.`customer_id` is not null and `sales`.`company_id` = ? group by `sales`.`customer_id`) as `wholesale_totals` on `wholesale_totals`.`customer_id` = `customers`.`id` where `customers`.`company_id` = ? order by `wholesale_total` desc limit 5
```

```text
-> Limit: 5 row(s)  (cost=982 rows=0) (actual time=719..719 rows=5 loops=1)
    -> Nested loop inner join  (cost=982 rows=0) (actual time=719..719 rows=5 loops=1)
        -> Sort: wholesale_totals.wholesale_total DESC  (cost=2.6..2.6 rows=0) (actual time=719..719 rows=5 loops=1)
            -> Filter: (wholesale_totals.customer_id is not null)  (cost=2.5..2.5 rows=0) (actual time=710..711 rows=4000 loops=1)
                -> Table scan on wholesale_totals  (cost=2.5..2.5 rows=0) (actual time=710..710 rows=4000 loops=1)
                    -> Materialize  (cost=0..0 rows=0) (actual time=710..710 rows=4000 loops=1)
                        -> Table scan on <temporary>  (actual time=702..709 rows=4000 loops=1)
                            -> Aggregate using temporary table  (actual time=702..702 rows=4000 loops=1)
                                -> Nested loop inner join  (cost=1706 rows=3919) (actual time=0.192..652 rows=24000 loops=1)
                                    -> Filter: ((sales.`status` = 'completed') and (sales.customer_id is not null))  (cost=415 rows=1986) (actual time=0.164..181 rows=24000 loops=1)
                                        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=415 rows=11918) (actual time=0.159..166 rows=24000 loops=1)
                                    -> Filter: (sale_items.sale_type = 'wholesale')  (cost=0.255 rows=1.97) (actual time=0.0167..0.0184 rows=1 loops=24000)
                                        -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id)  (cost=0.255 rows=3.95) (actual time=0.0137..0.0169 rows=4 loops=24000)
        -> Filter: (customers.company_id = '1')  (cost=0.25 rows=1) (actual time=0.0164..0.0166 rows=1 loops=5)
            -> Single-row index lookup on customers using PRIMARY (id=wholesale_totals.customer_id)  (cost=0.25 rows=1) (actual time=0.0155..0.0156 rows=1 loops=5)
```

</details>

<details>
<summary>7. Dashboard recentTransactions — 71694afdcff577c0</summary>

Fingerprint `71694afdcff577c0ccfcbcce74d4e5e9dcfab876b2acffd5874a11844c3665a9`.

```sql
select * from `sales` where `sales`.`company_id` = ? and `sales`.`company_id` = ? order by `created_at` desc limit 5
```

```text
-> Limit: 5 row(s)  (cost=1409 rows=5) (actual time=227..227 rows=5 loops=1)
    -> Sort: sales.created_at DESC, limit input to 5 row(s) per chunk  (cost=1409 rows=11918) (actual time=227..227 rows=5 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=1409 rows=11918) (actual time=0.0493..193 rows=24000 loops=1)
```

</details>

<details>
<summary>8. Dashboard salesBreakdown — 75f007276dc10aef</summary>

Fingerprint `75f007276dc10aefba49934928852d7f536826702b16eac32c7f13a45917c8ef`.

```sql
select SUM(CASE WHEN sale_items.sale_type = 'retail' THEN sale_items.line_total ELSE 0 END) AS retail_month,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' THEN sale_items.line_total ELSE 0 END) AS wholesale_month,
            SUM(CASE WHEN sale_items.sale_type = 'retail' AND dashboard_sales.sale_date >= ? THEN sale_items.line_total ELSE 0 END) AS retail_today,
            SUM(CASE WHEN sale_items.sale_type = 'wholesale' AND dashboard_sales.sale_date >= ? THEN sale_items.line_total ELSE 0 END) AS wholesale_today, SUM(sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0)) AS profit_month,
            SUM(CASE WHEN dashboard_sales.sale_date >= ? THEN sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0) ELSE 0 END) AS profit_today from `sale_items` inner join (select `sales`.`id`, `sales`.`sale_date` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`sale_date` >= ? and `sales`.`sale_date` < ? and `sales`.`company_id` = ?) as `dashboard_sales` on `dashboard_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=722 rows=1) (actual time=261..261 rows=1 loops=1)
    -> Aggregate: sum((case when (sale_items.sale_type = 'retail') then sale_items.line_total else 0 end)), sum((case when (sale_items.sale_type = 'wholesale') then sale_items.line_total else 0 end)), sum((case when ((sale_items.sale_type = 'retail') and (sales.sale_date >= '2026-11-25')) then sale_items.line_total else 0 end)), sum((case when ((sale_items.sale_type = 'wholesale') and (sales.sale_date >= '2026-11-25')) then sale_items.line_total else 0 end)), sum((sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0)))), sum((case when (sales.sale_date >= '2026-11-25') then (sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0))) else 0 end))  (cost=722 rows=1) (actual time=261..261 rows=1 loops=1)
        -> Nested loop inner join  (cost=548 rows=1743) (actual time=0.165..202 rows=20000 loops=1)
            -> Filter: ((sales.`status` = 'completed') and (sales.sale_date >= DATE'2026-11-01') and (sales.sale_date < DATE'2026-11-26'))  (cost=261 rows=441) (actual time=0.142..133 rows=5000 loops=1)
                -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=261 rows=11918) (actual time=0.136..119 rows=24000 loops=1)
            -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.256 rows=3.95) (actual time=0.0101..0.0129 rows=4 loops=5000)
```

</details>

<details>
<summary>9. Dashboard monthlyRevenueExpenseChart — fbe2bcf5b1b7433e</summary>

Fingerprint `fbe2bcf5b1b7433e390a1233697fb02a03f5f69d30d5184e9f53fadd976758d5`.

```sql
select SUBSTR(sale_date, 1, 7) AS calendar_month, SUM(total_amount) AS amount from `sales` where `sales`.`company_id` = ? and `status` = ? and `sale_date` >= ? and `sale_date` < ? and `sales`.`company_id` = ? group by `calendar_month`
```

```text
-> Table scan on <temporary>  (actual time=188..188 rows=5 loops=1)
    -> Aggregate using temporary table  (actual time=188..188 rows=5 loops=1)
        -> Filter: ((sales.`status` = 'completed') and (sales.sale_date >= DATE'2026-06-01') and (sales.sale_date < DATE'2026-12-01'))  (cost=261 rows=441) (actual time=0.187..148 rows=24000 loops=1)
            -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=261 rows=11918) (actual time=0.181..131 rows=24000 loops=1)
```

</details>

<details>
<summary>10. Dashboard salesHeaderTotals — a49928300c1103b6</summary>

Fingerprint `a49928300c1103b653e8166413138d938c875b1c237fe4ab604eb6468f44d9b2`.

```sql
select SUM(sales.total_amount) AS monthly_sales,
            SUM(CASE WHEN sales.sale_date >= ? AND sales.sale_date < ? THEN sales.total_amount ELSE 0 END) AS today_sales from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`sale_date` >= ? and `sales`.`sale_date` < ? and `sales`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=305 rows=1) (actual time=141..141 rows=1 loops=1)
    -> Aggregate: sum(sales.total_amount), sum((case when ((sales.sale_date >= '2026-11-25') and (sales.sale_date < '2026-11-26')) then sales.total_amount else 0 end))  (cost=305 rows=1) (actual time=141..141 rows=1 loops=1)
        -> Filter: ((sales.`status` = 'completed') and (sales.sale_date >= DATE'2026-11-01') and (sales.sale_date < DATE'2026-12-01'))  (cost=261 rows=441) (actual time=0.154..137 rows=5000 loops=1)
            -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=261 rows=11918) (actual time=0.149..125 rows=24000 loops=1)
```

</details>

<details>
<summary>11. Dashboard pending sales payments — 2a92f8578d0c7436</summary>

Fingerprint `2a92f8578d0c7436240e2ccdd9aedfbdb371cf9641a5527bcfd79b0c00326593`.

```sql
select count(*) as `aggregate` from `sales` where `status` = ? and `payment_status` in (?, ?) and `sales`.`company_id` = ?
```

```text
-> Aggregate: count(0)  (cost=614 rows=1) (actual time=134..134 rows=1 loops=1)
    -> Filter: ((sales.`status` = 'completed') and (sales.payment_status in ('unpaid','partial')))  (cost=415 rows=1986) (actual time=134..134 rows=0 loops=1)
        -> Index lookup on sales using sales_company_sale_number_unique (company_id='1')  (cost=415 rows=11918) (actual time=0.158..117 rows=24000 loops=1)
```

</details>

<details>
<summary>12. resources/views/livewire/dashboard.blade.php:221 — 23f0000577c92106</summary>

Fingerprint `23f0000577c92106ce7069babd095eef10884c6d7d96b73e7588e949784fc65e`.

```sql
select `trend_sales`.`sale_date`, SUM(sale_items.line_total - sale_items.quantity * COALESCE(sale_items.unit_cost, 0)) AS profit from `sale_items` inner join (select `sales`.`id`, `sales`.`sale_date` from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`sale_date` between ? and ? and `sales`.`company_id` = ?) as `trend_sales` on `trend_sales`.`id` = `sale_items`.`sale_id` where `sale_items`.`company_id` = ? group by `trend_sales`.`sale_date`
```

```text
-> Group aggregate: sum((sale_items.line_total - (sale_items.quantity * coalesce(sale_items.unit_cost,0))))  (cost=1744 rows=74.4) (actual time=4.09..25.5 rows=7 loops=1)
    -> Nested loop inner join  (cost=1191 rows=5529) (actual time=0.0826..21.2 rows=5600 loops=1)
        -> Filter: ((sales.company_id = '1') and (sales.`status` = 'completed') and (sales.sale_date between '2026-11-19' and '2026-11-25'))  (cost=281 rows=1400) (actual time=0.0548..2.98 rows=1400 loops=1)
            -> Covering index range scan on sales using sales_dashboard_period over (company_id = 1 AND status = 'completed' AND '2026-11-19' <= sale_date <= '2026-11-25')  (cost=281 rows=1400) (actual time=0.049..1.65 rows=1400 loops=1)
        -> Covering index lookup on sale_items using sale_items_dashboard_cover (sale_id=sales.id, company_id='1')  (cost=0.255 rows=3.95) (actual time=0.00972..0.0123 rows=4 loops=1400)
```

</details>

<details>
<summary>13. PwaBrandingService::company — 7f907d7d0c80f10f</summary>

Fingerprint `7f907d7d0c80f10f769eac6c89fb8ee649db1e201c4e072d022473a0c0499e9f`.

```sql
select * from `companies` where `companies`.`id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=0..0 rows=1) (actual time=931e-6..0.00105 rows=1 loops=1)
    -> Rows fetched before execution  (cost=0..0 rows=1) (actual time=89e-6..89e-6 rows=1 loops=1)
```

</details>

<details>
<summary>14. app/Http/Middleware/SetStaffLocale.php:37 SetStaffLocale::handle — 9525c082936a548a</summary>

Fingerprint `9525c082936a548ac48b08156c464016ca1f69da56d42f543382466000fd85e6`.

```sql
select `roles`.*, `role_has_permissions`.`permission_id` as `pivot_permission_id`, `role_has_permissions`.`role_id` as `pivot_role_id` from `roles` inner join `role_has_permissions` on `roles`.`id` = `role_has_permissions`.`role_id` where `role_has_permissions`.`permission_id` in (1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62, 63, 64, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 79, 80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 90, 91, 92, 93, 94, 95, 96, 97, 98, 99, 100, 101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112, 113, 114, 115, 116, 117, 118, 119, 120, 121, 122, 123, 124, 125, 126, 127, 128, 129, 130, 131, 132, 133, 134, 135, 136, 137, 138, 139, 140, 141, 142, 143, 144, 145, 146, 147, 148, 149, 150, 151, 152, 153, 154, 155, 156, 157, 158, 159, 160, 161, 162, 163, 164, 165, 166, 167, 168, 169, 170, 171, 172, 173, 174, 175, 176, 177, 178, 179, 180, 181, 182, 183, 184, 185, 186, 187, 188, 189, 190, 191, 192, 193, 194, 195, 196, 197, 198, 199, 200, 201, 202, 203, 204, 205, 206, 207, 208, 209, 210, 211, 212, 213, 214, 215, 216, 217, 218, 219, 220, 221, 222, 223, 224, 225, 226, 227, 228, 229, 230, 231, 232, 233, 234, 235, 236, 237, 238, 239, 240, 241, 242, 243, 244, 245, 246, 247, 248, 249, 250, 251, 252, 253, 254, 255, 256, 257, 258, 259, 260, 261, 262, 263, 264, 265, 266, 267, 268, 269, 270, 271, 272, 273, 274, 275, 276, 277, 278, 279, 280, 281, 282, 283, 284, 285, 286, 287, 288, 289, 290, 291, 292, 293, 294, 295, 296, 297, 298, 299, 300, 301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311, 312, 313, 314, 315, 316, 317, 318, 319, 320, 321, 322, 323, 324, 325, 326, 327, 328, 329, 330, 331, 332, 333, 334, 335, 336, 337, 338, 339, 340, 341, 342, 343, 344, 345, 346, 347, 348, 349, 350, 351, 352, 353, 354, 355, 356, 357, 358, 359, 360, 361, 362, 363, 364, 365, 366, 367, 368)
```

```text
-> Nested loop inner join  (cost=149 rows=1227) (actual time=0.0565..1.51 rows=1296 loops=1)
    -> Table scan on roles  (cost=1.25 rows=10) (actual time=0.0312..0.0592 rows=10 loops=1)
    -> Filter: (role_has_permissions.permission_id in (1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61,62,63,64,65,66,67,68,69,70,71,72,73,74,75,76,77,78,79,80,81,82,83,84,85,86,87,88,89,90,91,92,93,94,95,96,97,98,99,100,101,102,103,104,105,106,107,108,109,110,111,112,113,114,115,116,117,118,119,120,121,122,123,124,125,126,127,128,129,130,131,132,133,134,135,136,137,138,139,140,141,142,143,144,145,146,147,148,149,150,151,152,153,154,155,156,157,158,159,160,161,162,163,164,165,166,167,168,169,170,171,172,173,174,175,176,177,178,179,180,181,182,183,184,185,186,187,188,189,190,191,192,193,194,195,196,197,198,199,200,201,202,203,204,205,206,207,208,209,210,211,212,213,214,215,216,217,218,219,220,221,222,223,224,225,226,227,228,229,230,231,232,233,234,235,236,237,238,239,240,241,242,243,244,245,246,247,248,249,250,251,252,253,254,255,256,257,258,259,260,261,262,263,264,265,266,267,268,269,270,271,272,273,274,275,276,277,278,279,280,281,282,283,284,285,286,287,288,289,290,291,292,293,294,295,296,297,298,299,300,301,302,303,304,305,306,307,308,309,310,311,312,313,314,315,316,317,318,319,320,321,322,323,324,325,326,327,328,329,330,331,332,333,334,335,336,337,338,339,340,341,342,343,344,345,346,347,348,349,350,351,352,353,354,355,356,357,358,359,360,361,362,363,364,365,366,367,368))  (cost=1.58 rows=123) (actual time=0.0374..0.132 rows=130 loops=10)
        -> Covering index lookup on role_has_permissions using role_has_permissions_role_id_foreign (role_id=roles.id)  (cost=1.58 rows=144) (actual time=0.0366..0.0991 rows=130 loops=10)
```

</details>

<details>
<summary>15. Dashboard salesTrendChart revenue — d750fbd50b494162</summary>

Fingerprint `d750fbd50b4941624baaacac998fece28902fd48443907de580d36197682373c`.

```sql
select `sale_date`, SUM(total_amount) AS total_amount from `sales` where `sales`.`company_id` = ? and `sales`.`status` = ? and `sales`.`sale_date` between ? and ? and `sales`.`company_id` = ? group by `sale_date`
```

```text
-> Group aggregate: sum(sales.total_amount)  (cost=770 rows=154) (actual time=2.78..13.5 rows=7 loops=1)
    -> Index range scan on sales using sales_dashboard_period over (company_id = 1 AND status = 'completed' AND '2026-11-19' <= sale_date <= '2026-11-25'), with index condition: ((sales.company_id = '1') and (sales.`status` = 'completed') and (sales.sale_date between '2026-11-19' and '2026-11-25'))  (cost=630 rows=1400) (actual time=1.26..13.1 rows=1400 loops=1)
```

</details>

<details>
<summary>16. FinancialReportService::stockReceivedToday — f558d87c7a49b7d0</summary>

Fingerprint `f558d87c7a49b7d04cfd1669cca78366ed16f44d63e146dec4cd796725b40f75`.

```sql
select SUM(CASE
                WHEN COALESCE(quantity_in, 0) <> 0 OR COALESCE(quantity_out, 0) <> 0
                    THEN COALESCE(quantity_in, 0) - COALESCE(quantity_out, 0)
                WHEN movement_type IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) THEN -quantity
                ELSE quantity
            END) AS signed_quantity from `stock_movements` where `stock_location_id` in (?, ?, ?, ?) and `movement_type` in (?, ?) and `movement_date` >= ? and `movement_date` < ? and `stock_movements`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=297 rows=1) (actual time=16..16 rows=1 loops=1)
    -> Aggregate: sum((case when ((coalesce(stock_movements.quantity_in,0) <> 0) or (coalesce(stock_movements.quantity_out,0) <> 0)) then (coalesce(stock_movements.quantity_in,0) - coalesce(stock_movements.quantity_out,0)) when (stock_movements.movement_type in ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out','adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')) then -(stock_movements.quantity) else stock_movements.quantity end))  (cost=297 rows=1) (actual time=16..16 rows=1 loops=1)
        -> Filter: ((stock_movements.company_id = '1') and (stock_movements.stock_location_id in ('2','1','3','4')) and (stock_movements.movement_type in ('purchase_in','purchase_receipt')) and (stock_movements.movement_date >= DATE'2026-11-25') and (stock_movements.movement_date < DATE'2026-11-26'))  (cost=257 rows=400) (actual time=0.0752..9.38 rows=1714 loops=1)
            -> Covering index range scan on stock_movements using stock_movements_dashboard_receipts over (company_id = 1 AND '2026-11-25' <= movement_date <= '2026-11-26' AND 'purchase_in' <= movement_type AND 1 <= stock_location_id)  (cost=257 rows=2000) (actual time=0.0676..6.13 rows=2000 loops=1)
```

</details>

<details>
<summary>17. InventorySettings::current — e6ae0fc91365c465</summary>

Fingerprint `e6ae0fc91365c4652ed37b97c1c9bb564feb85de713ddb3cbce3d7ad5eedd641`.

```sql
select * from `settings` where `company_id` = ? and `settings`.`company_id` = ? limit 1
```

```text
-> Limit: 1 row(s)  (cost=0.35 rows=1) (actual time=0.0566..0.0568 rows=1 loops=1)
    -> Index lookup on settings using settings_company_id_foreign (company_id='1')  (cost=0.35 rows=1) (actual time=0.0555..0.0555 rows=1 loops=1)
```

</details>

<details>
<summary>18. Laravel database session middleware — 722746ee45951f01</summary>

Fingerprint `722746ee45951f01fed71d8ce58bf81347401e6065e9dbf9ffff37b9260c0123`.

```sql
update `sessions` set `payload` = ?, `last_activity` = ?, `user_id` = ?, `ip_address` = ?, `user_agent` = ? where `id` = ?
```

</details>

<details>
<summary>19. Dashboard recentTransactions — 19cf37a89c877a59</summary>

Fingerprint `19cf37a89c877a593cf80f552852d1260fe36974cd4d9f6d79b40449ad807880`.

```sql
select * from `purchases` where `purchases`.`company_id` = ? order by `created_at` desc limit 5
```

```text
-> Limit: 5 row(s)  (cost=122 rows=5) (actual time=5.14..5.15 rows=5 loops=1)
    -> Sort: purchases.created_at DESC, limit input to 5 row(s) per chunk  (cost=122 rows=1200) (actual time=5.14..5.15 rows=5 loops=1)
        -> Filter: (purchases.company_id = '1')  (cost=122 rows=1200) (actual time=0.0325..4.18 rows=1200 loops=1)
            -> Table scan on purchases  (cost=122 rows=1200) (actual time=0.0306..3.97 rows=1200 loops=1)
```

</details>

<details>
<summary>20. Dashboard monthlyRevenueExpenseChart — d47c356a832d2c67</summary>

Fingerprint `d47c356a832d2c6722749d7b4dae1964cd3b6a0f42d9821129da7c8a7561bb67`.

```sql
select SUBSTR(purchase_date, 1, 7) AS calendar_month, SUM(total_amount) AS amount from `purchases` where `status` != ? and `purchase_date` >= ? and `purchase_date` < ? and `purchases`.`company_id` = ? group by `calendar_month`
```

```text
-> Table scan on <temporary>  (actual time=3.86..3.86 rows=5 loops=1)
    -> Aggregate using temporary table  (actual time=3.85..3.85 rows=5 loops=1)
        -> Filter: ((purchases.company_id = '1') and (purchases.`status` <> 'cancelled') and (purchases.purchase_date >= DATE'2026-06-01') and (purchases.purchase_date < DATE'2026-12-01'))  (cost=119 rows=100) (actual time=0.0881..2.11 rows=1090 loops=1)
            -> Table scan on purchases  (cost=119 rows=1200) (actual time=0.0789..1.46 rows=1200 loops=1)
```

</details>

