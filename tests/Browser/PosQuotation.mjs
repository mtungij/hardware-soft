// Run with: node tests/Browser/PosQuotation.mjs
// Requires Node 22+ and Chrome (or CHROME_BIN). No browser npm packages needed.
// All database writes use a fresh SQLite database in a temporary directory.
import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { closeSync, mkdirSync, mkdtempSync, openSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { resolve } from 'node:path';
import { createServer } from 'node:net';

const root = resolve(import.meta.dirname, '../..');
const temp = mkdtempSync(`${tmpdir()}/hardex-pos-quotes-`);
const output = mkdtempSync(`${tmpdir()}/hardex-quotation-screenshots-`);
const php = process.env.PHP_BIN || 'php';
const env = { ...process.env, APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_CONFIG_CACHE: `${temp}/config.php`, APP_ROUTES_CACHE: `${temp}/routes.php`, VIEW_COMPILED_PATH: `${temp}/views`, QUEUE_CONNECTION: 'database',
    GOWA_QUOTATION_DOCUMENTS: 'true', GOWA_URL: 'https://gowa.test', GOWA_USERNAME: 'test', GOWA_PASSWORD: 'test',
    LARAVEL_STORAGE_PATH: `${temp}/storage`, STOCK_PROJECTION_DASHBOARD_READS: 'false', APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: `${temp}/test.sqlite`,
    DB_URL: '', CACHE_STORE: 'array', SESSION_DRIVER: 'database', SESSION_SECURE_COOKIE: 'false', SESSION_DOMAIN: '', SESSION_PATH: '/',
    SYSTEM_OWNER_EMAIL: 'admin@buildmart.test', SESSION_LIFETIME: '120',
    SESSION_COOKIE: `hardex_test_${temp.split('-').at(-1)}` };
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let server, chrome, ws;
let serverLog = '';

try {
    mkdirSync(env.VIEW_COMPILED_PATH);
    for (const path of ['framework/cache', 'framework/sessions', 'framework/views', 'logs', 'app/private', 'app/public']) {
        mkdirSync(resolve(env.LARAVEL_STORAGE_PATH, path), { recursive: true });
    }
    closeSync(openSync(env.DB_DATABASE, 'wx', 0o600));
    const migrationPaths = (process.env.SMS_BROWSER === '1' || process.env.ORDER_BROWSER === '1') ? readdirSync(resolve(root, 'database/migrations'))
        .filter(file => file.endsWith('.php') && !/^2026_11_25_00000[34]_/.test(file))
        .map(file => `--path=database/migrations/${file}`) : [];
    execFileSync(php, ['-d', 'memory_limit=128M', 'artisan', 'migrate', '--seed', '--force', ...migrationPaths], { cwd: root, env, stdio: 'pipe' });
    const fixtures = JSON.parse(execFileSync(php, ['tests/Browser/fixtures/pos-quotation.php'], { cwd: root, env }));
    const portFinder = createServer();
    await new Promise(resolve => portFinder.listen(0, '127.0.0.1', resolve));
    const port = portFinder.address().port;
    await new Promise(resolve => portFinder.close(resolve));
    const base = `http://127.0.0.1:${port}`;
    env.APP_URL = base;
    if (process.env.QUOTE_BROWSER_CACHED === '1') {
        for (const command of ['config:cache', 'route:cache', 'view:cache']) {
            execFileSync(php, ['artisan', command], { cwd: root, env, stdio: 'pipe' });
        }
    }
    const router = resolve(temp, 'router.php');
    writeFileSync(router, `<?php
        $_ENV['LARAVEL_STORAGE_PATH'] = getenv('LARAVEL_STORAGE_PATH');
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (preg_match('~^/(?:login|dashboard|pos|products|inventory-summary|quotations|sales-orders|sales|customer-payments|reports|livewire|customer|settings/sms)(?:/|$)~', $path)) {
            register_shutdown_function(fn () => file_put_contents(${JSON.stringify(resolve(output, 'request-metrics.jsonl'))},
                json_encode(['path' => $path, 'status' => http_response_code() ?: 200,
                    'peak_bytes' => memory_get_peak_usage(true), 'memory_limit' => ini_get('memory_limit')]).PHP_EOL, FILE_APPEND));
        }
        return require ${JSON.stringify(resolve(root, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'))};
    `);

    server = spawn(php, ['-d', 'memory_limit=128M', '-S', `127.0.0.1:${port}`, '-t', '.',
        router], {
        cwd: `${root}/public`, env: { ...env, APP_URL: base }, stdio: ['ignore', 'pipe', 'pipe'],
    });
    server.stderr.on('data', data => { serverLog = (serverLog + data).slice(-4000); });
    chrome = spawn(process.env.CHROME_BIN || 'google-chrome', [
        '--headless', '--no-sandbox', '--disable-gpu', '--remote-debugging-port=0',
        `--user-data-dir=${temp}/chrome`, 'about:blank',
    ], { stdio: 'ignore' });
    let debugPort;
    for (let i = 0; i < 100; i++) {
        try { debugPort = readFileSync(`${temp}/chrome/DevToolsActivePort`, 'utf8').split('\n')[0]; break; }
        catch { await delay(100); }
    }
    assert.ok(debugPort, 'Chrome must start with remote debugging enabled');
    const targets = await (await fetch(`http://127.0.0.1:${debugPort}/json`)).json();
    ws = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
    await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
    let sequence = 0;
    const pending = new Map();
    ws.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (!message.id) return;
        const promise = pending.get(message.id);
        pending.delete(message.id);
        message.error ? promise.reject(message.error) : promise.resolve(message.result);
    });
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        pending.set(++sequence, { resolve, reject });
        ws.send(JSON.stringify({ id: sequence, method, params }));
    });
    const evaluate = async (fn, ...args) => {
        const response = await send('Runtime.evaluate', {
            expression: `(${fn.toString()})(...${JSON.stringify(args)})`, returnByValue: true, awaitPromise: true,
        });
        assert.ok(!response.exceptionDetails, JSON.stringify(response.exceptionDetails));
        return response.result.value;
    };
    const waitFor = async (fn, ...args) => {
        for (let i = 0; i < 200; i++) {
            if (await evaluate(fn, ...args)) return;
            await delay(100);
        }
        const page = await evaluate(() => ({ url: location.href, body: document.body.innerText.slice(-2500),
            components: [...document.querySelectorAll('[wire\\:id]')].map(el => ({ id: el.getAttribute('wire:id'), ready: !!el.__livewire })) }));
        throw new Error(`Browser condition timed out: ${fn}\n${JSON.stringify(page)}`);
    };
    await send('Page.enable');
    await send('Page.setBypassCSP', { enabled: true });
    await send('Runtime.enable');
    await send('Network.enable');
    await send('Network.setBypassServiceWorker', { bypass: true });
    await send('Network.setBlockedURLs', { urls: ['https://*', 'http://fonts.*', 'http://*.gstatic.com'] });
    await send('Page.navigate', { url: `${base}/login` });
    await waitFor(() => !!document.querySelector('#email')?.closest('[wire\\:id]')?.__livewire);
    await evaluate(async login => {
        const wire = document.querySelector('#email').closest('[wire\\:id]').__livewire.$wire;
        wire.$set('form.email', login, false);
        wire.$set('form.password', 'password', false);
        await wire.$call('login');
    }, fixtures.login);
    await waitFor(() => location.pathname === '/dashboard' && !!document.querySelector('main'));
    await waitFor(async () => {
        const response = await fetch('/dashboard', { cache: 'no-store' });
        return response.status === 200 && !response.redirected;
    });
    for (const path of ['/products', '/inventory-summary']) {
        const outcome = await evaluate(async path => {
            const response = await fetch(path, { cache: 'no-store' });
            return { status: response.status, redirected: response.redirected };
        }, path);
        assert.deepEqual(outcome, { status: 200, redirected: false }, path);
    }




    const posWire = () => evaluate(() => !!document.querySelector('[data-testid="open-pos-quote"]')?.closest('[wire\\:id]')?.__livewire);
    const onPos = async url => {
        const previousNavigation = await evaluate(() => performance.timeOrigin);
        await send('Page.navigate', { url: `${base}${url}` });
        await waitFor(previous => performance.timeOrigin !== previous && document.readyState === 'complete'
            && !!document.querySelector('[data-testid="open-pos-quote"]')?.closest('[wire\\:id]')?.__livewire, previousNavigation);
    };
    const click = (selector) => evaluate((selector) => {
        const button = document.querySelector(selector);
        if (!button || button.disabled) return false;
        button.scrollIntoView({block: 'center'});
        button.click();
        return true;
    }, selector);
    const visible = id => waitFor(id => {
        const modal = document.getElementById(id);
        return modal && modal.getBoundingClientRect().height > 0;
    }, id);
    const setFields = fields => evaluate(fields => {
        const wire = document.querySelector('[data-testid="open-pos-quote"]').closest('[wire\\:id]').__livewire.$wire;
        for (const [key, value] of Object.entries(fields)) wire.$set(key, value, false);
    }, fields);
    const viewport = async width => send('Emulation.setDeviceMetricsOverride', { width, height: width < 480 ? 900 : 1040, deviceScaleFactor: 1, mobile: false });
    const screenshot = async name => {
        await delay(350);
        const result = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        writeFileSync(resolve(output, name), Buffer.from(result.data, 'base64'));
    };
    if (process.env.ORDER_BROWSER === '1') {
        await send('Page.addScriptToEvaluateOnNewDocument', { source: 'window.print = () => { window.orderPrintRequested = true; };' });
        const open = async (path, selector) => {
            const previous = await evaluate(() => performance.timeOrigin);
            await send('Page.navigate', { url: `${base}${path}` });
            await waitFor((previous, selector) => performance.timeOrigin !== previous && document.readyState === 'complete'
                && !!document.querySelector(selector), previous, selector);
        };
        const sizes = [320, 375, 430, 768, 1024, 1280, 1920];
        const fits = () => evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
        const pdf = async filename => {
            const thermal = await evaluate(() =>
                window.hardexFitThermalPaper?.() ?? null
            );

            if (thermal) {
                console.log(`Paper: ${thermal.paper}mm x ${thermal.height}mm, paginated=${thermal.paginated}`);
            }

            const result = await send('Page.printToPDF', { printBackground: true, preferCSSPageSize: true });
            writeFileSync(resolve(output, filename), Buffer.from(result.data, 'base64'));

            if (thermal) {
                const info = execFileSync(
                    'pdfinfo',
                    [resolve(output, filename)],
                    { encoding: 'utf8' }
                );

                const size = info.match(
                    /Page size:\s+([\d.]+)\s+x\s+([\d.]+)\s+pts/
                );

                const pages = info.match(/Pages:\s+(\d+)/);

                assert.ok(size, `Missing PDF dimensions: ${filename}`);
                assert.ok(pages, `Missing page count: ${filename}`);

                const widthMm = Number(size[1]) * 25.4 / 72;
                const heightMm = Number(size[2]) * 25.4 / 72;

                assert.ok(
                    Math.abs(widthMm - Number(thermal.paper)) <= 1,
                    `Incorrect width: ${filename}: ${widthMm}mm`
                );

                assert.ok(
                    Math.abs(heightMm - thermal.height) <= 1,
                    `Incorrect height: ${filename}: expected ${thermal.height}mm, actual ${heightMm}mm`
                );

                if (!thermal.paginated) {
                    assert.equal(
                        Number(pages[1]),
                        1,
                        `Unexpected pagination: ${filename}`
                    );
                }

                console.log(
                    `PDF verified: ${widthMm.toFixed(1)}mm x ${heightMm.toFixed(1)}mm, ${pages[1]} page(s)`
                );
            }
        };

        await viewport(1280);
        await onPos('/pos');
        assert.ok(await click(`[wire\\:click="addProduct(${fixtures.product}, ${fixtures.location})"]`));
        await waitFor(() => !document.querySelector('[data-testid="pos-print-order"]').disabled);
        await setFields({ customer_id: String(fixtures.customer) });
        for (const width of sizes) {
            await viewport(width);
            await delay(350);
            assert.ok(await fits(), `POS overflow at ${width}`);
        }
        await viewport(1280);
        await evaluate(() => document.querySelector('[data-testid="pos-print-order"]').scrollIntoView({ block: 'center' }));
        await screenshot('pos-order-actions.png');
        assert.ok(await click('[data-testid="pos-print-order"]'));

        await waitFor(() => {
            const button = document.querySelector('form[wire\\:submit="printOrder"] button[type="submit"]');
            return button && !button.disabled
                && button.getBoundingClientRect().height > 0;
        });

        await screenshot('order-preview-before-save.png');

        assert.ok(await click('form[wire\\:submit="printOrder"] button[type="submit"]'));

        await waitFor(() => /\/sales-orders\/\d+\/print/.test(location.pathname) && window.orderPrintRequested);
        const printPath = await evaluate(() => location.pathname);
        const order = printPath.split('/')[2];
        await waitFor(() => document.querySelector('.barcode')?.getBoundingClientRect().width > 100);
        await screenshot('printed-order-58.png');
        for (const paper of ['58', '80', 'a4']) {
            await open(`${printPath}?paper=${paper}`, `[data-paper="${paper}"]`);
            assert.ok(await fits(), `printed order overflow on ${paper}`);
            await pdf(`order-${paper}.pdf`);
        }

        await open('/sales-orders', 'table');
        await waitFor(() => document.querySelector('table')?.innerText.includes('ORD-'));
        for (const width of sizes) {
            await viewport(width);
            await delay(350);
            assert.ok(await fits(), `Sales Orders overflow at ${width}`);
            console.log(`POS and Orders at ${width}px`);
        }
        await viewport(1280);
        await screenshot('sales-orders.png');

        await onPos(`/pos?order=${order}`);

        // An unchanged order must restore without requiring price review.
        await waitFor(order => {
            const wire = document.querySelector('[data-testid="pos-print-order"]')
                ?.closest('[wire\\:id]')?.__livewire?.$wire;

            return wire
                && Number(wire.$get('source_order_id')) === Number(order)
                && wire.$get('cart').length === 1
                && !!wire.$get('reviewed_order_token');
        }, order);

        assert.ok(await evaluate(() => {
            const modal = document.querySelector('#order-review-title');
            return !modal || modal.getBoundingClientRect().height === 0;
        }), 'Unchanged order must not require price review');

        const restored = await evaluate(() => {
            const wire = document.querySelector('[data-testid="pos-print-order"]')
                .closest('[wire\\:id]').__livewire.$wire;

            const line = wire.$get('cart')[0];

            return {
                product: Number(line.product_id),
                quantity: Number(line.quantity),
                price: Number(line.unit_price)
            };
        });

        assert.deepEqual(restored, {
            product: Number(fixtures.product),
            quantity: 1,
            price: 25000
        });

        console.log('PASS: Unchanged order restored without review.');
        await screenshot('unchanged-order-restored.png');

        await waitFor(() => document.querySelector('[wire\\:click="addCreditBalance"]')?.getBoundingClientRect().height > 0);
        await evaluate(async () => {
            const wire = document.querySelector('[data-testid="pos-print-order"]').closest('[wire\\:id]').__livewire.$wire;
            await wire.$set('payments.0.amount', '10000');
            await wire.$call('addCreditBalance');
        });
        await waitFor(() => document.body.innerText.includes('15,000'));
        assert.equal(await evaluate(() => document.querySelector('[wire\\:model\\.live\\.debounce\\.250ms="payments.0.amount"]').value), '10000');
        assert.ok(await click('[wire\\:click="completeSale"]'));
        await waitFor(() => document.querySelector('main').innerText.includes('completed successfully. Ready for the next sale.'));
        await open(`/sales-orders/${order}`, 'main');
        await waitFor(() => [...document.querySelectorAll('main a')].some(link => /\/sales\/\d+\/receipt$/.test(link.pathname)));
        const receipt = await evaluate(() => [...document.querySelectorAll('main a')].find(link => /\/sales\/\d+\/receipt$/.test(link.pathname)).pathname);
        for (const paper of ['58', '80', 'a4']) {
            await open(`${receipt}?paper=${paper}`, `[data-paper-size="${paper}"]`);
            assert.ok(await evaluate(() => document.querySelector('#customer-receipt').innerText.includes('Partially Paid')));
            await pdf(`partial-receipt-${paper}.pdf`);

            if (process.env.RECEIPT_STRESS === '1') {
                const original = await evaluate(() =>
                    document.querySelector('#customer-receipt').innerHTML
                );

                for (const count of [1, 5, 10, 30, 50, 100]) {
                    for (const language of ['en', 'sw']) {
                        for (const theme of ['light', 'dark']) {

                            await evaluate((original, count, language, theme) => {
                                const receipt = document.querySelector('#customer-receipt');
                                receipt.innerHTML = original;

                                document.documentElement.classList.toggle('dark', theme === 'dark');

                                const body = receipt.querySelector('.receipt-body');
                                const template = body.querySelector('.receipt-item').cloneNode(true);

                                body.replaceChildren();

                                for (let i = 1; i <= count; i++) {
                                    const item = template.cloneNode(true);
                                    const id = String(i).padStart(3, '0');

                                    item.querySelector('.receipt-item-name').textContent =
                                        language === 'sw'
                                        ? `ITEM${id} Bomba la maji lenye ubora wa hali ya juu kwa matumizi ya ujenzi na viwandani END${id}`
                                        : `ITEM${id} Heavy Duty Galvanized Industrial Water Pipe With Extra Long Product Description END${id}`;

                                    item.querySelector('.receipt-item-pricing').textContent =
                                        '123.456 PCS x 123,456,789';

                                    item.querySelector('.receipt-item-total').textContent =
                                        '15,241,481,342';

                                    const location = item.querySelector('.receipt-item-location');

                                    if (location) {
                                        location.textContent =
                                            'Main Warehouse Long Location Name';
                                    }

                                    body.appendChild(item);
                                }

                                let footer = receipt.querySelector('.receipt-footer');

                                if (!footer) {
                                    footer = document.createElement('div');
                                    footer.className = 'receipt-footer';
                                    receipt.appendChild(footer);
                                }

                                footer.textContent =
                                    'RECEIPTEND Thank you for shopping. Asante kwa kununua bidhaa zetu.';

                            }, original, count, language, theme);

                            await send('Emulation.setEmulatedMedia', {
                                media: 'print'
                            });

                            const overflow = await evaluate(() => {
                                const receipt = document.querySelector('#customer-receipt');
                                const bounds = receipt.getBoundingClientRect();

                                return [...receipt.querySelectorAll('p, span')]
                                    .filter(element => {
                                        const range = document.createRange();
                                        range.selectNodeContents(element);

                                        return [...range.getClientRects()].some(rect =>
                                            rect.right > bounds.right + 1 ||
                                            rect.left < bounds.left - 1
                                        );
                                    })
                                    .map(element => element.textContent)
                                    .slice(0, 10);
                            });

                            assert.deepEqual(
                                overflow,
                                [],
                                `Receipt clipping: ${paper}/${count}/${language}/${theme}`
                            );

                            const filename =
                                `stress-${paper}-${count}-${language}-${theme}.pdf`;

                            await pdf(filename);

                            const extracted = execFileSync(
                                'pdftotext',
                                [resolve(output, filename), '-'],
                                { encoding: 'utf8' }
                            );

                            const compact = extracted.replace(/\s+/g, '');

                            for (let i = 1; i <= count; i++) {
                                const id = String(i).padStart(3, '0');

                                assert.ok(compact.includes(`ITEM${id}`), filename);
                                assert.ok(compact.includes(`END${id}`), filename);
                            }

                            assert.ok(compact.includes('RECEIPTEND'), filename);

                            const description = language === 'sw'
                                ? 'Bomba la maji lenye ubora wa hali ya juu kwa matumizi ya ujenzi na viwandani'
                                : 'Heavy Duty Galvanized Industrial Water Pipe With Extra Long Product Description';

                            const expected = description.replace(/\s+/g, '');

                            assert.equal(
                                compact.split(expected).length - 1,
                                count,
                                `Missing product text: ${filename}`
                            );

                            console.log(`PASS: ${paper}mm / ${count} items / ${language} / ${theme}`);
                        }
                    }
                }

                await evaluate(original => {
                    document.querySelector('#customer-receipt').innerHTML = original;
                    document.documentElement.classList.remove('dark');
                }, original);

                await send('Emulation.setEmulatedMedia', {
                    media: ''
                });
            }
            if (paper === '80') await screenshot('partial-payment-receipt.png');
        }

        await open(receipt.replace('/receipt', '/payments'), 'form[wire\\:submit="receivePayment"]');
        await waitFor(() => !!document.querySelector('form[wire\\:submit="receivePayment"]')?.closest('[wire\\:id]')?.__livewire);
        await evaluate(async () => {
            const form = document.querySelector('form[wire\\:submit="receivePayment"]');
            const wire = form.closest('[wire\\:id]').__livewire.$wire;
            wire.$set('amount', '5000', false);
            await wire.$call('receivePayment');
        });
        await waitFor(() => document.querySelector('main').innerText.includes('15,000') && document.querySelector('main').innerText.includes('10,000'));
        await screenshot('customer-debt-repayment.png');
        const repaymentReceipt = await evaluate(() => [...document.querySelectorAll('main a')].find(link => /\/customer-payments\/\d+\/receipt$/.test(link.pathname))?.pathname);
        assert.ok(repaymentReceipt);
        await open(repaymentReceipt, 'main');
        assert.ok(await evaluate(() => document.querySelector('main').innerText.includes('5,000')));
        await pdf('repayment-receipt.pdf');
        await open(receipt.replace('/receipt', '/payments'), 'main');

        await evaluate(async () => {
            const token = document.querySelector('meta[name="csrf-token"]').content;
            await fetch('/staff/language/sw', { method: 'POST', headers: { 'X-CSRF-TOKEN': token } });
            window.hardexTheme.set('dark');
        });
        await viewport(375);
        await open('/sales-orders', 'table');
        await waitFor(() => document.documentElement.classList.contains('dark') && document.querySelector('main').innerText.includes('Oda za Mauzo'));
        await screenshot('sales-orders-sw-dark-375.png');
        console.log(`Order, receipt, partial payment and repayment browser evidence: ${output}`);
    } else if (process.env.SMS_BROWSER === '1') {
        const open = async (path, selector) => {
            const previous = await evaluate(() => performance.timeOrigin);
            await send('Page.navigate', { url: `${base}${path}` });
            await waitFor((previous, selector) => performance.timeOrigin !== previous && document.readyState === 'complete'
                && !!document.querySelector(selector)?.closest('[wire\\:id]')?.__livewire, previous, selector);
        };
        const sizes = [320, 375, 430, 768, 1024, 1280, 1920];
        const fits = () => evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
        await open('/settings/sms', '#sms-api-token');
        await evaluate(() => window.hardexTheme.set('light'));
        for (const width of sizes) {
            await viewport(width);
            assert.ok(await fits(), `SMS settings overflow at ${width}`);
        }
        const beforeSave = await evaluate(() => performance.timeOrigin);
        await evaluate(() => {
            const token = document.querySelector('#sms-api-token');
            token.value = 'browser-fake-sms-token';
            token.form.querySelector('input[type="checkbox"]').checked = true;
            token.form.requestSubmit();
        });
        await waitFor(previous => performance.timeOrigin !== previous
            && document.querySelector('[data-testid="sms-token-state"]')?.innerText === 'Token configured'
            && document.querySelector('input[name="enabled"][type="checkbox"]')?.checked
            && !!document.querySelector('form[wire\\:submit="sendTest"]')?.closest('[wire\\:id]')?.__livewire, beforeSave);
        assert.ok(await evaluate(() => !document.documentElement.outerHTML.includes('browser-fake-sms-token')));
        await viewport(1280);
        await screenshot('sms-settings-en-1280.png');
        await evaluate(async () => {
            const wire = document.querySelector('form[wire\\:submit="sendTest"]').closest('[wire\\:id]').__livewire.$wire;
            wire.$set('sms_phone', '0764123456', false);
            await wire.$call('sendTest');
        });
        await waitFor(() => document.body.innerText.includes('Queued'));
        execFileSync(php, ['-d', 'memory_limit=128M', 'tests/Browser/fixtures/pos-quotation.php', 'deliver-sms'], { cwd: root, env, stdio: 'pipe' });
        await waitFor(() => document.body.innerText.includes('Accepted by gateway'));
        await open('/settings/sms/logs', '[data-testid="sms-log-table"]');
        await waitFor(() => document.body.innerText.includes('+255764123456') && document.body.innerText.includes('Accepted by gateway'));
        for (const width of sizes) {
            await viewport(width);
            assert.ok(await fits(), `SMS logs overflow at ${width}`);
        }
        await viewport(1280);
        await screenshot('sms-logs-en-1280.png');
        assert.ok(await click('[wire\\:click^="viewDetails("]'));
        await visible('sms-details-title');
        assert.ok(await evaluate(() => document.querySelector('[aria-labelledby="sms-details-title"]').innerText.includes('Kadolab') === false));

        await onPos('/pos');
        assert.ok(await click(`[wire\\:click="addProduct(${fixtures.product}, ${fixtures.location})"]`));
        await waitFor(() => !document.querySelector('[data-testid="pos-sms-action"]').disabled);
        await setFields({ customer_id: String(fixtures.customer) });
        assert.ok(await click('[data-testid="pos-sms-action"]'));
        await visible('quotation-sms-title');
        await waitFor(() => document.querySelector('[data-testid="quotation-sms-preview"]')?.innerText.includes('TAARIFA YA BEI'));
        for (const width of sizes) {
            await viewport(width);
            await delay(350);
            const excess = await evaluate(() => {
                if (document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1) return [];
                return [...document.querySelectorAll('main *')].filter(el =>
                    el.getBoundingClientRect().right > innerWidth + 1 && el.getBoundingClientRect().width > 0)
                    .slice(0, 15).map(el => [el.tagName, el.className?.baseVal ?? el.className, el.getBoundingClientRect().right]);
            });
            assert.ok(await fits(), `POS SMS overflow at ${width}: ${JSON.stringify(excess)}`);
            assert.ok(await evaluate(() => {
                const modal = document.querySelector('[data-testid="quotation-sms-modal"]');
                const rect = modal.getBoundingClientRect();
                const preview = document.querySelector('[data-testid="quotation-sms-preview"]');
                return rect.left >= 0 && rect.right <= innerWidth + 1 && preview.scrollWidth <= preview.clientWidth + 1;
            }), `SMS modal overflow at ${width}`);
            console.log(`SMS settings, logs and POS modal at ${width}px`);
        }
        assert.equal(await evaluate(() => document.querySelector('[data-testid="quotation-sms-modal"] input').value), '0764123456');
        await screenshot('pos-sms-en-1920.png');
        await evaluate(async () => {
            const wire = document.querySelector('[data-testid="pos-sms-action"]').closest('[wire\\:id]').__livewire.$wire;
            await wire.$set('sms_mode', 'summary');
            await wire.$call('sendQuotationSms');
        });
        await waitFor(() => document.body.innerText.includes('SMS queued.'));
        assert.equal(await evaluate(() => document.querySelector('[data-testid="pos-sms-action"]').closest('[wire\\:id]').__livewire.$wire.$get('cart').length), 1);
        const history = await evaluate(() => [...document.querySelectorAll('a')].find(el => el.innerText.trim() === 'View details' && /\/quotations\/\d+$/.test(el.href))?.pathname);
        assert.ok(history);
        execFileSync(php, ['-d', 'memory_limit=128M', 'tests/Browser/fixtures/pos-quotation.php', 'deliver-sms'], { cwd: root, env, stdio: 'pipe' });
        await open(history, '[wire\\:click="openQuotationSms"]');
        assert.ok(await evaluate(() => document.body.innerText.includes('Accepted by gateway')));

        await evaluate(async () => {
            const token = document.querySelector('meta[name="csrf-token"]').content;
            await fetch('/staff/language/sw', { method: 'POST', headers: { 'X-CSRF-TOKEN': token } });
            window.hardexTheme.set('dark');
        });
        await viewport(375);
        await open('/settings/sms', '#sms-api-token');
        await waitFor(() => document.documentElement.classList.contains('dark') && document.body.innerText.includes('Mipangilio ya SMS'));
        await screenshot('sms-settings-sw-dark-375.png');
        await open('/settings/sms/logs', '[data-testid="sms-log-table"]');
        await waitFor(() => document.body.innerText.includes('Historia ya SMS'));
        await screenshot('sms-logs-sw-dark-375.png');
        await onPos('/pos');
        if (await evaluate(() => document.querySelector('[data-testid="pos-sms-action"]').disabled)) {
            assert.ok(await click(`[wire\\:click="addProduct(${fixtures.product}, ${fixtures.location})"]`));
        }
        await waitFor(() => !document.querySelector('[data-testid="pos-sms-action"]').disabled);
        assert.ok(await click('[data-testid="pos-sms-action"]'));
        await visible('quotation-sms-title');
        await waitFor(() => document.querySelector('#quotation-sms-title').innerText.includes('Tuma SMS'));
        await screenshot('pos-sms-sw-dark-375.png');
        console.log(`SMS test and quotation acceptance with fake provider, history, responsive views, English and Swahili. Evidence: ${output}`);
    } else {
    if (process.env.QUOTE_BROWSER_GALLERY === '1') {
        const gallery = '/settings/document-templates/quotations';
        const openGallery = async () => {
            const previous = await evaluate(() => performance.timeOrigin);
            await send('Page.navigate', { url: `${base}${gallery}` });
            await waitFor(previous => performance.timeOrigin !== previous
                && document.querySelector('[data-template="classic"]')?.closest('[wire\\:id]')?.__livewire, previous);
        };
        const chooseLocale = locale => evaluate(async locale => {
            const token = document.querySelector('meta[name="csrf-token"]').content;
            await fetch(`/staff/language/${locale}`, { method: 'POST', headers: { 'X-CSRF-TOKEN': token } });
        }, locale);
        const loadCard = key => waitFor(key => {
            const frame = document.querySelector(`[data-template="${key}"] iframe`);
            frame?.scrollIntoView({ block: 'center' });
            const image = frame?.contentDocument?.querySelector('img.logo');
            return !!image?.complete && image.naturalWidth > 0 && frame.contentDocument.body.innerText.includes('Hardex POS');
        }, key);

        await viewport(1280);
        await openGallery();
        await evaluate(() => window.hardexTheme.set('light'));
        assert.equal(await evaluate(() => document.querySelectorAll('[data-template]').length), 12);
        for (const key of ['classic', 'modern_blue', 'corporate']) await loadCard(key);
        assert.ok(await click('[data-template="modern_blue"] button'));
        await waitFor(() => document.querySelector('[data-template="modern_blue"]').innerText.includes('Current default'));
        await openGallery();
        await waitFor(() => document.querySelector('[data-template="modern_blue"]').innerText.includes('Current default'));

        for (const width of [320, 375, 430, 768, 1024, 1280, 1920]) {
            await viewport(width);
            await loadCard('classic');
            assert.ok(await evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
            await evaluate(() => scrollTo(0, 0));
            if (width === 1280 || width === 375) await screenshot(`templates-en-${width}.png`);
            console.log(`Quotation templates responsive check at ${width}px`);
        }

        await chooseLocale('sw');
        await openGallery();
        await waitFor(() => document.querySelector('[data-template="modern_blue"]').innerText.includes('Samawati ya Kisasa'));
        await evaluate(() => window.hardexTheme.set('dark'));
        await waitFor(() => document.documentElement.classList.contains('dark'));
        await loadCard('modern_blue');
        await evaluate(() => scrollTo(0, 0));
        await screenshot('templates-sw-dark.png');
        const preview = await evaluate(() => document.querySelector('[data-template="modern_blue"] a').href);
        await send('Page.navigate', { url: preview });
        await waitFor(() => document.body.innerText.includes('Taarifa ya gharama za bidhaa') && document.querySelector('img.logo')?.naturalWidth > 0);
        assert.equal(await evaluate(async () => {
            const link = [...document.querySelectorAll('.preview-toolbar a')].find(a => a.href.includes('download=1'));
            const response = await fetch(link.href);
            return response.headers.get('content-type');
        }), 'application/pdf');

        await chooseLocale('en');
        await send('Page.navigate', { url: `${base}/pos` });
        await waitFor(() => document.body.innerText.includes('Send Quote via WhatsApp'));
    }

    let quoteId;
    for (const width of [320, 375, 768, 1024, 1280, 1920]) {
        await viewport(width);
        await onPos('/pos');
        assert.ok(await posWire());
        assert.equal(await evaluate(() => document.querySelector('[data-testid="open-pos-quote"]').disabled), true);
        assert.ok(await click(`[wire\\:click="addProduct(${fixtures.product}, ${fixtures.location})"]`));
        await waitFor(() => !document.querySelector('[data-testid="open-pos-quote"]').disabled);
        if (fixtures.warehouse) {
            assert.ok(await click(`[wire\\:click="addProduct(${fixtures.warehouse_product}, ${fixtures.warehouse})"]`));
            await waitFor(() => document.body.innerText.includes('38,000'));
        }
        await setFields({ customer_id: String(fixtures.customer) });
        assert.ok(await click('[data-testid="open-pos-quote"]'));
        await visible('pos-quote-title');
        if (fixtures.warehouse) {
            assert.ok(await evaluate(() => document.querySelector('[aria-labelledby="pos-quote-title"]').innerText.includes('38,000')));
        }
        assert.equal(await evaluate(() => document.getElementById('quote_name').value), 'Amina Mbele');
        assert.equal(await evaluate(() => document.getElementById('quote_phone').value), '0764123456');
        assert.equal(await evaluate(() => document.querySelector('[wire\\:model="quote_format"]').value), 'both');
        const layout = await evaluate(() => ({
            width: document.documentElement.clientWidth,
            page: document.documentElement.scrollWidth,
            modal: document.querySelector('[aria-labelledby="pos-quote-title"]').scrollWidth,
            panel: document.querySelector('[aria-labelledby="pos-quote-title"]').clientWidth,
        }));
        assert.ok(layout.page <= layout.width + 1 && layout.modal <= layout.panel + 1, JSON.stringify(layout));
        if (width === 375) await screenshot('pos-quotation-mobile.png');
        if (width === 1280) await screenshot('pos-quotation-modal.png');
        if (width === 1920) {
            await setFields({ quote_phone: '+44 7700 900123' });
            assert.ok(await click('[wire\\:click="storeQuote"]'));
            await waitFor(() => document.querySelector('[role="status"] a[href*="/quotations/"]')?.href);
            quoteId = await evaluate(() => document.querySelector('[role="status"] a[href*="/quotations/"]').href.split('/').at(-1));
            assert.equal(await evaluate(() => document.querySelector('[data-testid="open-pos-quote"]').disabled), false);
        } else {
            await evaluate(() => document.querySelector('[aria-labelledby="pos-quote-title"] button[x-on\\:click]').click());
            await waitFor(() => document.getElementById('pos-quote-title').getBoundingClientRect().height === 0);
        }
        console.log(`POS quotation responsive check: ${width}px`);
    }

    await send('Page.navigate', { url: `${base}/quotations` });
    await waitFor(id => !!document.querySelector(`main a[href$="/quotations/${id}"]`), quoteId);
    await screenshot('quotation-history.png');
    await viewport(320);
    const historyFits = await evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
    assert.ok(historyFits);
    await viewport(1920);
    await send('Page.navigate', { url: `${base}/quotations/${quoteId}` });
    await waitFor(() => {
        const button = document.querySelector('[wire\\:click="openPosDelivery"]');
        return !!button?.closest('[wire\\:id]')?.__livewire && document.body.innerText.includes('Amina Mbele');
    });
    assert.ok(await click('[wire\\:click="openPosDelivery"]'));
    await visible('quotation-send-title');
    assert.ok(await click('[wire\\:click="sendPos"]'));
    await waitFor(() => document.body.innerText.includes('WhatsApp status · Queued'));
    const deliver = mode => execFileSync(php, ['-d', 'memory_limit=128M', 'tests/Browser/fixtures/pos-quotation.php', 'deliver', mode],
        { cwd: root, env, stdio: 'pipe' });
    deliver('reject');
    deliver('reject');
    await waitFor(() => document.body.innerText.includes('WhatsApp failed or could not confirm acceptance.'));
    assert.ok(await click('[wire\\:click="openPosDelivery"]'));
    await visible('quotation-send-title');
    assert.ok(await click('[wire\\:click="sendPos(true)"]'));
    await waitFor(() => document.body.innerText.includes('WhatsApp status · Queued'));
    deliver('accept');
    await delay(1200);
    deliver('accept');
    await waitFor(() => document.body.innerText.includes('Accepted by WhatsApp provider'));


    const pdf = await evaluate(async id => {
        const response = await fetch(`/quotations/${id}/pdf`);
        return { status: response.status, data: await new Promise((resolve, reject) => {
            const reader = new FileReader();
            response.blob().then(blob => reader.readAsDataURL(blob), reject);
            reader.onload = () => resolve(reader.result.split(',')[1]);
        }) };
    }, quoteId);
    assert.equal(pdf.status, 200);
    writeFileSync(resolve(output, 'quotation.pdf'), Buffer.from(pdf.data, 'base64'));
    execFileSync('pdftoppm', ['-singlefile', '-scale-to', '1200', '-png', resolve(output, 'quotation.pdf'), resolve(output, 'quotation-pdf')]);
    await send('Page.navigate', { url: `${base}/quotations/${quoteId}/preview` });
    await waitFor(() => document.body.innerText.includes('This is a price quotation, not a payment receipt.'));
    assert.ok(await evaluate(() => !!document.querySelector('button[onclick="window.print()"]')));

    await onPos(`/pos?quotation=${quoteId}`);
    await visible('replace-pos-title');
    assert.ok(await click('[wire\\:click="loadQuotation"]'));
    await visible('quotation-price-title');
    assert.ok(await click('[wire\\:click="acceptQuotationReview"]'));
    await waitFor(() => document.body.innerText.includes('Current prices reviewed.'));
    if (fixtures.warehouse) {
        const locations = await evaluate(() => document.querySelector('[data-testid="open-pos-quote"]')
            .closest('[wire\\:id]').__livewire.$wire.$get('cart').map(row => row.stock_location_id));
        assert.deepEqual(locations, [fixtures.location, fixtures.warehouse]);
    }

    await evaluate(async () => {
        const token = document.querySelector('meta[name="csrf-token"]').content;
        await fetch('/staff/language/sw', { method: 'POST', headers: { 'X-CSRF-TOKEN': token } });
        window.hardexTheme.set('dark');
    });
    await viewport(768);
    await onPos('/pos');
    await waitFor(() => document.documentElement.classList.contains('dark') && document.body.innerText.includes('Tuma Makadirio kwa WhatsApp'));
    assert.ok(await click(`[wire\\:click="addProduct(${fixtures.product}, ${fixtures.location})"]`));
    await waitFor(() => !document.querySelector('[data-testid="open-pos-quote"]').disabled);
    assert.ok(await click('[data-testid="open-pos-quote"]'));
    await visible('pos-quote-title');
    assert.ok(await evaluate(() => document.body.innerText.includes('Andaa makadirio ya bei')));
    await screenshot('pos-quotation-swahili-dark.png');
    if (!fixtures.warehouse) {
        await send('Page.navigate', { url: `${base}/customer/login` });
        await waitFor(() => !!document.querySelector('#phone')?.closest('[wire\\:id]')?.__livewire);
        await evaluate(async () => {
            const wire = document.querySelector('#phone').closest('[wire\\:id]').__livewire.$wire;
            wire.$set('phone', '0764123456', false);
            wire.$set('password', 'browser-quote-test-password', false);
            await wire.$call('login');
        });
        await waitFor(() => location.pathname === '/customer/dashboard' && document.querySelector('main')?.innerText.includes('Amina Mbele'));
        await send('Page.navigate', { url: `${base}/customer/quotations` });
        await waitFor(() => location.pathname === '/customer/quotations' && !!document.querySelector('main'));
        assert.ok(await evaluate(() => !document.querySelector('main').innerText.includes('QT-')));
        const customerPdf = await evaluate(async id => (await fetch(`/customer/quotations/${id}/pdf`)).status, quoteId);
        assert.equal(customerPdf, 404);
    }
    console.log(`Quotation history, PDF, queue, conversion review, English and Swahili browser checks. Evidence: ${output}`);
    }

} catch (error) {
    console.error(error, serverLog);
    process.exitCode = 1;
} finally {
    ws?.close();
    chrome?.kill();
    server?.kill();
}
