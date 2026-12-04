// Invoked by MemoryMatrix.py against the private MySQL fixture.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { setTimeout as delay } from 'node:timers/promises';

const [base, fixture] = process.argv.slice(2);
assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/);
assert.equal(statSync(fixture).mode & 0o077, 0);
const cookie = JSON.parse(readFileSync(fixture)).cookies.staff;
const userData = mkdtempSync(`${tmpdir()}/hardex-dashboard-browser-`);
const chrome = spawn(process.env.CHROME_BIN || 'google-chrome', [
    '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking',
    '--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
    '--remote-debugging-port=0', `--user-data-dir=${userData}`, 'about:blank',
], { stdio: 'ignore' });
let socket;

try {
    let port;
    for (let attempt = 0; attempt < 100 && !port; attempt++) {
        try {
            port = readFileSync(`${userData}/DevToolsActivePort`, 'utf8').split('\n')[0];
        } catch (error) {
            if (error.code !== 'ENOENT') throw error;
            await delay(100);
        }
    }
    assert.ok(port, 'Chrome debugging port must be available');
    const targets = await (await fetch(`http://127.0.0.1:${port}/json`)).json();
    socket = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
        socket.addEventListener('open', resolve, { once: true });
        socket.addEventListener('error', reject, { once: true });
    });
    let nextId = 0;
    const pending = new Map();
    socket.addEventListener('message', ({ data }) => {
        const { id, result, error } = JSON.parse(data);
        if (!pending.has(id)) return;
        const { resolve, reject, timer } = pending.get(id);
        clearTimeout(timer);
        pending.delete(id);
        if (error) reject(new Error(error.message));
        else resolve(result);
    });
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++nextId;
        const timer = setTimeout(() => {
            pending.delete(id);
            reject(new Error(`Chrome did not respond to ${method}`));
        }, 120_000);
        pending.set(id, { resolve, reject, timer });
        socket.send(JSON.stringify({ id, method, params }));
    });
    const [name, value] = cookie.split('=');
    await send('Network.setCookie', { name, value, url: base });
    await send('Network.setBypassServiceWorker', { bypass: true });
    await send('Page.setBypassCSP', { enabled: true });

    for (const [width, height, mobile] of [[1440, 900, false], [390, 844, true]]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, mobile, deviceScaleFactor: 1 });
        await send('Network.clearBrowserCache');
        for (let sample = 0; sample < 4; sample++) {
            const url = `${base}/dashboard?benchmark=${width}-${sample}`;
            const navigation = await send('Page.navigate', { url });
            assert.ok(!navigation.errorText, navigation.errorText);
            let readiness;
            for (let attempt = 0; attempt < 1200 && !readiness; attempt++) {
                const { result } = await send('Runtime.evaluate', {
                    returnByValue: true,
                    expression: `(() => {
                        if (location.href !== ${JSON.stringify(url)} || document.readyState !== 'complete') return;
                        const nav = performance.getEntriesByType('navigation')[0];
                        const root = document.querySelector('[data-tour="dashboard-overview"]');
                        const charts = [...(root?.querySelectorAll('canvas') || [])];
                        if (nav.responseStatus !== 200 || !root?.__livewire || !charts.length ||
                            !charts.every(canvas => canvas._buildMartChart) || !nav.loadEventEnd) return;
                        return {status: nav.responseStatus, ttfb_ms: nav.responseStart,
                            html_ms: nav.responseEnd, load_event_ms: nav.loadEventEnd,
                            complete_ms: performance.now(), charts: charts.length};
                    })()`,
                });
                readiness = result?.value;
                if (!readiness) await delay(50);
            }
            assert.ok(readiness, `Dashboard and all charts must load at ${width}px`);
            console.log(JSON.stringify({ browser: true, width, sample, cold_assets: sample === 0, ...readiness }));
        }
    }
} finally {
    socket?.close();
    if (chrome.exitCode === null && chrome.signalCode === null) {
        chrome.kill();
        await new Promise(resolve => chrome.once('exit', resolve));
    }
    rmSync(userData, { recursive: true, force: true });
}
