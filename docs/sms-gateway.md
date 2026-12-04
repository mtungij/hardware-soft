# Kadolab SMS gateway

Open Customer Communication → SMS Settings to configure the current company. SMS starts disabled. Authorized administrators can replace the encrypted token or remove it with confirmation. Leaving the token field blank preserves it. Test SMS requires its own send action.

POS → Send SMS previews the quotation total, recipient, message and estimated segment count. Staff can choose the detailed format or summary. The quotation saves through the existing POS service. Sales → Quotations shows its latest SMS status alongside WhatsApp. SMS Logs provides branch-scoped history, details and authorized retries.

## Credentials and delivery

The worker receives a notification ID and uses the owning company’s token for `POST https://sms-api.kadolab.com/api/send-sms`. The JSON contains `phoneNumbers` and `message`. The HTTP client verifies TLS, disables redirects and uses 5-second connection and 15-second request timeouts. Logs retain the HTTP status and an application reason code. Raw provider bodies are discarded.

Accepted reflects gateway acknowledgement. A timeout, 5xx, malformed response or interrupted send has an unknown outcome. Confirm the outcome with Kadolab before initiating a new send. Authorized staff can retry explicit rejections and local credential failures up to three attempts. A 429 requires a one-minute wait. The application allows up to ten estimated segments per message. Confirm the actual segment billing, response schema, originating sender and handset delivery with Kadolab.

Only manually initiated test and quotation SMS are active. The existing scheduler dispatches recovery for already authorized messages left queued after an interruption and marks stale sends unknown.

## Upgrade

Start with the POS quotation schema already applied. Use the existing backup and release workflow. Apply only the two SMS migrations.

```bash
umask 022
php artisan migrate --force --path=database/migrations/2026_12_04_000002_create_sms_gateway_tables.php
php artisan migrate --force --path=database/migrations/2026_12_04_000003_add_sms_permissions.php
```

Use the standard asset build and rebuild configuration, route and view caches as `www-data`. Restrict access to cached configuration and `.env`. The two deferred Stock Projection migrations are outside this upgrade.

| Permission | Default grant |
| --- | --- |
| `sms.settings.view`, `sms.settings.manage`, `sms.test` | Super Admin, Admin |
| `sms.send` | Super Admin, Admin, Manager, Cashier |
| `sms.logs.view`, `sms.logs.retry` | Super Admin, Admin, Manager |

Quotation sends also require the existing quotation permissions. Administrators can grant the SMS permissions to custom roles.

## Worker

Use the database queue with `DB_QUEUE_RETRY_AFTER` greater than 30 seconds. The application default is 120 seconds. The SMS job and worker use a 30-second timeout and a single automatic attempt. Keep the existing Laravel scheduler active for outbox recovery. Use the deployment’s shared cache store for rate limits across web processes.

### Local development

```bash
php -d memory_limit=128M artisan queue:work database --queue=sms --sleep=1 --tries=1 --timeout=30 --memory=112
```

### Supervisor

Add the `hardex-sms` program from `deploy/supervisor/hardex-queue.conf` to the existing Supervisor setup, with paths adjusted to the installation. Reload that program and use its name for status and maintenance.

```bash
sudo supervisorctl reread
sudo supervisorctl update hardex-sms
sudo supervisorctl status hardex-sms
sudo supervisorctl tail hardex-sms
sudo supervisorctl restart hardex-sms
```

### Docker

Rebuild the HARDEX image. Run the targeted migrations above in the existing web service workflow with `RUN_MIGRATIONS=false`. Set `RUN_SMS_WORKER=true` and recreate the existing web container with the same volumes and environment. The bundled Supervisor configuration manages Apache and the SMS worker. Set the service termination grace period to at least 60 seconds to let a claimed request finish.

```bash
docker exec "$APP_CONTAINER" supervisorctl -c /etc/supervisor/hardex-sms.conf status hardex-sms
docker logs --tail 100 "$APP_CONTAINER"
docker exec "$APP_CONTAINER" supervisorctl -c /etc/supervisor/hardex-sms.conf restart hardex-sms
```

If messages stay queued, check that the worker uses the same application database and the `sms` queue, then check token configuration and SMS Logs. The scheduler recovers queued records after an interrupted dispatch. Use SMS Logs for eligible manual retries. Use the named program restart to avoid restarting workers on other queues.

## Local tests and owner validation

Run suites against the isolated database permitted by `tests/TestCase.php`. The SMS tests use Laravel HTTP fakes.

```bash
php -d memory_limit=128M vendor/bin/pest tests/Feature/SmsGatewayTest.php tests/Feature/PosQuotationTest.php
SMS_BROWSER=1 QUOTE_BROWSER_CACHED=1 QUOTE_BROWSER_MULTI_LOCATION=1 QUOTE_BROWSER_LARGE=1 node tests/Browser/PosQuotation.mjs
SMS_BROWSER=1 node tests/Browser/PosQuotation.mjs
```

1. Sign in to the selected company and open SMS Settings.
2. Save that company’s Kadolab token and enable SMS.
3. Enter an approved recipient and explicitly send Test SMS. Check SMS Logs for the HTTP status and application outcome. If Kadolab offers provider-side request details, record the response structure with credentials, phone numbers and message bodies removed.
4. Confirm reception on the physical phone and record the originating number or sender name.
5. Send a POS quotation in the company’s chosen language. Verify the message, the preserved cart, the quotation history and the stock and financial records.
6. Repeat with a second authorized company to verify how Kadolab associates its token with a sending account.

The owner runs these provider checks with authorized credentials and recipients.

## Implementation files

| Area | Files |
| --- | --- |
| Provider, validation and formatting | app/Services/Sms, config/sms.php |
| Credentials and outbox | app/Models/CompanySmsSetting.php, app/Models/SmsNotification.php, app/Jobs/SendSmsNotification.php, app/Http/Controllers/CompanySmsSettingsController.php, bootstrap/app.php |
| Authorization and navigation | app/Support/BranchAccess.php, app/Support/RolePermissionCatalog.php, database/seeders/RolePermissionSeeder.php, resources/views/layouts/app.blade.php, routes/web.php |
| Settings and SMS Logs | resources/views/livewire/settings/sms.blade.php, resources/views/livewire/settings/sms-logs.blade.php, resources/lang/en/sms.php, resources/lang/sw/sms.php |
| POS and history | app/Services/PosQuotationService.php, resources/views/livewire/pos/index.blade.php, resources/views/livewire/quotations/index.blade.php, resources/views/livewire/quotations/show.blade.php, resources/views/livewire/quotations/pos-show.blade.php, resources/views/livewire/quotations/sms-modal.blade.php |
| Worker and recovery | deploy/supervisor/hardex-queue.conf, Dockerfile, docker/entrypoint.sh, docker/supervisord-sms.conf, routes/console.php |
| Tests | tests/Feature/SmsGatewayTest.php, tests/Feature/PosQuotationTest.php, tests/Browser/PosQuotation.mjs, tests/Browser/fixtures/pos-quotation.php |
