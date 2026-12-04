# POS quotations

The POS can save a quotation or queue WhatsApp text and/or a PDF for the same cart. Quotation history is under **Sales → Quotations**. Staff can preview, print, download, duplicate, cancel, and retry from the detail page. Customer phone edits are saved on that quotation. A walk-in quotation uses a name and phone snapshot and needs no customer account.

The feature extends `quotations` and `quotation_items`. The existing B2B quotation and proforma flows have their own entry points. A POS quotation supports up to 100 cart lines. POS snapshots contain products, selling units, conversion factors, location IDs, quantities, price mode, currency, discounts and VAT. Status becomes expired after the optional validity date passes. History retains expired, cancelled and converted quotations.

**Convert to Sale** opens the POS and uses current prices, authorised selling locations, stock, selling units and VAT. The cashier reviews the quoted and current figures. The POS checks that review again when posting. A row lock on the quotation and the unique `sales.source_quotation_id` constraint protect against concurrent checkout. The sale and quotation link commit together.

## Permissions

Use the existing company role editor. The POS action requires `sales.create` and `quotations.create`. History requires `quotations.view`. Sending, conversion and cancellation require `quotations.send`, `quotations.convert` and `quotations.cancel` respectively. Conversion also requires `sales.create`. Staff preview, print and download of POS quotations require `quotations.print` in addition to view access. The migration copies existing quotation-view role and direct grants to the new print permission. Company, branch and selling-location permissions also apply.

## GOWA delivery

The application uses the existing company device, WhatsApp settings, queue and communication logs. It uploads a local private PDF as a multipart document. Text plus PDF creates two tracked outbox messages. Retrying selectively re-queues the unsuccessful part. If a send times out after the request starts, HARDEX waits for staff to check with the recipient before they choose whether to retry.

An accepted response is recorded when GOWA returns a message ID. HARDEX tracks provider acceptance. Recipient delivery receipts require a separate webhook integration. If the installed provider lacks file support, set `GOWA_QUOTATION_DOCUMENTS=false` to offer text and manual PDF download. Keep the web and existing WhatsApp worker on the same private storage volume. See the [WhatsApp worker instructions](whatsapp-notifications.md) and [GOWA API specification](https://github.com/aldinokemal/go-whatsapp-web-multidevice/blob/main/docs/openapi.yaml).

## Docker release

Use the repository workflow on an approved release revision and take a restorable backup. Verify this migration on a restored production-like copy, including existing quotation counts, role assignments, grants and the `sales.source_quotation_id` unique index. Keep the deferred Stock Projection migrations out of the release. The Dockerfile builds Composer dependencies and frontend assets from their lock files.

```sh
umask 022
git pull --ff-only origin main
docker build -t hardex:quotation-release .
```

Use the existing rollout to stage the image with the application's persistent database and storage configuration. With the existing service stopped from serving the candidate until its schema and caches are ready, run these commands against its staged application container. Set `APP_CONTAINER` to that container name.

```sh
docker exec --user www-data "$APP_CONTAINER" php artisan migrate --force
docker exec --user www-data "$APP_CONTAINER" php artisan config:cache
docker exec --user www-data "$APP_CONTAINER" php artisan route:cache
docker exec --user www-data "$APP_CONTAINER" php artisan view:cache
docker exec --user www-data "$APP_CONTAINER" php artisan queue:restart
```

Roll the existing WhatsApp worker to the same image if it runs separately. Verify permissions for its private document volume and `storage` and `bootstrap/cache`. Use the existing Docker environment and secrets. On a rollout failure, restore the previous image and rebuild its caches. Keep the additive quotation schema and historical documents available.

## Validation commands

```sh
php -d memory_limit=128M vendor/bin/pest tests/Feature/PosQuotationTest.php
node tests/Browser/PosQuotation.mjs
QUOTE_BROWSER_CACHED=1 QUOTE_BROWSER_LARGE=1 node tests/Browser/PosQuotation.mjs
```

The browser regression creates a private SQLite database, fakes GOWA requests in the worker, and prints the directory containing screenshots and request memory metrics. The MySQL suite uses the repository database safety guard. Run `tests/MySql/PosQuotationConcurrency.php` separately against a seeded disposable MySQL schema configured with the same restricted test account and socket.

## Implementation files

- `app/Services/PosQuotationService.php`, `PosQuotationDelivery.php`, and `app/Support/PosDiscount.php` implement the POS snapshot, delivery, review and pricing rules.
- `app/Services/InventoryService.php`, `LocationPriceService.php`, and `ProductUnitConversionService.php` share the pricing arithmetic and post the linked sale in the existing inventory transaction.
- `app/Models/Quotation.php`, `QuotationItem.php`, and `Sale.php` use the fields and unique sale link added by `database/migrations/2026_12_04_000001_extend_quotations_for_pos.php`.
- `app/Services/WhatsAppNotificationService.php`, `app/Jobs/SendWhatsAppNotification.php`, `app/Support/WhatsAppPhone.php`, and `config/gowa.php` integrate the quotation with the existing outbox.
- `app/Http/Controllers/B2bDocumentController.php`, the B2B and quotation document services, and `resources/views/documents/quotations/` enforce private access and render the branded PDF.
- `resources/views/livewire/pos/`, `resources/views/livewire/quotations/`, `resources/views/livewire/customer/quotations/`, the shared modal and the Sales navigation provide the staff screens and protect the portal document boundary. The English and Swahili translations live under `resources/lang/`.
- `database/seeders/RolePermissionSeeder.php` and `app/Support/RolePermissionCatalog.php` register and group the permission.
- `tests/Feature/PosQuotationTest.php`, `tests/Unit/PosDiscountTest.php`, `tests/Browser/PosQuotation.mjs` and its fixture, and `tests/MySql/PosQuotationConcurrency.php` provide automated coverage.

## Validation results

- SQLite passed 24 quotation, POS and discount cases at 128 MiB. MySQL 8.4 passed all 12 quotation cases and the 11 existing POS discount cases across two runs.
- MySQL ran four simultaneous checkout attempts for one quotation. One linked sale and one payment posted, and the ledger deducted two units once. The forward migration preserved selected fields in 12 tables containing synthetic legacy quotations, sales, stock movements, payments and role grants.
- In both warehouse modes, the SQLite and MySQL quotation tests compared database contents before and after saving, sending, resending, printing, cancelling and expiration. They found zero inventory or financial changes.
- Chrome passed at 320, 375, 768, 1024, 1280 and 1920 pixels with cached and uncached Laravel configuration. It exercised both languages, both themes, autofill, save, fake delivery failure and selective retry, print preview, PDF download, and conversion review. It also signed into the staff and customer portals and verified that the customer PDF route returned 404 for a POS quotation.
- With Laravel caches and 120,000 synthetic stock movements, the authenticated Dashboard and POS peaked at 14 MiB. Quotation history peaked at 12 MiB, PDF download at about 21 MiB, and the busiest Livewire request at 36 MiB. The measured application pages returned HTTP 200 under the 128 MiB limit.
- The existing WhatsApp delivery and localization suite passed 43 cases. The broader authentication, purchase, transfer, permission and tenant run recorded 120 passes, six credential-fixture errors and five skips. The accounting, sales report, POS, warehouse and permission run passed 47 of 48 cases. A clean baseline reproduced the warehouse route's HTTP 404 and the customer credential fixture's parser error. The full repository suite remains open. A grouped regression run also hit the 128 MiB limit in an existing mPDF font-writing path.

## Multi-location repair

The initial POS quotation implementation required `products.branch_id` to equal the selected POS branch. A company-wide Admin could see and sell the branchless product `test` from MOMBASA GODWON, but the quotation lookup excluded that product and reported a combined product/location error. The stock ledger tied the item to the authorised selling location in Main Branch.

The quotation lookup now applies the same company and staff product scopes as checkout. The POS catalogue, checkout validation and quotation preparation use the same selling location list, including explicit assignments. Quotation preparation uses the existing dispensing-location selection without provisioning a location. Validation messages distinguish missing and inactive products, unavailable or unauthorised locations, invalid selling units and insufficient stock.

The two-line regression fixture covers 75 boxes at Dispensing Area and 8 pieces at MOMBASA GODWON. It checks the TZS 38,000 quote, fake WhatsApp delivery and PDF, conversion into the POS cart, and a single TZS 38,000 payment. Checkout leaves 74 boxes and 7 pieces at their respective sources. The fixture also holds a piece of the warehouse product at Dispensing Area and checks its quantity after checkout.

The reported local data reproduced the original Swahili validation message in a read-only transaction. The same computation returned TZS 38,000 with no shortages after the fix. The SQLite POS suite passed 41 cases, the broader SQLite suite passed 112 cases with five Stock Projection skips, and the MySQL suite passed 19 cases. The MySQL four-way checkout race again posted one payment and one sale. The cached Chrome fixture recorded HTTP 200 for the POS, quotation preview and PDF, with a 36 MiB peak across the measured requests under the 128 MiB limit.

Run the focused staff browser fixture with `QUOTE_BROWSER_MULTI_LOCATION=1 node tests/Browser/PosQuotation.mjs`. Add `QUOTE_BROWSER_CACHED=1 QUOTE_BROWSER_LARGE=1` for the cached memory check. The default browser fixture also exercises the customer portal. The multi-location staff fixture leaves customer session coverage to the independent authentication regression tests.
