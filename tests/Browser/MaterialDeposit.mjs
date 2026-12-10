// Run against a prepared local synthetic POS and Cashbook fixture.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';

const base = new URL(process.argv[2]);
assert.ok(['127.0.0.1', 'localhost'].includes(base.hostname) && base.protocol === 'http:', 'A local test server is required');
assert.ok(process.env.APP_ENV === 'testing' && process.env.TEST_SAFE_DB_DATABASE?.endsWith('_test'),
    'An explicitly scoped synthetic test environment is required');
const fixture = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
const temp = mkdtempSync(`${tmpdir()}/hardex-material-browser-`);
let chrome, ws;

try {
    chrome = spawn(process.env.CHROME_BIN || 'google-chrome', ['--headless', '--no-sandbox', '--disable-gpu',
        '--remote-debugging-port=0', `--user-data-dir=${temp}`, 'about:blank'], { stdio: 'ignore' });

    let port;
    for (let i = 0; i < 100; i++) {
        try { port = readFileSync(`${temp}/DevToolsActivePort`, 'utf8').split('\n')[0]; break; }
        catch { await wait(100); }
    }
    assert.ok(port, 'Chrome did not start');
    const tabs = await (await fetch(`http://127.0.0.1:${port}/json`)).json();
    ws = new WebSocket(tabs.find(tab => tab.type === 'page').webSocketDebuggerUrl);
    await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
    let sequence = 0;
    const pending = new Map();
    ws.addEventListener('message', event => {
        const result = JSON.parse(event.data);
        if (!result.id) return;
        const promise = pending.get(result.id);
        pending.delete(result.id);
        result.error ? promise.reject(result.error) : promise.resolve(result.result);
    });
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        pending.set(++sequence, { resolve, reject });
        ws.send(JSON.stringify({ id: sequence, method, params }));
    });
    const evaluate = async (fn, ...args) => {
        const result = await send('Runtime.evaluate', {
            expression: `(${fn.toString()})(...${JSON.stringify(args)})`, awaitPromise: true, returnByValue: true,
        });
        assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
        return result.result.value;
    };
    const until = async (fn, ...args) => {
        for (let i = 0; i < 240; i++) {
            if (await evaluate(fn, ...args)) return;
            await wait(125);
        }
        throw new Error(JSON.stringify(await evaluate(() => ({ url: location.href, page: document.body.innerText.slice(-1500) }))));
    };
    const navigate = path => send('Page.navigate', { url: new URL(path, base).href });
    await send('Page.enable');
    // The test server uses loopback HTTP. Production's CSP upgrades requests to HTTPS.
    await send('Page.setBypassCSP', { enabled: true });
    await send('Runtime.enable');
    await navigate('/login');
    await until(() => !!document.querySelector('#email')?.closest('[wire\\:id]')?.__livewire);
    await evaluate(async () => {
        const wire = document.querySelector('#email').closest('[wire\\:id]').__livewire.$wire;
        wire.$set('form.email', 'admin@buildmart.test', false);
        wire.$set('form.password', 'password', false);
        await wire.$call('login');
    });
    await until(() => location.pathname === '/dashboard');
    await navigate('/pos');
    await until(() => !!document.querySelector('form[action$="/staff/language/en"]'));

    const selectors = {
        action: 'button[wire\\:click="openMaterialDeposit"]',
        form: 'form[wire\\:submit="recordMaterialDeposit"]',
        search: '[wire\\:model\\.live\\.debounce\\.300ms="material_deposit_search"]',
        account: 'select[wire\\:model\\.live="material_deposit_account_id"]',
        amount: 'input[wire\\:model="material_deposit_amount"]',
        method: 'select[wire\\:model="material_deposit_method"]',
        notes: 'textarea[wire\\:model="material_deposit_notes"]',
        reportMethod: 'select[wire\\:model\\.live="payment_method"]',
    };
    const setInput = (selector, value, event) => evaluate((query, input, name) => {
        const element = document.querySelector(query);
        element.value = input;
        element.dispatchEvent(new Event(name, { bubbles: true }));
    }, selector, value, event);
    const switchLocale = async locale => {
        await evaluate(lang => {
            const form = document.querySelector(`form[action$="/staff/language/${lang}"]`);
            document.documentElement.dataset.localeSubmitting = 'true';
            form.querySelector('button[type="submit"]').click();
        }, locale);
        await until(lang => !document.documentElement.dataset.localeSubmitting &&
            document.documentElement.lang.startsWith(lang) && !!document.querySelector('form[action$="/staff/language/en"]'), locale);
    };

    for (const scenario of [
        { width: 1440, height: 900, locale: 'en', theme: 'light', action: 'Material Deposit', confirm: 'Confirm deposit', amount: '500000', notes: 'Browser desktop deposit', balance: '500,000' },
        { width: 390, height: 844, locale: 'sw', theme: 'dark', action: 'Amana ya Vifaa', confirm: 'Thibitisha amana', amount: '1250', notes: 'Browser mobile deposit', balance: '501,250' },
    ]) {
        await send('Emulation.setDeviceMetricsOverride', {
            width: scenario.width, height: scenario.height, deviceScaleFactor: 1, mobile: scenario.width < 500,
        });
        await switchLocale(scenario.locale);
        await navigate('/pos');
        await until((action, label) => document.querySelector(action)?.innerText.includes(label), selectors.action, scenario.action);
        await evaluate(theme => window.hardexTheme.set(theme), scenario.theme);
        await until(theme => document.documentElement.classList.contains('dark') === (theme === 'dark'), scenario.theme);
        const cartBefore = await evaluate(async (selector, product, location) => {
            const wire = document.querySelector(selector).closest('[wire\\:id]').__livewire.$wire;
            if (wire.$get('cart').length === 0) {
                await wire.$call('addProduct', product, location);
            }
            return JSON.stringify(wire.$get('cart'));
        }, selectors.action, fixture.product, fixture.location);
        assert.equal(JSON.parse(cartBefore).length, 1);
        await evaluate(selector => document.querySelector(selector).click(), selectors.action);
        await until((query, confirm) => document.querySelector(query)?.getBoundingClientRect().width > 0 &&
            document.querySelector(query).innerText.includes(confirm), selectors.form, scenario.confirm);
        await setInput(selectors.search, fixture.name, 'input');
        await until((selector, account) => Array.from(document.querySelector(selector).options).some(option => option.value === String(account)), selectors.account, fixture.account);
        await setInput(selectors.account, String(fixture.account), 'change');
        await until(query => document.querySelector(query).querySelector('strong') !== null, selectors.form);
        await setInput(selectors.amount, scenario.amount, 'input');
        await setInput(selectors.method, `method:${fixture.method}`, 'change');
        await setInput(selectors.notes, scenario.notes, 'input');
        await evaluate(selector => document.querySelector(selector).querySelector('button[type="submit"]').click(), selectors.form);
        await until(balance => document.body.innerText.includes(balance) &&
            !!Array.from(document.querySelectorAll('a[href]')).find(a => a.href.includes('/customer-material-deposits/') && a.getBoundingClientRect().width > 0), scenario.balance);

        const cartAfter = await evaluate(selector => JSON.stringify(document.querySelector(selector).closest('[wire\\:id]').__livewire.$wire.$get('cart')), selectors.action);
        assert.equal(cartAfter, cartBefore);

        const receipt = await evaluate(() => Array.from(document.querySelectorAll('a[href]')).find(a => a.href.includes('/customer-material-deposits/') && a.getBoundingClientRect().width > 0).getAttribute('href'));
        await navigate(receipt);
        await until(note => document.body.innerText.includes(note) && /CMD-/.test(document.body.innerText), scenario.notes);
        await navigate(`/customer-material-accounts/${fixture.account}`);
        await until(note => document.body.innerText.includes(note), scenario.notes);
        await navigate('/reports/cashbook');
        await until(query => !!document.querySelector(query)?.closest('[wire\\:id]')?.__livewire, selectors.reportMethod);
        await evaluate(async (selector, branch, date) => {
            const wire = document.querySelector(selector).closest('[wire\\:id]').__livewire.$wire;
            wire.$set('branch_id', String(branch), false);
            wire.$set('date_from', date, false);
            wire.$set('date_to', date, false);
        }, selectors.reportMethod, fixture.branch, fixture.date);
        await setInput(selectors.reportMethod, `method:${fixture.method}`, 'change');
        await until((note, balance) => document.body.innerText.includes(note) &&
            document.querySelector('[data-cashbook-total="cash_in"]').innerText.includes(balance), scenario.notes, scenario.balance);

        const exports = await evaluate(async note => {
            const links = Array.from(document.querySelectorAll('a[href]'), a => a.href);
            const pdf = await fetch(links.find(url => url.includes('/exports/reports.cashbook/pdf?')));
            const excel = await fetch(links.find(url => url.includes('/exports/reports.cashbook/excel?')));
            return [pdf.status, (await pdf.text()).slice(0, 5), excel.status, (await excel.text()).includes(note)];
        }, scenario.notes);
        assert.deepEqual(exports, [200, '%PDF-', 200, true]);
        console.log(`PASS: ${scenario.width}px, ${scenario.locale}, ${scenario.theme}. Deposit, preserved cart, receipt, notes, Cashbook filters, PDF and Excel.`);
    }
} finally {
    ws?.close();
    chrome?.kill();
    await wait(500);
    rmSync(temp, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
}
