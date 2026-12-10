// Run against a prepared local synthetic fixture. The fixture supplies purchase, item and location IDs.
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
const temp = mkdtempSync(`${tmpdir()}/hardex-receiving-browser-`);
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
    const requests = [];
    ws.addEventListener('message', event => {
        const result = JSON.parse(event.data);
        if (result.method === 'Fetch.requestPaused') requests.push(result.params);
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

    const receive = `/purchases/${fixture.purchase}/receive`;
    const detail = `/purchases/${fixture.purchase}`;
    await navigate(receive);
    await until(() => !!new URL(location.href).searchParams.get('submission') &&
        !!document.querySelector('button[wire\\:click="postReceipt"]')?.closest('[wire\\:id]')?.__livewire);
    const recoveryUrl = await evaluate(() => location.href);

    await evaluate(async (item, locationId) => {
        const button = document.querySelector('button[wire\\:click="postReceipt"]');
        const wire = button.closest('[wire\\:id]').__livewire.$wire;
        wire.$set(`lines.${item}.stock_location_id`, String(locationId), false);
        wire.$set(`lines.${item}.quantity`, '20', false);
        await wire.$call('openConfirmation');
    }, fixture.item, fixture.location);
    await until(() => document.querySelector('button[wire\\:click="postReceipt"]').getClientRects().length > 0);

    await send('Fetch.enable', { patterns: [{ urlPattern: '*livewire/update', requestStage: 'Request' }] });
    const click = () => evaluate(() => document.querySelector('button[wire\\:click="postReceipt"]').click());
    await click();
    for (let i = 0; i < 100 && !requests.length; i++) await wait(50);
    assert.equal(requests.length, 1);
    await until(() => ['postReceipt', 'saveDraft'].every(method => document.querySelector(`button[wire\\:click="${method}"]`).disabled));
    await click();
    await wait(150);
    assert.equal(requests.length, 1, 'Repeated click must not queue a second receipt request');
    const submission = requests[0];
    await send('Fetch.continueRequest', { requestId: submission.requestId });
    await send('Fetch.disable');
    await until(path => location.pathname === path && document.body.innerText.includes('was posted to inventory'), detail);

    const replay = await evaluate(async (url, body) => {
        const result = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Livewire': 'true' }, body });
        const data = await result.json();
        return [result.status, data.components[0].effects.redirect];
    }, submission.request.url, submission.request.postData);
    assert.equal(replay[0], 200);
    assert.ok(replay[1].endsWith(detail));

    const conflict = await evaluate(async (url, body, item) => {
        const payload = JSON.parse(body);
        const receipt = payload.components.find(component => component.calls.some(call => call.method === 'postReceipt'));
        receipt.updates[`lines.${item}.quantity`] = '25';
        const result = await fetch(url, {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Livewire': 'true' }, body: JSON.stringify(payload),
        });
        const data = await result.json();
        const component = data.components.find(entry => JSON.parse(entry.snapshot).memo.name === 'purchases.receive');
        return [result.status, component.effects.redirect ?? null, component.effects.html];
    }, submission.request.url, submission.request.postData, fixture.item);
    assert.equal(conflict[0], 200);
    assert.equal(conflict[1], null);
    assert.match(conflict[2], /already recorded with different receipt details/);

    await navigate(recoveryUrl);
    await until(path => location.pathname === path && document.body.innerText.includes('already has a goods receipt'), detail);

    await navigate(receive);
    await until((previous, path) => location.pathname === path &&
        !!new URL(location.href).searchParams.get('submission') && location.href !== previous, recoveryUrl, receive);
    const next = await evaluate(item => {
        const wire = document.querySelector('button[wire\\:click="postReceipt"]').closest('[wire\\:id]').__livewire.$wire;
        return wire.$get(`lines.${item}.quantity`);
    }, fixture.item);
    assert.equal(next, '0');
    console.log('PASS: Chrome protected both submit buttons, recovered a matching replay, rejected changed details, recovered on reload, and assigned a fresh identity.');
} finally {
    ws?.close();
    chrome?.kill();
    await wait(500);
    rmSync(temp, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
}
