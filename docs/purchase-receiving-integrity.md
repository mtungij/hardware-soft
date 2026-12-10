# Purchase receiving integrity implementation

Baseline **fb1aff4**. The two confirmed defects were an unchecked purchase-save status and a receipt number that identified each GRN without identifying the submission that produced it. The normal Receive route posted stock on the baseline. The four UHONDO production purchases remain unclassified. No production connection or production write was made.

## Application changes

| Area | Change |
|---|---|
| [Purchase model](../app/Models/Purchase.php), [create](../resources/views/livewire/purchases/create.blade.php), [edit](../resources/views/livewire/purchases/edit.blade.php) and [list actions](../resources/views/livewire/purchases/index.blade.php) | Create and edit accept Draft and Ordered only, with English and Swahili validation. The model rejects an ordinary transition to Received. Edit, cancel and delete recheck the order under the same parent lock used by receiving. An order with existing posted GRNs cannot be edited as if it were unreceived. |
| [Inventory service](../app/Services/InventoryService.php) and [GRN model](../app/Models/GoodsReceivingNote.php) | A scoped receipt lookup runs with the purchase locked before a new quantity is evaluated. Direct and draft posting share the movement and quantity writer. The purchase changes to Received only after all posted amounts fulfill its ordered lines, in the posting transaction. Partial receipts remain Ordered. A draft remains unposted until its separate posting action succeeds. |
| [Receiving form](../resources/views/livewire/purchases/receive.blade.php) and [GRN detail](../resources/views/livewire/goods-receipts/show.blade.php) | A server-generated UUID identifies a form and is retained in the URL and locked Livewire snapshot. Reloading a recorded submission returns to the purchase and its GRN history. Both submit buttons disable during the request. A fresh receipt starts with a new identity and current remaining quantities. Location is shown per line and in confirmation. |
| [Forward migration](../database/migrations/2026_12_10_000001_add_submission_id_to_goods_receiving_notes.php) | Adds a nullable GRN submission ID and a unique index across company, purchase and submission. Existing GRNs retain null, with no backfill or stock write. Either DDL step can be repeated after an interrupted run. |
| [Feature tests](../tests/Feature/PurchaseReceivingIntegrityTest.php), [MySQL concurrency](../tests/MySql/PurchaseReceivingConcurrency.php) and [Chrome test](../tests/Browser/PurchaseReceiving.mjs) | Cover the baseline defects, stock and financial results, replay, transactional failure, role permissions, two-worker races, real reload and double-click behavior. |

There is no receive-during-create control on the baseline. Immediate receiving means saving the order and opening Receive in the same session. Deferred receiving opens the same route later. Both continue to use the normal GRN and ledger operation. Warehouse and POS location rules are unchanged. Receipt stock stays at the selected receiving location until sold there, transferred or otherwise moved through the existing workflow.

## Idempotency, locks and failure handling

The unique key belongs to one purchase in one tenant. A retry of a committed submission resolves the original GRN, even after the order is fully Received. Replay returns the recorded result for that identity. Staff who intend a different delivery open a fresh receiving form. Matching dates, quantities and products do not deduplicate distinct deliveries. Receipt recovery also checks the authenticated actor, company, branch and receiving role. Service callers without a submission ID retain the existing behavior of starting a separate receipt for each invocation. A retrying service integration must supply and reuse its own UUID.

Both posting paths lock the purchase first. Existing GRNs are locked before affected purchase items, and the service locks item and location rows in ID order within each group. Remaining amounts come from locked items, and submitted locations must still be eligible for that purchase and actor. The stock movement, GRN, received counts and purchase status commit together. Laravel’s existing three-attempt transaction retry handles database deadlocks. A failed insert rolls back both quantities and the submission ID, so retry can succeed. The same draft GRN can post only once. No PO creation, new supplier debt or purchase payment is part of the posting transaction.

The migration intentionally leaves legacy status and quantities alone. Ordinary saves cannot convert or silently repair a historical discrepancy. The read-only audit remains the production investigation path.

## Regression results

- The original purchase actions on fb1aff4 accepted Received without errors. The baseline replay credited 40 units for two calls carrying the same logical 20-unit receipt. The fixed SQLite run passed **30 tests and 453 assertions**. A subsequent focused check covered saving a draft receipt against a draft PO and reusing the same UUID after an injected insert failure.
- Existing authorization, staff login, customer login, cold staff and portal sessions, Dashboard financial aggregates, POS stock deduction, transfer cancellation, report filters and landed-cost tests passed in the focused SQLite selection. The separate initial SQLite purchase and unit run was **24 passed, one skipped** with 122 assertions. The skip was the projection-only test.
- The final isolated MySQL feature selection passed **20 tests and 282 assertions**. The guard verified the schema, authenticated account and private Unix socket. The server had TCP disabled. Both projection migrations were excluded from the disposable MySQL source copy. A DBA metadata query confirmed zero stock-movement triggers in both test schemas. The final input-validation and tenant checks also passed five focused cases and 66 assertions on each engine.
- Chrome on Apache performed an actual staff login, verified both receive buttons became disabled, replayed the original network payload after a successful post, reloaded its original URL and opened a fresh form. The test database finished at **one posted GRN, one movement, 20 received and 120 in stock**. SQLite also verified **100 → 120 → 120 → 150** for a duplicate logical receipt and **100 → 120 → 140 → 150** for separate 20-unit receipts followed by 10.

### Independent MySQL workers

Each round used two PHP processes and independent MySQL connections, released together against the locked purchase. All four cases passed in five rounds, for **20 purchase races**.

| Two concurrent requests on a 50-unit order | Posted GRNs and movements | Stock delta | Remaining | Validation rejections |
|---|---:|---:|---:|---:|
| Same identity, 20 each | 1 | +20 | 30 | 0. Both returned the same GRN ID. |
| Distinct identities, 20 each | 2 | +40 | 10 | 0 |
| Distinct identities, 30 each | 1 | +30 | 20 | 1 |
| Distinct identities, 50 each | 1 | +50 | 0 | 1 |

### Apache and MySQL scale at 128 MiB

Apache prefork with mod_php 8.5.4 and up to four request workers ran against MySQL 8.4.13 on the private socket. The scale fixture had 120,003 stock movements before the browser setup, 30,000 sales, 108,000 sale items, 1,802 purchases, two companies and multiple branches. Numbers below are PHP peak allocated memory, completed SQL statement count and summed SQL time per single request. Every measured request returned **HTTP 200**, including two batches of four concurrent Dashboard requests with distinct saved sessions. Query timing varies with cache warming and concurrent load.

| Route | Uncached MiB / SQL count / SQL ms | Cached MiB / SQL count / SQL ms |
|---|---:|---:|
| Dashboard | 18 / 102 / 1,054 | 16 / 102 / 1,302 |
| Products | 16 / 61 / 53 | 14 / 61 / 59 |
| Inventory Summary | 14 / 46 / 47 | 14 / 46 / 41 |
| Stock by Location | 18 / 54 / 823 | 16 / 54 / 1,169 |
| POS | 22 / 209 / 118 | 20 / 209 / 117 |
| Purchase list | 14 / 43 / 28 | 14 / 43 / 28 |
| Receive purchase | 16 / 73 / 46 | 14 / 73 / 41 |
| Purchase reports | 16 / 45 / 41 | 14 / 45 / 34 |
| Stock transfers | 14 / 40 / 23 | 14 / 40 / 22 |
| Customer Dashboard | 8 / 31 / 20 | 8 / 31 / 18 |
| Staff manifest | 6 / 11 / 7 | 6 / 6 / 3 |
| Customer manifest | 6 / 8 / 4 | 6 / 5 / 2 |

The Dashboard and Stock by Location consumed most of their time in SQL aggregates. POS was the highest query-count and memory route. At the purchase list, receipt-state checks are built into the paginated query using EXISTS instead of a query per purchase. The form batches product receiving preferences and reuses the location list during initialization. The uncached single-line Receive profile recorded two exact repeats among its tracked statements, in locale/branding-related schema metadata and company lookups. This run did not establish the absence of N+1 reads across all POS features or unusually large receiving forms. Peak for four concurrent Dashboard requests was 16 MiB per request uncached and 14 MiB cached. These are synthetic application measurements, not production latency estimates.

### Migration rehearsal

I dumped and restored the prior synthetic MySQL database into an independent schema, then applied the migration. A subsequent migrate reported nothing pending, and calling the migration’s up operation again produced no changes. Hashes over the pre-existing columns of 19 business and permission tables agreed before and after. The restore contained two purchases, two purchase items, three GRNs, three GRN items, three movements, ten roles, 381 permissions and 1,368 role grants. Existing GRNs stayed null for the new ID and the composite unique index was present. The 120,000-movement dataset was loaded for the subsequent Apache checks. A full-volume historical GRN index build on a customer-sized restored copy still belongs in staging.

## Read-only UHONDO diagnostics

The [original incident audit](investigations/purchase-receiving/audit.mysql.sql) remains intact and works before or after this application migration. It compares received order units, factor snapshots, expected stock quantities, movement credits, locations, rapid repeats, branch and company scope. The [transfer follow-up](purchase-receiving-transfer-audit.mysql.sql) traces subsequent transfers from the receiving location and reports the net direct credit to the selected POS location, including cancellation movements. Both scripts ran on the synthetic MySQL schema. The follow-up distinguished zero direct transfer from a verified seven-unit test transfer. A matched transfer of fungible stock is evidence of movement between locations. It does not identify which physical delivery supplied the units.

Run from a terminal that has access to the UHONDO deployment host and these two SQL files. Substitute the actual MySQL container, schema, and an existing restricted MySQL client option file inside that container. The option file must authenticate a SELECT-only account. The commands stream SQL over stdin and do not copy files into the production container. They were not run against production.

~~~bash
docker ps --format 'table {{.Names}}\t{{.Image}}'
export UHONDO_DB_CONTAINER='verified-UHONDO-MySQL-container'
export UHONDO_DB_SCHEMA='verified-UHONDO-schema'
export UHONDO_RO_CLIENT_FILE='/verified/path/to/read-only-client.cnf'

uhondo_mysql() {
  docker exec -i "$UHONDO_DB_CONTAINER" mysql \
    --defaults-extra-file="$UHONDO_RO_CLIENT_FILE" --database="$UHONDO_DB_SCHEMA" --batch "$@"
}

uhondo_mysql <<'SQL'
START TRANSACTION READ ONLY;
SELECT DATABASE(), CURRENT_USER(), VERSION();
SELECT company_id_lookup.id, company_id_lookup.company_name
FROM companies AS company_id_lookup
WHERE LOWER(TRIM(company_id_lookup.company_name)) = LOWER('UHONDO HARDWARE');
ROLLBACK;
SQL
~~~

Verify that the lookup identifies UHONDO and that the schema and account are the approved ones. If no unique company is identified, stop and reconcile the company name using the customer account records. Use the current operator ID if known. The audit returns per-location ledger and POS location eligibility for that actor. The POS feature authorization and the selected location should also be confirmed in the application.

~~~bash
read -r UHONDO_COMPANY_ID
read -r UHONDO_POS_USER_ID
[[ "$UHONDO_COMPANY_ID" =~ ^[1-9][0-9]*$ ]] || exit 1
UHONDO_POS_USER_ID=${UHONDO_POS_USER_ID:-NULL}
[[ "$UHONDO_POS_USER_ID" =~ ^[1-9][0-9]*$ || "$UHONDO_POS_USER_ID" == NULL ]] || exit 1

sed "s/^SET @company_id = NULL, @incident_only = 1, @after_id = 0, @pos_user_id = NULL;$/SET @company_id = $UHONDO_COMPANY_ID, @incident_only = 1, @after_id = 0, @pos_user_id = $UHONDO_POS_USER_ID;/" \
  docs/investigations/purchase-receiving/audit.mysql.sql | uhondo_mysql

read -r UHONDO_POS_LOCATION_ID
[[ "$UHONDO_POS_LOCATION_ID" =~ ^[1-9][0-9]*$ ]] || exit 1
sed "s/^SET @company_id = NULL, @pos_location_id = NULL;$/SET @company_id = $UHONDO_COMPANY_ID, @pos_location_id = $UHONDO_POS_LOCATION_ID;/" \
  docs/purchase-receiving-transfer-audit.mysql.sql | uhondo_mysql
~~~

The audit reports absent credits, quantities and conversion differences, repeated or excess movements, and credits in the wrong recorded location. If the GRN and ledger reconcile at a warehouse, check the trace for POS-bound transfers before calling it missing stock. No direct transfer can be attributed reliably when intermediate transfers, backdated records or incomplete historical references exist. Treat those cases, rapid equal-quantity repeats, and correct balances that disagree only with an unverified screen as inconclusive pending receipt and operator evidence.

## Deployment after review and approval

1. Keep a restorable backup and the current release available. Rehearse the pending migration on a representative restored copy and verify the physical table engine, GRN index build, company and branch permissions, unchanged ledger and supplier records, and valid role grants.
2. Follow the usual fast-forward pull and locked dependency/build workflow with umask 022. Apply the reviewed forward migration before enabling traffic to the new receiver. Keep both Stock Projection migrations deferred, verify no projection triggers are active, and keep the read flag off. Rebuild Laravel caches as www-data.
3. Start with authorized same-session and deferred receives, confirm the GRN IDs and location balances, and check staff/portal sign-in plus cached and uncached requests. Quiesce outstanding receiving forms during any rollback to pre-fix code because that release has no replay protection, even though it can read an upgraded schema.

The implementation changes 11 tracked files and adds six files covering the migration, documentation, diagnostic SQL, and three test entry points. The prior investigation files remain intact. No historical repair command was added. The original investigation included unrelated existing locale and fixture failures. The focused implementation runs leave those cases and the unrestricted suite unverified. Deployment and historical record changes remain pending approval.
