# Purchase receiving final pre-release audit

**NO-GO for committing the release as it stands.** Reusing a submission ID with changed receipt data returns the original GRN as a success. This behavior prevented a second stock credit in the lab, but the caller receives no conflict explaining that the new quantity, location, notes, or posting mode were ignored. The final audit added tests for this acceptance criterion. Application source was left as submitted for review.

## Git and source

The worktree is on **main** at **fb1aff4**. There were 11 modified tracked files, with 367 additions and 176 deletions before this report.

- Models: GoodsReceivingNote, Purchase, PurchaseItem.
- Service: InventoryService.
- Strings: the English and Swahili purchase catalogs.
- Views: goods receipt detail and the purchase create, edit, list and receive views.
- Untracked release and audit files: the forward submission-ID migration, implementation report, transfer audit, tests under Browser, Feature and MySql, and this report.
- Untracked prior investigation packet: README, audit SQL, SQLite investigation fixture and MySQL concurrency fixture under [docs/investigations/purchase-receiving](investigations/purchase-receiving/README.md). It is unchanged. Keep this historical evidence distinct from the production code change if staging a future commit.
- The ignored local environment, SQLite fixture, projection test configuration and built assets are outside the release diff. Both deferred projection migrations are unchanged relative to baseline. There were no unrelated tracked changes.

PHP syntax checks passed for all changed and untracked PHP files, including the Volt view files. Node syntax, Pint for the additional audit test, `git diff --check` and `composer validate --strict --no-interaction` passed. Composer and npm manifests and locks, JavaScript and CSS sources, and Vite and Tailwind config are unchanged. The changed Blade views reuse utility classes already in baseline templates. This patch introduces no asset rebuild prerequisite for an installation with the existing assets. Fresh image builds still follow the normal locked build.

## Migration and data preservation

I found no customer backup in the workspace. I generated history in an isolated baseline MySQL schema from a previous synthetic backup, dumped it and restored it into a separate disposable target before applying the migration. The data are representative in scale and relationships, with a single tenant and synthetic line, location and payment distributions. The rehearsal was on MySQL **8.4.13**, compared with UHONDO’s reported **8.4.11**. The actual target was verified as `hardex_audit_restore_test`, authenticated as `hardex_receiving@localhost` on the private Unix socket with TCP disabled. The local buffer pool was 64 MiB.

| Measurement | Result |
|---|---:|
| InnoDB allocated data and index estimate at start | 919.95 MiB |
| Purchases | 120,002 |
| Purchase items | 240,002 |
| GRNs | 180,003 |
| GRN items | 360,003 |
| Stock movements | 720,003 |
| Supplier payments | 60,000 |
| Roles / role assignments / role grants | 10 / 1 / 1,368 |
| ADD COLUMN | 57.77 ms |
| Unique index add | 338.89 ms |
| Laravel migrate invocation | 461.13 ms |
| Migration rerun | 5.45 ms, nothing pending |
| GRN tablespace | 96 → 100 MiB, **4 MiB** additional physical space |
| PHP peak allocated memory | 38.5 MiB at a 128 MiB limit |

The measurements exclude temporary MySQL sort peak, binary-log growth and production contention. Existing GRN keys were the primary key on id, the unique company/GRN-number key, and single-column foreign-key indexes on branch, purchase, stock location, default stock location, receiver, poster and cancelling user. The new migration adds nullable `submission_id CHAR(36)` and `UNIQUE grn_purchase_submission_unique (company_id, purchase_id, submission_id)`. It removed none of the nine existing indexes.

SHA-256 comparisons streamed all pre-existing columns across 120 non-migration tables in deterministic row order before migration, after migration and after rerunning it. Purchases, purchase items, GRNs, stock movements, suppliers, supplier payments, debt balances, settings and authorization rows matched exactly. All 180,003 historical GRNs retained a null submission ID. No business stock movement was added. Independent DBA metadata returned zero stock-movement triggers in all three synthetic audit schemas, projection reads were disabled, and both deferred migrations were absent.

In a separate restored fixture, I simulated an interruption after the column add and populated two distinct test identities. A reader held a table metadata lock. The index session entered **Waiting for table metadata lock** and returned MySQL **1205** at a two-second lab timeout. The column and both identities remained intact and the index was absent. After releasing the reader, normal Laravel migrate installed the index, retained both identities, rejected a duplicate with **1062** and reported nothing pending on a second run. No migration rollback was run. The volume fixture’s default DDL lock timeout was one year. That default makes the observed metadata wait a production deployment risk despite the short uncontended build.

## Replay and authorization

- Identical retries returned the same GRN. The composite constraint protects the company/purchase scope, and the purchase row is locked before idempotency lookup and item changes. Direct and draft posting share the ledger writer and roll back with their purchase updates. Transactions use Laravel’s three-attempt deadlock retry. Different purchases using the same raw UUID create separate scoped records. Lookup returned neither another purchase’s receipt nor another actor’s receipt. Company, branch, role and receiving actor checks precede returning a stored receipt.
- At [InventoryService](../app/Services/InventoryService.php#L1293) the scoped lookup has no request-payload comparison. At [service posting](../app/Services/InventoryService.php#L1344) it returns the existing GRN before processing changed input. At [the Livewire submit action](../resources/views/livewire/purchases/receive.blade.php#L288) the lookup can also issue the success redirect before comparing or validating the submitted values. A GET reload can legitimately display the recorded receipt without a POST payload. The POST success path needs its own replay comparison.
- The audit regression cases are in [PurchaseReceivingIntegrityTest.php](../tests/Feature/PurchaseReceivingIntegrityTest.php#L432). SQLite produced 1 pass and 5 failures in six new cases. MySQL produced 4 passes and 5 failures in nine cases, including passes for identical replay, rollback and retry, cross-company access denial, and purchase and actor scoping. The previous 20 independent-worker races, Chrome retry/reload checks and distinct-delivery tests remain valid for their tested inputs.
- Before reconsidering a commit, bind each committed identity to the canonical accepted command, including receipt mode, item IDs, quantities, locations and other submitted receipt fields. Matching replays should return the original GRN. Changed POST data should return an explicit conflict. Keep reload recovery as a read of the saved result and rerun the replay and concurrency gates.

## Production diagnostics

The command reads the deployed Laravel DB configuration without booting its application service providers. It aborts on a database-name mismatch, verifies a read-only session on the actual PDO connection, and runs fixed SELECT statements in a consistent read-only snapshot. It expects no column from the new migration. The exact command was validated with the synthetic database name and company substituted. Synthetic missing credit, unexpected location and amount, direct seven-unit transfer, rapid duplicate candidate and historical pagination all behaved as expected. No production command was executed.

Set the optional location to the POS station's actual dispensing location when known. Set the optional POS user ID when inspecting a stock-location pivot. Leave either blank to obtain broader location evidence. For historical paging, rerun with the returned `next_after_purchase_id` until no rows remain.

~~~bash
docker exec -i -w /var/www/html/uhondohardware \
  -e AUDIT_POS_LOCATION_ID="${AUDIT_POS_LOCATION_ID:-}" \
  -e AUDIT_POS_USER_ID="${AUDIT_POS_USER_ID:-}" \
  -e AUDIT_AFTER_PURCHASE_ID="${AUDIT_AFTER_PURCHASE_ID:-0}" \
  hardex_uhondohardware php -d memory_limit=128M -d zend.exception_ignore_args=1 <<'PHP'
<?php
declare(strict_types=1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
(new Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables)->bootstrap($app);
(new Illuminate\Foundation\Bootstrap\LoadConfiguration)->bootstrap($app);
$expected = 'hardex_uhondohardware_db';
$config = $app['config']->get('database.connections.'.$app['config']->get('database.default'));
$db = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($config);
if (($db['driver'] ?? null) !== 'mysql' || ($db['database'] ?? null) !== $expected) {
    throw new RuntimeException('Configured connection does not match the approved UHONDO database.');
}
$db['options'] = [PDO::MYSQL_ATTR_MULTI_STATEMENTS => false] + ($db['options'] ?? []);
$pdo = (new Illuminate\Database\Connectors\MySqlConnector)->connect($db);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$pdo->exec('SET SESSION max_execution_time=8000, lock_wait_timeout=3');
$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

function rows(PDO $pdo, string $sql, array $args = []): PDOStatement {
    if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) {
        throw new RuntimeException('Expected a read-only SELECT.');
    }
    $statement = $pdo->prepare($sql);
    $statement->execute($args);
    return $statement;
}
function show(PDO $pdo, string $label, string $sql): void {
    echo "\n--- {$label} ---\n";
    $statement = rows($pdo, $sql);
    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
        echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    }
    $statement->closeCursor();
}
function auditInt(string $name): ?int {
    $raw = getenv($name);
    if ($raw === false || $raw === '') return null;
    $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($value === false) throw new RuntimeException("Invalid {$name}.");
    return $value;
}

try {
    $proof = rows($pdo, 'SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version, @@transaction_read_only AS ro')->fetchAll(PDO::FETCH_ASSOC)[0];
    if ($proof['db'] !== $expected || (int) $proof['ro'] !== 1) {
        throw new RuntimeException('Database or read-only verification failed.');
    }
    echo json_encode($proof, JSON_THROW_ON_ERROR), "\n";
    $company = rows($pdo, 'SELECT id, company_name FROM companies WHERE LOWER(TRIM(company_name)) = LOWER(?) LIMIT 2',
        ['UHONDO HARDWARE'])->fetchAll(PDO::FETCH_ASSOC);
    if (count($company) !== 1) throw new RuntimeException('UHONDO HARDWARE company lookup returned zero or multiple matches.');
    echo 'Verified company ', json_encode($company[0], JSON_THROW_ON_ERROR), "\n";
    $vars = $pdo->prepare('SET @c=?, @pos=?, @operator=?, @after=?');
    $vars->execute([$company[0]['id'], auditInt('AUDIT_POS_LOCATION_ID'), auditInt('AUDIT_POS_USER_ID'), auditInt('AUDIT_AFTER_PURCHASE_ID') ?? 0]);

    $incident = <<<'SQL'
i AS (SELECT * FROM purchases WHERE company_id=@c AND reference_number IN
 ('PO-20261210-0001','PO-20261210-0002','PO-20261210-0003','PO-20261210-0004'))
SQL;
    $history = <<<'SQL'
h AS (SELECT id,branch_id,reference_number,received_at FROM purchases
 WHERE company_id=@c AND id>@after AND status='received' ORDER BY id LIMIT 200)
SQL;
    $sign = <<<'SQL'
CASE WHEN COALESCE(m.quantity_in,0)<>0 OR COALESCE(m.quantity_out,0)<>0
 THEN COALESCE(m.quantity_in,0)-COALESCE(m.quantity_out,0)
 WHEN m.movement_type IN ('sale_out','internal_sale_out','transfer_out','transfer_cancel_out',
  'adjustment_out','damage_out','purchase_receipt_reversal','production_consumption','curing_release_out','curing_damage')
 THEN -m.quantity ELSE m.quantity END
SQL;
    $grn = "CONCAT('App',CHAR(92),'Models',CHAR(92),'GoodsReceivingNote')";
    $purchase = "CONCAT('App',CHAR(92),'Models',CHAR(92),'Purchase')";
    $transfer = "CONCAT('App',CHAR(92),'Models',CHAR(92),'StockTransfer')";

    show($pdo, 'A Incident purchases', "WITH $incident ".<<<'SQL'
SELECT i.id,i.reference_number,i.company_id,i.branch_id,s.name AS supplier,i.status,i.payment_status,
       i.purchase_date,i.created_at,i.received_at,i.total_amount,i.paid_amount,i.balance_amount,
       (SELECT COUNT(*) FROM goods_receiving_notes g WHERE g.company_id=@c AND g.purchase_id=i.id) AS grns
FROM i LEFT JOIN suppliers s ON s.id=i.supplier_id AND s.company_id=@c ORDER BY i.reference_number
SQL);

    show($pdo, 'B GRN headers including drafts and empty GRNs', "WITH $incident ".<<<'SQL'
SELECT i.reference_number,g.id,g.grn_number,g.status,g.branch_id,g.stock_location_id,g.received_date,g.posted_at,g.received_by
FROM i JOIN goods_receiving_notes g ON g.company_id=@c AND g.purchase_id=i.id
ORDER BY i.reference_number,g.id
SQL);

    show($pdo, 'B Purchase items and GRNs', "WITH $incident,".<<<'SQL'
grn_lines AS (
 SELECT g.purchase_id,g.id AS grn_id,g.grn_number,g.status,g.branch_id AS grn_branch_id,g.received_date,g.posted_at,
        l.id AS grn_line_id,l.purchase_item_id,l.stock_location_id,l.received_quantity,l.conversion_factor_snapshot,l.stock_quantity
 FROM i JOIN goods_receiving_notes g ON g.company_id=@c AND g.purchase_id=i.id
 JOIN goods_receiving_note_items l ON l.company_id=@c AND l.goods_receiving_note_id=g.id
)
SELECT i.reference_number,pi.id AS item_id,pi.product_id,p.name,pi.ordered_quantity,pi.received_quantity,
       pi.base_received_quantity,pi.purchase_conversion_factor,l.grn_id,l.grn_number,l.status AS grn_status,
       l.grn_branch_id,l.posted_at,l.received_date,l.grn_line_id,l.stock_location_id,
       l.received_quantity AS grn_received_quantity,l.conversion_factor_snapshot,l.stock_quantity
FROM i LEFT JOIN purchase_items pi ON pi.company_id=@c AND pi.purchase_id=i.id
LEFT JOIN products p ON p.id=pi.product_id AND p.company_id=@c
LEFT JOIN grn_lines l ON l.purchase_id=i.id AND l.purchase_item_id=pi.id
ORDER BY i.reference_number,pi.id,l.grn_id,l.grn_line_id
SQL);

    show($pdo, 'C Expected versus posted by GRN product branch and location', "WITH $incident,".<<<SQL
g AS (SELECT n.* FROM goods_receiving_notes n JOIN i ON i.id=n.purchase_id WHERE n.company_id=@c),
e AS (
 SELECT g.id AS grn_id,l.product_id,l.stock_location_id,g.branch_id,COUNT(*) AS line_count,
        SUM(COALESCE(l.stock_quantity,0)) AS expected_units,SUM(l.stock_quantity IS NULL) AS unknown_units
 FROM g JOIN goods_receiving_note_items l ON l.goods_receiving_note_id=g.id AND l.company_id=@c
 WHERE g.status='posted' GROUP BY g.id,l.product_id,l.stock_location_id,g.branch_id
), a AS (
 SELECT g.id AS grn_id,m.product_id,m.stock_location_id,m.branch_id,
        SUM(m.movement_type IN ('purchase_in','purchase_receipt')) AS credit_count,
        SUM(CASE WHEN m.movement_type IN ('purchase_in','purchase_receipt') THEN $sign ELSE 0 END) AS gross_units,
        SUM($sign) AS net_units
 FROM g JOIN stock_movements m ON m.company_id=@c AND m.reference_type=$grn AND m.reference_id=g.id
 WHERE m.movement_type IN ('purchase_in','purchase_receipt','purchase_receipt_reversal')
 GROUP BY g.id,m.product_id,m.stock_location_id,m.branch_id
), k AS (
 SELECT grn_id,product_id,stock_location_id,branch_id FROM e
 UNION SELECT grn_id,product_id,stock_location_id,branch_id FROM a
)
SELECT i.reference_number,k.*,e.line_count,e.expected_units,e.unknown_units,a.credit_count,a.gross_units,a.net_units,
 CASE WHEN e.grn_id IS NULL THEN 'Unexpected posting group or location'
      WHEN e.unknown_units>0 THEN 'Missing GRN stock quantity evidence'
      WHEN a.grn_id IS NULL THEN 'Missing posting group'
      WHEN a.credit_count<>e.line_count OR a.gross_units<>e.expected_units THEN 'Quantity or count mismatch'
      WHEN a.net_units<>a.gross_units THEN 'Review reversals'
      ELSE 'Credit reconciles' END AS finding
FROM k JOIN g ON g.id=k.grn_id JOIN i ON i.id=g.purchase_id
LEFT JOIN e ON (e.grn_id,e.product_id,e.branch_id)=(k.grn_id,k.product_id,k.branch_id) AND e.stock_location_id<=>k.stock_location_id
LEFT JOIN a ON (a.grn_id,a.product_id,a.branch_id)=(k.grn_id,k.product_id,k.branch_id) AND a.stock_location_id<=>k.stock_location_id
ORDER BY i.reference_number,k.grn_id,k.product_id,k.stock_location_id
SQL);
    show($pdo, 'C Legacy purchase-linked stock movements', "WITH $incident ".<<<SQL
SELECT i.reference_number,m.id,m.product_id,m.branch_id,m.stock_location_id,m.movement_type,m.movement_date,$sign AS signed_units
FROM i JOIN stock_movements m ON m.company_id=@c AND m.reference_type=$purchase AND m.reference_id=i.id
WHERE m.movement_type IN ('purchase_in','purchase_receipt','purchase_receipt_reversal')
ORDER BY i.reference_number,m.id
SQL);

    show($pdo, 'D Current product balances by location and optional POS assignment', "WITH $incident,".<<<SQL
products_in_scope AS (
 SELECT DISTINCT i.branch_id,pi.product_id FROM i JOIN purchase_items pi ON pi.company_id=@c AND pi.purchase_id=i.id
)
SELECT s.branch_id,s.product_id,sl.id AS location_id,sl.name,sl.type,sl.is_dispensing_location,sl.status,
       sl.is_active,sl.can_receive_stock,sl.can_sell,sl.is_sellable,sl.id=@pos AS selected_pos,
       COALESCE(SUM($sign),0) AS current_units,
       (SELECT MAX(u.can_sell) FROM user_stock_locations u JOIN users a ON a.id=u.user_id AND a.company_id=@c
        WHERE u.user_id=@operator AND u.stock_location_id=sl.id AND (u.company_id IS NULL OR u.company_id=@c)) AS operator_sell_pivot
FROM products_in_scope s JOIN stock_locations sl ON sl.company_id=@c AND sl.branch_id=s.branch_id
LEFT JOIN stock_movements m ON m.company_id=@c AND m.branch_id=s.branch_id
 AND m.product_id=s.product_id AND m.stock_location_id=sl.id
GROUP BY s.branch_id,s.product_id,sl.id,sl.name,sl.type,sl.is_dispensing_location,sl.status,sl.is_active,sl.can_receive_stock,sl.can_sell,sl.is_sellable
ORDER BY s.branch_id,s.product_id,sl.id
SQL);

    show($pdo, 'E Subsequent transfers from each posted receiving location', "WITH $incident,".<<<SQL
l AS (
 SELECT DISTINCT i.reference_number,g.id AS grn_id,g.branch_id,g.posted_at,gi.product_id,gi.stock_location_id
 FROM i JOIN goods_receiving_notes g ON g.company_id=@c AND g.purchase_id=i.id AND g.status='posted'
 JOIN goods_receiving_note_items gi ON gi.company_id=@c AND gi.goods_receiving_note_id=g.id
)
SELECT l.*,t.id AS transfer_id,t.transfer_number,t.status,t.completed_at,t.cancelled_at,t.to_location_id,d.name AS destination,
       CASE WHEN l.posted_at IS NULL THEN 'Missing posting time' WHEN t.id IS NULL THEN 'No qualifying direct transfer found'
            ELSE 'Review destination credit and cancellations' END AS finding,
       SUM(CASE WHEN m.stock_location_id=t.to_location_id THEN $sign ELSE 0 END) AS net_destination_credit
FROM l LEFT JOIN stock_transfers t ON t.company_id=@c AND t.branch_id=l.branch_id AND t.from_location_id=l.stock_location_id
 AND t.completed_at>=l.posted_at AND (@pos IS NULL OR t.to_location_id=@pos)
 AND EXISTS (
  SELECT 1 FROM stock_movements tm WHERE tm.company_id=@c AND tm.branch_id=l.branch_id
   AND tm.product_id=l.product_id AND tm.reference_type=$transfer AND tm.reference_id=t.id
   AND tm.movement_type IN ('transfer_in','transfer_out','transfer_cancel_in','transfer_cancel_out')
 )
LEFT JOIN stock_locations d ON d.company_id=@c AND d.id=t.to_location_id
LEFT JOIN stock_movements m ON m.company_id=@c AND m.branch_id=l.branch_id AND m.product_id=l.product_id
 AND m.reference_type=$transfer AND m.reference_id=t.id
 AND m.movement_type IN ('transfer_in','transfer_out','transfer_cancel_in','transfer_cancel_out')
GROUP BY l.reference_number,l.grn_id,l.branch_id,l.posted_at,l.product_id,l.stock_location_id,
 t.id,t.transfer_number,t.status,t.completed_at,t.cancelled_at,t.to_location_id,d.name
ORDER BY l.reference_number,l.grn_id,l.product_id,t.completed_at,t.id
SQL);

    show($pdo, 'F Historical Received pages and missing credit candidates', "WITH $history ".<<<SQL
SELECT h.*, MAX(h.id) OVER () AS next_after_purchase_id,
 CASE WHEN EXISTS (
   SELECT 1 FROM goods_receiving_notes g JOIN stock_movements m
   ON m.company_id=@c AND m.branch_id=h.branch_id AND m.reference_type=$grn AND m.reference_id=g.id
   WHERE g.company_id=@c AND g.purchase_id=h.id AND g.status='posted'
   AND m.movement_type IN ('purchase_in','purchase_receipt') AND ($sign)>0
 ) THEN 'GRN credit found'
 WHEN EXISTS (
   SELECT 1 FROM stock_movements m WHERE m.company_id=@c AND m.branch_id=h.branch_id
   AND m.reference_type=$purchase AND m.reference_id=h.id
   AND m.movement_type IN ('purchase_in','purchase_receipt') AND ($sign)>0
 ) THEN 'Legacy purchase credit found'
 ELSE 'No linked positive credit found' END AS finding
FROM h ORDER BY h.id
SQL);

    show($pdo, 'G Possible repeat partial receipts for incident and current history page', "WITH $incident,$history,".<<<'SQL'
scope AS (SELECT id,reference_number FROM i UNION DISTINCT SELECT id,reference_number FROM h)
SELECT s.reference_number,g1.id AS first_grn,g2.id AS second_grn,g1.posted_at AS first_post,g2.posted_at AS second_post,
       a.purchase_item_id,a.product_id,a.stock_location_id,a.received_quantity,a.stock_quantity
FROM scope s JOIN goods_receiving_notes g1 ON g1.company_id=@c AND g1.purchase_id=s.id AND g1.status='posted'
JOIN goods_receiving_notes g2 ON g2.company_id=@c AND g2.purchase_id=s.id AND g2.id>g1.id AND g2.status='posted'
 AND g2.branch_id=g1.branch_id AND g2.received_by=g1.received_by AND g2.received_date=g1.received_date
 AND ABS(TIMESTAMPDIFF(SECOND,g1.posted_at,g2.posted_at))<=15
JOIN goods_receiving_note_items a ON a.company_id=@c AND a.goods_receiving_note_id=g1.id
JOIN goods_receiving_note_items b ON b.company_id=@c AND b.goods_receiving_note_id=g2.id
 AND b.purchase_item_id=a.purchase_item_id AND b.product_id=a.product_id AND b.stock_location_id=a.stock_location_id
 AND b.received_quantity=a.received_quantity AND b.stock_quantity<=>a.stock_quantity
ORDER BY s.id,g1.id,g2.id,a.id LIMIT 250
SQL);
} finally {
    $pdo->exec('ROLLBACK');
}
PHP
~~~

A and B establish the purchase and receipt evidence. C reports missing groups, extra groups from other locations or branches, quantities and reversal differences. D shows current signed stock, which can differ from received amounts after sales and transfers. Its operator pivot is an assignment clue, so confirm current role, feature and selected branch in the app. E traces a direct transfer at or after posting and its net credit after cancellations. It cannot trace a particular delivery through fungible stock, indirect transfers or missing timestamps. F is a bounded screen for a Received purchase without a known positive same-branch linked credit. G flags near-simultaneous identical partial lines for manual review. Equal legitimate deliveries can appear in G.

## Production preflight and future rollout

Run fresh host and target checks before authorizing any future deployment. The old 600 MiB available and no-swap observations are historical.

~~~bash
free -h
swapon --show
df -h / "$(docker info --format '{{.DockerRootDir}}')"
docker stats --no-stream
docker inspect --format '{{.Name}} memory={{.HostConfig.Memory}} swap={{.HostConfig.MemorySwap}}' hardex_uhondohardware
docker exec hardex_uhondohardware sh -c 'df -h /var/www/html/uhondohardware /tmp; php -v'
~~~

On the approved MySQL connection, the DBA should also check the real datadir and temporary-file filesystem, current table sizes, and old InnoDB transactions or pending metadata locks. For example, these statements are read-only:

~~~sql
SELECT @@datadir, @@tmpdir, @@innodb_buffer_pool_size, @@GLOBAL.lock_wait_timeout;
SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH
FROM information_schema.TABLES
WHERE TABLE_SCHEMA='hardex_uhondohardware_db'
  AND TABLE_NAME IN ('goods_receiving_notes','purchases','stock_movements');
SELECT trx_mysql_thread_id, trx_started, trx_state
FROM information_schema.innodb_trx ORDER BY trx_started LIMIT 20;
SELECT OBJECT_NAME, LOCK_TYPE, LOCK_STATUS, OWNER_THREAD_ID
FROM performance_schema.metadata_locks
WHERE OBJECT_SCHEMA='hardex_uhondohardware_db' AND OBJECT_NAME='goods_receiving_notes';
~~~

After the release blocker is corrected and approval is granted, schedule a maintenance window for one target container at a time. Verify a restorable backup, measured host and cgroup headroom for MySQL DDL, temporary files and the normal Apache workload. If available memory is still near the prior 600 MiB and capacity for a safe index build and recovery is unproven, defer the migration. Prefer already-built release assets to parallel dependency or image builds on the host.

Drain target traffic and any target workers that can write to purchasing, then check for open transactions again. Have the DBA set or supervise a bounded metadata-lock wait for the migration’s connection and watch the lock queue. A waiting DDL can hold up subsequent access. The 461 ms lab time is not a downtime estimate. Use the standard release workflow and permissions, apply the forward migration with the projection migrations deferred, and verify the index, trigger absence and cache rebuild as www-data before resuming traffic. Check staff and portal login and an authorized receiving smoke test. Recheck memory, disk and query pressure before touching the next customer. Keep unrelated containers running.

Neither commit nor deployment was performed. Historical repair remains a separate operation requiring explicit approval.
