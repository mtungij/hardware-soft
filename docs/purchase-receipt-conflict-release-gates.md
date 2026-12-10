# Purchase receipt submission conflict and release gates

The POST replay blocker identified in the [final pre-release audit](purchase-receiving-pre-release-audit.md) is closed in isolated validation against the working tree based on `fb1aff4`. Production rollout remains subject to target preflight and approval.

The application now records a SHA-256 fingerprint of the accepted receipt in the same transaction as the GRN. A matching POST retry for the authorized purchase and original receiver returns the existing GRN without changing stock or finances. A changed POST displays a receipt error without a success redirect. The service compares the fingerprints under the purchase lock before checking whether the order is still receivable, so an exact retry also works after the receipt fulfils the order.

The fingerprint covers the posting mode, receipt date, header and line notes, receiving locations, quantities, batch and expiry details, markup, supplier references, additional costs and any manually assigned GRN number. Equivalent numeric representations and reordered lines or charge rows replay successfully. Generated GRN previews and unused rows are excluded.

The forward migration adds a nullable `submission_payload_hash` column. A previously committed submission with no fingerprint returns a specific validation error on POST. The original receiver can still recover the recorded GRN through the receiving URL. This preserves recovery from a lost response for receipts written before the migration.

## Isolated validation

The focused regression selection covers staff and customer sign-in, cold saved sessions, Dashboard sales aggregates, POS stock deduction, purchase and GRN flows, transfer cancellation, purchase costs and payment balances, sales reporting, roles and tenant and branch isolation. Receipt regressions cover 14 changed payload variants, an exact replay after order fulfilment, legacy submission recovery and the draft-to-post conflict.

| Gate | Result |
| --- | --- |
| In-memory SQLite | 48 tests passed, 585 assertions |
| Isolated MySQL | 48 tests passed, 583 assertions |
| MySQL concurrency | 25 two-worker races passed across five scenarios. All five same-ID conflicts produced one GRN, one winning stock credit and one explicit rejection. |
| Code checks | Pint, JavaScript syntax and Git whitespace checks passed. |

Chrome verified the receiving buttons were disabled during a pending submission and confirmed the matching POST retry, visible validation for the changed POST, reload recovery and a fresh identity for the next delivery. Livewire conveyed the conflict in its HTTP 200 response as a validation message without a success redirect. The database showed one GRN, one movement credit for 20 units and final stock of 120 units.

All 32 Apache probes returned HTTP 200 directly using fresh authenticated sessions with redirect following disabled. The probes ran on a MySQL fixture with over 120,000 stock movements and 30,000 sales. PHP peak allocated memory was 20 MiB in both configuration modes at the 128 MiB limit.

| Route | Uncached peak | Cached peak |
| --- | ---: | ---: |
| Customer Dashboard | 8 MiB | 8 MiB |
| Staff Dashboard | 16 MiB | 16 MiB |
| Staff Dashboard, four concurrent requests | 14 MiB | 14 MiB |
| Products | 14 MiB | 14 MiB |
| Inventory Summary | 14 MiB | 14 MiB |
| POS | 20 MiB | 20 MiB |
| Purchase receiving | 14 MiB | 14 MiB |
| Purchase reports | 14 MiB | 14 MiB |

The migration rehearsal used an offline MySQL 8.4.13 instance with a restricted test account and a synthetic restored schema. It verified counts and digests of existing columns in 120 tables, including the role and permission tables, and found all 180,003 historical GRN fingerprints null. The scoped unique submission index was preserved. The observed ALTER took 79 ms, PHP allocated at most 38.5 MiB at the 128 MiB limit, and the GRN tablespace file stayed at 100 MiB. A second migration run reported nothing to migrate. Stock Projection reads were disabled and metadata showed zero stock-movement triggers on each of the three test schemas.

## Deployment prerequisite

Apply both forward receipt migrations through the standard deployment workflow before admitting receipt writes from the updated application. Refresh target-specific preflight measurements and verify the restorable backup, DDL capacity and runtime permissions as described in the [pre-release audit](purchase-receiving-pre-release-audit.md). The rehearsal measurements are from isolated synthetic data. Production deployment and historical repair require separate authorization.
