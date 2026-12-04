# HARDEX production memory incident

## Findings

Malata Hardware reported repeated 512 MiB PHP allocation failures at `Illuminate/Database/Connection.php:426` on deployment `50d7213`. Several Apache Prefork workers used roughly 400–1,100 MB of RSS each. Container CPU reached 197.79% and memory reached 4.367 GiB. Rolling the application back to `cee01c0` restored the dashboard with the deployed migrations still applied. Container memory subsequently measured about 866.6 MiB. The lab measurements below describe individual PHP requests.

The shared regression entered in **`50d7213`**. `CompanyScope::apply()` called the web guard's `user()` and then the customer guard's `user()` when applicable. Laravel's Eloquent identity provider runs a scoped query against `User` or `CustomerAccount` to hydrate a database-backed session. Both models use `HasCompany`. Applying the scope while either identity is still unresolved calls the same guard again, causing the next identity lookup to apply the scope again before its SELECT reaches PDO. Each recursion performs `Schema::hasColumn()` and retains another stack of Laravel builders and related objects.

An isolated comparison used identical PHP 8.5.4, Laravel 13.16.1, Livewire 3.8.1, MySQL 8.4.13 and the latest migrated synthetic schema. The source archives were `cee01c0`, the immediate parent `de4603c`, and `50d7213`. The two controls resolved the staff session and redirected normally. Only `50d7213` repeated column metadata for `users` and `customer_accounts`. The later development commit `ad04f16` restored resolved-guard checks on reads. The patch builds on that change and uses the same resolved-customer lookup when assigning a company on creates.

### Exact SQL observed in the recursion

Laravel's MySQL grammar issued the following statement for each iteration. The customer path used `'customer_accounts'` in place of `'users'`. The fixture returned 16 and 24 metadata rows per statement respectively.

```sql
select column_name as `name`, data_type as `type_name`, column_type as `type`,
       collation_name as `collation`, is_nullable as `nullable`,
       column_default as `default`, column_comment as `comment`,
       generation_expression as `expression`, extra as `extra`
from information_schema.columns
where table_schema = schema() and table_name = 'users'
order by ordinal_position asc
```

The shared loop was reproduced on `GET /` with a saved staff session and `GET /manifest.webmanifest?portal=customer` with a saved customer session. The guest `GET /` control redirected successfully on all three revisions. Earlier commit `f0b9e1a` added the dynamic manifest and expanded auth-dependent branding. Auth middleware, staff locale resolution, portal locale resolution, and branding can resolve guards even on routes that serve guests. Requests to protected routes and Livewire updates can hydrate a saved session. Production access logs and their matching application traces were unavailable. The supplied fatal line leaves attribution for individual production HTTP 500 responses open.

### Independent dashboard read that reproduced the reported fatal line

The newer development baseline `e0e66e4` had already corrected guard recursion on reads. Its authenticated `GET /dashboard` still failed on synthetic stock history at **`Connection.php:426`**, executing the following query in the Volt dashboard's `stockDistributionChart` computed property.

```sql
select * from `stock_movements`
where `stock_location_id` = ? and `stock_movements`.`company_id` = ?
```

The matching dispensing location held **120,000 movements**. MySQL PDO buffered the full rows, including movement notes, before Eloquent could hydrate them and sum quantities in PHP. Other dashboard paths fetched full sales and line-item collections and repeated stock movement reads for each product and location. The stock distribution pattern predates `cee01c0` and can exhaust memory independently when the ledger is large.

## Patch

| Area | Files and behavior |
|---|---|
| Tenant resolution | `app/Models/Scopes/CompanyScope.php` and `app/Models/Concerns/HasCompany.php` read resolved guards and check the model's own database connection only when a tenant constraint or assignment is needed. Staff precedence, owner access, and existing customer and branch scope rules remain in effect. |
| Dashboard | `resources/views/livewire/dashboard.blade.php` fetches aggregated stock counts, up to eight low-stock products, grouped quantities per location, and daily sales and profit totals. The sales and stock queries retain their authorization and branch filters. |
| Stock calculations | `app/Models/StockMovement.php`, `app/Services/InventoryService.php`, and `app/Services/FinancialReportService.php` share the SQL equivalent of the legacy movement-sign rule. Valuation still multiplies positive stock by the incoming weighted-average cost rounded to six decimals. |
| Inventory summary | `resources/views/livewire/inventory-summary/index.blade.php` paginates 25 products and retrieves grouped movement quantities for the current page. Stock-status filtering runs in MySQL before pagination. |
| Manifest | `app/Http/Controllers/PwaBrandingController.php` and `app/Services/PwaBrandingService.php` reuse the resolved branding inputs and use the version from the response body for its header. |

The initial memory patch needed no migration or dependency update on the development schema. The performance follow-up adds two indexes in a single migration. The development branch includes ten existing migrations after `50d7213`. An installation whose schema stopped at `50d7213` needs a separate, reviewed forward upgrade before it can run the current branch. Historical source comparisons ran against the fully migrated synthetic schema. The incident-range Composer lock diff added `resend/resend-php`. Laravel and Livewire stayed at their locked versions. The app-provider changes registered observers, rate limiting, and authorization callbacks. The traces located the recursive query in the authentication scope and the large result in the dashboard. Products already paginates and POS already caps its product grid. POS still renders its customer picker.

## Validation

The private socket-only MySQL fixture contains 1,200 additional products, 4,000 customers, 24,000 sales, 96,000 sale items and 240,000 stock movements. It uses two companies, two inventory branches, a company-wide staff account, a branch-assigned cashier, and a customer account. PHP web requests use database-backed sessions and four CLI server workers. The browser and framework suites use the available PHP 8.4.1 build with GD. The web matrix uses PHP 8.5.4.

- `tests/Feature/TenantSessionMemoryTest.php` uses actual authentication provider reads from staff and customer session identifiers. A bounded before-execute hook prevents the test from consuming all memory on a recursive build.
- `tests/Feature/DashboardMemoryTest.php` checks explicit and legacy movement signs, weighted valuation, inventory status filtering, and the absence of full-row stock ledger reads when rendering.
- `tests/MySql/MemoryFixture.php` builds the synthetic tenant and ledger data. `tests/MySql/MemoryRequest.php` records bounded pre-execute samples, query counts and timing, peak PHP memory, response status, wall time and the last query shape. It omits SQL bindings, cookie values, and account data from diagnostics.
- `tests/MySql/MemoryMatrix.py` drives real HTTP requests, a dashboard Livewire update, and repeated requests across four workers.

### Authentication controls at 128 MiB

| Source and request | HTTP | Peak PHP MiB | Completed queries | SQL time | Server time |
|---|---:|---:|---:|---:|---:|
| `cee01c0`, saved staff session on `/` | 302 | 4 | 3 | 14 ms | 235 ms |
| `de4603c`, saved staff session on `/` | 302 | 4 | 3 | 12 ms | 206 ms |
| `50d7213`, saved staff session on `/` | 500 | 130 | 17,445 | 137.27 s | 145.69 s |
| `50d7213`, saved customer session on manifest | 500 | 130 | 18,952 | 121.50 s | 131.18 s |
| Patched, saved staff session on `/` | 302 | 6 | 8 | 72 ms | 312 ms |
| Patched, saved customer session on manifest | 200 | 10 | 8 | 28 ms | 143 ms |

Both broken requests successfully executed thousands of metadata statements before exhaustion. The allocation failure surfaced in Laravel's container in these staff and customer traces. The framework file where allocation fails varies with which operation needs memory next.

### Dashboard before and after

| PHP limit | Development baseline outcome | Baseline peak | Baseline queries completed | Baseline SQL and wall time | Patched dashboard peak | Patched queries | Patched SQL and wall time |
|---|---|---:|---:|---|---:|---:|---|
| 128 MiB | HTTP 500 at PDO execute | 138 MiB | 30 of 31 attempted | 3.39 s successful SQL, 14.44 s wall | 18 MiB | 303 | 87.99 s SQL, 90.12 s wall |
| 256 MiB | Hard allocation failure at fetchAll, connection closed | 74 MiB last sampled before execute, no shutdown peak | 31 prior attempts, completion sample unavailable | 29.49 s client wall, no shutdown totals | 18 MiB | 303 | 67.12 s SQL, 69.93 s wall |
| 512 MiB | HTTP 500 at fetchAll | 590 MiB | 30 of 31 attempted | 9.19 s successful SQL, 29.72 s wall | 18 MiB | 303 | 46.07 s SQL, 47.95 s wall |

Peak values come from `memory_get_peak_usage(true)` and include allocator overhead. Baseline query timings cover successful statements up to the failure. The lab shared CPU and MySQL I/O with framework suites and historical reproductions. It demonstrated bounded PHP memory and exposed slow dashboard aggregates under stress. Check representative dashboard latency before promotion.

### Patched request matrix

All 75 requests completed with the expected status across the three limits. At each limit, 23 returned HTTP 200 and the anonymous and staff homepage requests returned their expected HTTP 302 redirects. The maximum PHP peak was **30 MiB**, on POS. Eight requests per limit exercised four concurrent workers and repeated the staff dashboard, cashier products, staff manifest, and customer dashboard. Repeated staff dashboard requests stayed at 16 MiB. Across all three limits, the dashboard Livewire update peaked at 14 MiB and completed 277 queries per request.

| Representative patched request | Peak PHP MiB | Completed queries | Total SQL time, seconds | Server time, seconds |
|---|---:|---:|---:|---:|
| Guest homepage | 12 | 6 | 0.016–0.026 | 1.28–1.62 |
| Staff login page | 6 | 10 | 0.042–0.066 | 0.27–0.55 |
| Dashboard, company-wide staff | 18 | 303 | 46.07–87.99 | 47.95–90.12 |
| Dashboard, branch cashier | 16 | 212–217 | 23.90–36.10 | 25.09–38.24 |
| Dashboard Livewire update | 14 | 277 | 47.24–77.16 | 48.17–79.01 |
| Products, company-wide staff | 16 | 80 | 0.30–0.44 | 1.70–2.33 |
| Inventory summary | 14 | 50 | 0.29–0.49 | 1.03–1.76 |
| POS | 30 | 501 | 1.36–2.78 | 3.35–5.83 |
| Customer dashboard | 8–12 | 34 | 0.11–0.30 | 0.39–0.94 |
| Customer manifest | 8–16 | 5–8 | 0.014–0.046 | 0.14–0.16 |

### Suite and schema checks

- The added regression tests passed on SQLite with 38 assertions. The stock-rendering test run against the old dashboard Blade reported 42 full-row ledger reads. The patched test recorded zero.
- The complete Laravel suite ran 1,071 tests with 22,111 assertions on PHP 8.4.1. It recorded 932 passes, 40 assertion failures, 98 errors, and one skip. Of the 98 errors, 83 occurred while validating the seeded `DISPENSING` location. Other failures included response-status, localization, permission, and fixture expectations. The full suite remains a release gate.
- The focused MySQL run passed 17 of 18 tests with 309 assertions. The added memory cases and multi-dispensing tests passed. The forged-expense case in `BranchIsolationTest` raised `ModelNotFoundException` while resolving an expense category before the attempted write. It expected `ValidationException`.
- The MySQL payment-history and payment-concurrency scripts passed 37 and six checks respectively. The concurrency script used 18 workers.
- A separate private MySQL database upgraded from 150 incident-era migrations to 160 current migrations. The synthetic company row remained present. This verifies the forward path on the disposable schema. It does not establish that a particular production schema or dataset is ready for that upgrade.
- The frontend build passed with Vite's chunk-size warning. Configuration, route, and Blade cache builds passed on PHP 8.5.4 using isolated cache paths.
- Headless Chrome passed 31 role-layout checks, including staff login through Livewire. The stock-transfer cancellation script failed its pending-submit text assertion. The WhatsApp outbox script failed while trying to click a missing element, and the same failure occurred on the unmodified baseline.
- A comparison against the unmodified development baseline reproduced the forged-expense fixture failure, shared stock-location expectation, localized PWA install-button assertion, and service-worker cache-version assertion. The comparison also reproduced two fixture errors in Direct Stock In and POS checkout. Their seeded `DISPENSING` location failed the existing active and sellable location validation before either workflow ran.
- The full suite recorded two HTTP 500 failures. The Products PDF failure reproduced on the unmodified baseline. The Material Accounts failure came from a missing compiled Blade file during the parallel run. A serial rerun returned HTTP 200 and failed the same localized heading assertion as the unmodified baseline.

### Repeat the memory checks

Start a private socket-only MySQL server under `/tmp/hardex-mysql-validation/` with a disposable `hardex_memory_validation` database. Set a synthetic APP_KEY and explicit database credentials in the test environment. Set `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=hardex_memory_validation`, a blank `DB_URL`, and `DB_SOCKET` pointing to that private server. Use `SESSION_DRIVER=database`, `SESSION_COOKIE=hardex_memory_session`, `CACHE_STORE=array`, `MAIL_MAILER=array`, and `SYSTEM_OWNER_EMAIL=admin@buildmart.test`. Build frontend assets before serving the web tests. The matrix requires a PHP memory peak of 64 MiB or less on every patched request.

```bash
php artisan migrate --force
php artisan db:seed --force
umask 077
php tests/MySql/MemoryFixture.php > /tmp/hardex-mysql-validation/fixture.json
python3 tests/MySql/MemoryMatrix.py fixed \
  /tmp/hardex-mysql-validation/fixture.json /tmp/hardex-mysql-validation/results \
  --php /usr/bin/php8.5
```

Use `--sessions-only` to create fresh sessions for an already seeded fixture. For incident controls, use the matrix's `scope` mode with a Git archive checkout passed as `--source`, a unique `--label`, and `--limits 128`. Use `dashboard` mode for the unpatched development baseline. Configure the historical checkout to use the same installed dependencies and built assets. The router terminates a fatal test request after collecting the shutdown sample when PHP permits it.

## Post-fix hardening

**NO-GO for Malata Hardware.** The hardened code passes the three-limit PHP memory matrix. The controlled Dashboard runs still exceed the 2-second target, and broader validation has outstanding failures. Keep Malata Hardware on its verified rollback image while these gates are open.

### Changes

| Area | Files | Change |
|---|---|---|
| Tenant scope | `CompanyScope.php`, `HasCompany.php` | Reuse company-column metadata within the routed request. The cache stores schema booleans keyed by connection, database, prefix, and table. Guard reads still use resolved identities. Commands inspect the schema directly. |
| Dashboard and reports | `resources/views/livewire/dashboard.blade.php`, `StockMovement.php`, `FinancialReportService.php` | Group monthly sales, purchases, and expenses by calendar month. Fetch retail, wholesale, and profit totals in one scoped query. Remove the redundant sales join in ranking queries. Read Dashboard ledger aggregates through a covering index. |
| MySQL plans | `2026_11_24_000001_add_dashboard_aggregation_indexes.php` | Add covering ledger and company/status/date sales indexes with InnoDB's online DDL options. The aggregate uses an explicit ledger index hint because EXPLAIN showed MySQL continuing to choose the old noncovering index when both were available. |
| Seed data | `StockLocationSeeder.php` | Explicitly initialize the operational flags when creating the standard dispensing or store location. Existing records retain their configured flags. |
| Regression coverage | `DashboardMemoryTest.php`, `BranchIsolationTest.php`, `PwaBrandingTest.php`, `ExampleTest.php`, `tests/Browser`, `tests/MySql` | Check financial periods and exclusions, soft deletion and pagination, repair invalid fixtures, exercise browser route loads and posting flows, and record MySQL plans and upgrade checks. |

### Controlled Dashboard comparison

Both revisions used the same private MySQL 8.4.13 database, 256 MiB buffer pool, PHP 8.5.4, 128 MiB PHP limit, 240,000 stock movements, 24,000 sales and 96,000 sale items. Each run started a fresh server and compiled views in a fresh directory. The first row for each revision measures a cold application start. The database buffer pool was left in its existing state. Subsequent requests used warmed application views and database pages.

| Source | Run | Wall time | SQL | Livewire render | Queries | Exact duplicate executions | Schema reads | Peak PHP |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| Initial memory patch | Cold application | 26.05 s | 24.74 s | 25.01 s | 308 | 199 | 153 | 26 MiB |
| Initial memory patch | Warm 1 | 19.10 s | 18.46 s | 18.61 s | 303 | 196 | 153 | 16 MiB |
| Initial memory patch | Warm 2 | 18.53 s | 17.97 s | 18.16 s | 303 | 196 | 153 | 16 MiB |
| Hardened | Cold application | 8.59 s | 7.42 s | 7.65 s | 139 | 49 | 18 | 24 MiB |
| Hardened | Warm 1 | 7.97 s | 7.36 s | 7.50 s | 134 | 46 | 18 | 16 MiB |
| Hardened | Warm 2 | 7.75 s | 7.29 s | 7.42 s | 134 | 46 | 18 | 16 MiB |

Render and SQL times overlap. The final warm request took 7.74 seconds through the Laravel kernel, of which 7.29 seconds was measured SQL time. The earlier shared lab recorded 48–90 seconds. The controlled baseline still showed substantial SQL delays. EXPLAIN showed the old company index `sm_company_idem_uq` feeding grouped aggregates through clustered-row reads. The hardened plans show `stock_movements_dashboard_cover` with `Using index`, and `sales_dashboard_period` on the scoped sales reads. Ledger aggregates still scan substantial portions of the ledger and build temporary groups. The ranked sales queries still perform grouping and filesorts. These scans explain the remaining target gap. Host sampling during the hardened run showed 51–77% idle CPU, 0–1% I/O wait, up to 2,656 blocks read per second, and up to 1,424 blocks written per second. Active MySQL row-lock waits were zero at the initial sampling point.

A separate run added 1,200 purchases and 24,000 actual sale-payment rows to the existing stock and sales workload. The three Dashboard requests returned HTTP 200 in 34.16–51.92 seconds with other validation processes active. The server-wide InnoDB row-lock wait count held at 28 and the active wait count was zero at both snapshots. The extended run verifies that the heavier workload completes, with background contention making its wall times unsuitable as controlled latency samples.

### Regression evidence

- The hardened matrix and the final rerun with the extended purchase and payment fixture each recorded 75 of 75 expected statuses at 128, 256 and 512 MiB. Both included four-way concurrent requests, authenticated staff and customer sessions, and real Livewire updates. Both observed a maximum route peak of 30 MiB. The original hardened matrix recorded a maximum Dashboard peak of 18 MiB, and the extended rerun peaked at 20 MiB on Dashboard.
- The four focused regression cases passed on SQLite with 54 assertions and on MySQL with 52 assertions. The arithmetic covers completed retail and wholesale sales, excluded cancelled and refunded sales, null costs, inclusive month-end dates, branch separation, excluded cancelled purchases, expenses, explicit and legacy stock signs, and weighted valuation. Inventory checks cover ordered results across pages, filter changes from page two, SKU search, and exclusion of a soft-deleted product.
- A six-case accounting rerun passed with 26 assertions across customer and supplier payments, internal sales, and landed costs.
- The focused MySQL run passed 47 of 49 tests with 525 assertions. The two failures involved the known forged-expense fixture and branch access to a shared stock location. A later SQLite rerun passed 15 of 15 branding, branch, and homepage tests with 259 assertions after supplying a real company expense category and correcting locale and redirect expectations. Shared-location authorization remains a release issue pending a decision on the compatibility expectation.
- A fresh private cutover rehearsal advanced from 150 to 161 migrations. Selected identifiers and values in 12 tables matched their pre-upgrade digests, including sale, line item, cash payment, purchase, purchase line, and stock movements. All 367 original role-derived grants and role assignments were preserved. This covers the synthetic records used in the rehearsal.
- The [failure register](production-memory-failures.csv) classifies all 138 original failures and errors. It records 51 existing baseline failures, 83 errors from the existing dispensing seed defect, three outdated expectations, and one parallel-runner environment issue. Historical replays returned matching case results for 57 entries on `50d7213` and 69 on `e0e66e4`. The other entries use the shared fixture failure or independently verified evidence cited in the register. “No equivalent result” identifies cases without a matching runnable result in that revision.
- The complete hardening suite snapshot ran 1,072 tests with 22,020 assertions. It recorded 917 passes, 55 failures, 99 errors, and one skip. The standard dispensing seed error disappeared from this run. Test setup then surfaced wrong-company fixture selections in WhatsApp, manufacturing moulds, and inventory unit suites. After those fixtures used the actor's company or branch explicitly, a 105-case rerun recorded 99 passes, three failures, and three errors. The last five targeted fixture cases recorded three passes and two remaining UI assertions. The date-boundary and subsequent fixture changes received focused reruns. The complete suite remains a release gate.
- Headless Chrome passed 31 role and layout checks. Stock-transfer cancellation passed inline validation, loading and double-click protection, cancellation, and insufficient-stock handling. Browser page loads passed for 13 staff routes at both 1440px and 390px. Chrome also saved an ordered purchase and soft-deleted a product through the confirmation flow, checking both outbox records for company and branch ownership. Customer login, dashboard, debt page, and separate staff and customer manifests passed at both viewport sizes.

## Release validation on 25 November 2026

The release remains **NO-GO** while the two-second Dashboard target and the regression gates are open. All new runs use synthetic data on a private MySQL socket and loopback HTTP servers. The repository's local application environment is outside the lab.

### Query changes

| File | Change and semantics |
|---|---|
| `resources/views/livewire/dashboard.blade.php` | Resolve branch availability once per Livewire render. Combine daily and monthly sale-header totals over a bounded calendar range. Group stock movements by location and product before summing product and location-type quantities. Build the all-time top-selling, wholesale-product and category panels from one sale-item aggregate, with limits of six, five and eight rows respectively. Use product ID to order ties in the two product rankings. Sum wholesale items by customer ID before reading customer details. The sales scopes and the selected branch apply before aggregation. |
| `app/Services/FinancialReportService.php` | Join the scoped product catalog with soft-deleted products excluded to grouped valuation rows. The valuation still uses positive closing quantities and six-decimal incoming weighted costs. Apply half-open date ranges to receiving totals so MySQL can use the date index and SQLite can still include legacy timestamps. |
| `database/migrations/2026_11_25_000002_add_dashboard_stock_receipts_index.php` | Add an online InnoDB covering index on company, movement date, movement type, location, branch and the three quantity columns. The old ledger covering index places product before date and forced a full index scan for the daily receipt card. The added index supports both receipt totals and the direct-stock count. |
| `tests/Feature/DashboardMemoryTest.php` | Assert day and month boundaries, all-time ranks, the exclusion of cancelled and refunded sales, and the separate wholesale quantities and revenue. |
| `tests/MySql/MemoryFixture.php`, `MemoryRequest.php`, `MemoryMatrix.py`, and `DashboardBrowser.mjs` | Grow a populated multi-tenant fixture, capture statement plans and timings, test four simultaneous Dashboard requests with distinct session IDs, and measure browser loading through Livewire initialization and all authorized Chart.js panels. |

The Dashboard still renders its charts in the initial response. Under the tested ledger and sales loads, query execution dominates the initial response. Deferring charts would leave that aggregate work on the database and add requests to complete the Dashboard.

### Dashboard measurements

The [query profile](production-memory-query-profile.md) ranks the 20 highest-cost fingerprints and records their originating methods, use counts, repeated executions, MySQL row counters, indexes and execution plans. The earlier 240,000-movement control returned HTTP 200 on all eight requests. It measured 8.230 s on the first request, 6.999 s at the warm median and 7.265 s at the warm P95. Warm requests executed 125 statements. The first optimization pass completed the 75-request HTTP matrix with 69 HTTP 200 responses and six expected HTTP 302 redirects. Its maximum route peak was 32 MiB. Those intermediate runs used the source before the shared product and category aggregate.

The scalability fixture keeps 30,000 sales and 108,000 sale items across two companies as it grows the stock history. Company-wide requests read the first tenant, which owns 80% of the movements and has two stocking branches. The second company has its own employees, customers, products, sales, purchases, payments and stock locations. The socket-only server uses MySQL 8.4.13, a 384 MiB InnoDB buffer pool, and durable commit flushing. PHP 8.5.4 serves four configured CLI workers on loopback at 128 MiB. The test host has an Intel Core i5-8365U with four cores and eight hardware threads and approximately 19 GiB RAM. The host also runs desktop and test workloads. Cold samples start a new PHP server and Blade directory. MySQL remains running with the fixture already loaded. Warm P95 uses the nearest-rank calculation.

| Synthetic movement rows | First request | Warm median / P95 | Warm median / P95 SQL | Warm queries | Peak PHP | Four-way median / P95 |
|---:|---:|---:|---:|---:|---:|---:|
| 120,000 | 5.774 s | 5.163 / 5.385 s | 4.253 / 4.461 s | 102 | 24 MiB | 7.962 / 9.688 s |
| 500,000 | 11.409 s | 12.991 / 15.775 s | 11.917 / 14.036 s | 102 | 24 MiB | 15.340 / 17.926 s |

Both runs recorded HTTP 200 on the first request, eight warm requests and eight requests in two four-way batches. Each concurrent request used one of four independently saved staff sessions. The MySQL process used logical CPUs 2–5 initially. From the 500,000-movement run it used CPUs 2, 3, 6 and 7 alongside PHP, on two physical cores. The matched test lab uses the other two physical cores. Host scheduling and the affinity change affect latency comparisons between the two sizes. Query counts and memory stayed bounded in both runs.

Chrome 149 completed the 500,000-movement Dashboard with Livewire and all four Chart.js panels ready. At 1440 px, the cold-assets load took 12.258 s and the median of three warm loads was 12.247 s. At 390 px, the first load took 13.920 s and the warm median was 12.502 s. The browser kept all test HTTP traffic on loopback. The initial 120,000-movement browser attempt failed because the test launcher's hostname rule also blocked the loopback IP. Its server benchmark above used a separate HTTP client and completed.

To repeat the scale run, use the private MySQL setup above with a fresh seed. Keep the generated fixture JSON owner-only because it contains synthetic session cookies. Use the same server configuration, CPU allocation and PHP options throughout the comparison.

```bash
umask 077
php tests/MySql/MemoryFixture.php --stock-movements=120000 > "$LAB/fixture.json"
python3 tests/MySql/MemoryMatrix.py dashboard "$LAB/fixture.json" "$LAB/results" \
  --label scale-120000 --limits 128 --repeat 9 --concurrent-requests 8 --browser --php /usr/bin/php8.5
php tests/MySql/MemoryFixture.php --grow-stock-movements=500000 > "$LAB/fixture.json"
python3 tests/MySql/MemoryMatrix.py dashboard "$LAB/fixture.json" "$LAB/results" \
  --label scale-500000 --limits 128 --repeat 9 --concurrent-requests 8 --browser --php /usr/bin/php8.5
php tests/MySql/MemoryFixture.php --grow-stock-movements=1000000 > "$LAB/fixture.json"
python3 tests/MySql/MemoryMatrix.py dashboard "$LAB/fixture.json" "$LAB/results" \
  --label scale-1000000 --limits 128 --repeat 9 --concurrent-requests 8 --browser --php /usr/bin/php8.5
```

The recorded scalability run used a PHP wrapper that set `opcache.enable_cli=1` and `opcache.validate_timestamps=1`. Use that wrapper as the `--php` executable when matching the recorded conditions. Browser measurements require Chrome and Node.js with WebSocket support.

### Regression comparison

The two historical suite snapshots have different coverage and fixture outcomes. The change from 138 to 154 unsuccessful tests comprises 15 additional assertion failures and one additional error. At the identifier level, 56 of the original unsuccessful cases recurred, 82 had no corresponding unsuccessful result, and 98 identifiers appeared in the unsuccessful set for the first time. The earlier dispensing-seed errors cleared when the seed initialized the operating flags. Some tests then reached downstream failures, including fixture selections that picked a different company or branch.

The complete per-case output for the 154-case snapshot was saved under a temporary path that is unavailable in the current workspace. Archived summaries give exact counts for four complete fixture cohorts, and test discovery recovers their identifiers. The register currently identifies 120 of the 154 historical cases and preserves the original 138 entries. The recovered cohorts include 23 sales WhatsApp cases, 22 production-mould cases, 10 purchase WhatsApp cases and nine product-unit cases. Their fixture failures arose from selecting a company, branch, product family or unit by unspecified ordering. A net increase of 16 conceals this larger change in which cases reached an assertion or encountered a fixture error.

The comparisons use private MySQL 8.4.13 and isolated schemas. For same-schema replays, the schema and its migration data can be created once on the candidate and imported into both test databases. The Laravel test runner retains its transaction-based fixture isolation. Run the two checkouts with the same PHP binary, APP_KEY, locale, cache, session and mail drivers, distinct Blade output directories, and separate staff and customer hostnames. Capture the complete runs with `vendor/bin/pest --log-junit <result.xml>` and compare on the test class, method and data set. The CLI uses a 768 MiB limit because PDF font generation exhausted the CLI's default 128 MiB limit in the initial control runs. The HTTP memory gate still runs at 128, 256 and 512 MiB.

The exact shared-location authorization expectation remains open. `StockLocationValuationTest` expects branch-assigned staff to see a shared location and its branch ledger. The existing scope excludes shared locations for restricted staff. The same mismatch was reproduced on the unmodified development source. Resolving it requires a decision on whether that access should be granted.

### Financial reconciliation

The final SQL passed 21 of 22 focused SQLite cases with 267 assertions. The remaining failure is the shared-location expectation at `StockLocationValuationTest.php:131`. The passing assertions cover calendar-day and month boundaries, sales and expense totals, gross profit, wholesale quantities, customer and supplier debt, signed balances, weighted valuation, soft-deleted products in inventory summaries, company and assigned branch access, receipt authorization, transfer valuation, and cancellation restoring stock. Internal transactions preserved company cost and excluded internal revenue from consolidated results. Landed-cost cases reconciled receipt cost, COGS and remaining stock value against explicit expected amounts. The sales-item report preserved historical snapshots and counted header totals once.

### Other release checks

- The candidate passed 20 of 21 focused MySQL cases with 349 assertions. The same shared-location assertion was the sole failure. The private comparison server uses PHP 8.5.4, MySQL 8.4.13 and a 128 MiB buffer pool. It clones schema and migration data from the candidate into separate databases for the two checkouts.
- Vite built the final assets with its chunk-size warning. Laravel built the configuration, route and Blade caches using isolated paths.
- Pint passed for the changed PHP files. The repository-wide inspection reported style findings in 28 unchanged files, including 16 in the separate `medistock` tree.
- Chrome passed 31 role-layout assertions across desktop and mobile widths. The stock-transfer cancellation flow passed validation, reversal and repeat-submit checks. Chrome also completed 13 staff route loads at both widths, verified tenant ownership on the purchase and product outbox events, and verified customer sign-in, balances and the two manifests.

### Summary-table and cache evaluation

- Daily sales and financial summaries would need to restate the affected day on a backdated payment, sale, return or cancellation. The application also applies current role, company and branch visibility when reading the figures. A summary at a coarser authorization scope would prevent those filters from being applied accurately.
- Inventory projections would need to preserve signed movements and the incoming quantity and cost totals by company, branch, location and product. Posting, reversals, landed-cost changes and rebuilding would need to produce the same result as independent calculations from the ledger, including fractional quantities and soft-deleted products.
- A Dashboard cache for critical totals would need to invalidate across every posting and correction path in the committing transaction, including concurrent writes and backdated changes. A response cache also needs to account for role changes. The current candidate reads live ledger and transaction records and keeps the work to one rendered response.

## Deployment and rollback

1. Keep the validated rollback image available and record its digest. Take or confirm a restorable MySQL backup and record the current application migration status. Use the known production PHP 8.5.4 image and extensions for the candidate. Match Malata's 512 MiB PHP limit and four Apache Prefork request workers in staging. The repository's general-purpose Dockerfile currently declares PHP 8.3.
2. Build the candidate from reviewed source using the locked dependencies and `npm ci && npm run build`. Build the Laravel caches with `php artisan config:cache`, `php artisan route:cache`, and `php artisan view:cache`. Keep the existing session configuration, APP_KEY, and persistent storage during cutover.
3. Compare `php artisan migrate:status` in staging with the candidate's migration list. Rehearse every pending migration on a production-sized copy, including the indexes for Dashboard ledger grouping, sales periods, sale items, and daily receipts. Apply the migrations before routing traffic to the candidate. The Dashboard names its ledger and sale-item covering indexes directly. Review index build space, metadata-lock acquisition, replication lag and write overhead in staging. Keep automatic container-start migrations disabled during the rollout after applying them through the reviewed migration job. Check a new staff login, saved staff and customer sessions, Dashboard and branch filtering, product and inventory listings, authorized POS, portal data isolation, manifest colors and icons, and an actual Livewire interaction. Check memory limits and worker count against the production Apache configuration.
4. Canary the image through the existing release process after staging clears the outstanding validation failures. Monitor route-specific 5xx responses, request time, PHP fatal logs, database throughput, and Apache worker and container memory while exercising saved sessions. Verify tenant access across multiple branches.
5. Rehearse application rollback against the upgraded schema before promotion. If the canary regresses, restore the verified previous application image and matching built assets, refresh its application caches, and roll or reload the web workers. Restore the matching queue worker image if it was switched. Keep the applied migrations, indexes, database, and existing sessions in place. Malata's emergency fallback was `cee01c0` on the incident-era schema. Use the rollback artifact verified against the actual cutover schema.
