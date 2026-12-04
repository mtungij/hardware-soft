"""Run web-request memory regressions against the private MySQL fixture."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import html
from http.client import RemoteDisconnected
import json
import os
from pathlib import Path
import re
import signal
import socket
import subprocess
import time
from urllib.error import HTTPError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def send(base, path, cookie, trace, payload=None):
    headers = {"Accept": "text/html", "X-Memory-Probe": trace}
    if cookie:
        headers["Cookie"] = cookie
    if payload:
        headers.update({
            "Content-Type": "application/json", "X-Livewire": "true",
            "Origin": base, "Referer": base + "/dashboard",
        })

    started = time.monotonic()
    try:
        response = build_opener(ProxyHandler({}), NoRedirect).open(
            Request(base + path, headers=headers, data=payload), timeout=420
        )
    except HTTPError as error:
        response = error
    except (RemoteDisconnected, TimeoutError) as error:
        print(json.dumps({
            "trace": trace, "route": path, "status": None, "transport": type(error).__name__,
            "client_ms": round(1000 * (time.monotonic() - started), 2),
        }), flush=True)
        return None, b""
    with response:
        body = response.read()
        location = response.headers.get("Location")
        print(json.dumps({
            "trace": trace, "route": path, "status": response.code,
            "redirect_path": urlsplit(location).path if location else None,
            "client_ms": round(1000 * (time.monotonic() - started), 2),
        }), flush=True)
        return response.code, body


def livewire_payload(body):
    snapshots = [html.unescape(value.decode()) for value in re.findall(rb'wire:snapshot="([^"]+)"', body)]
    snapshot = next(value for value in snapshots if json.loads(value)["memo"]["name"] == "dashboard")
    csrf = re.search(rb'<meta name="csrf-token" content="([^"]+)"', body)
    return json.dumps({
        "_token": csrf[1].decode(),
        "components": [{
            "snapshot": snapshot,
            "updates": {"dateFilter": "today"},
            "calls": [],
        }],
    }).encode()


def run(args, limit, cookies, routes):
    source = args.source.resolve()
    router = Path(__file__).with_name("MemoryRequest.php").resolve()
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    address = f"127.0.0.1:{port}"
    base = "http://" + address
    env = dict(os.environ, APP_URL=base, HARDEX_MEMORY_SOURCE=str(source),
               HARDEX_MEMORY_TRACE="0" if args.mode == "fixed" else "1", PHP_CLI_SERVER_WORKERS="4")
    compiled_views = (args.results / f"{args.label}-{limit}-views").resolve()
    compiled_views.mkdir(parents=True, exist_ok=True)
    env["VIEW_COMPILED_PATH"] = str(compiled_views)
    logfile = args.results / f"{args.label}-{limit}.log"
    failed = False
    expected_samples = len(routes)
    with logfile.open("w") as log:
        server = subprocess.Popen(
            [args.php, "-d", f"memory_limit={limit}M", "-S", address, "-t", str(source / "public"), str(router)],
            env=env, stdout=log, stderr=log, start_new_session=True
        )
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                        break
                except OSError:
                    if server.poll() is not None:
                        raise RuntimeError(f"Server exited. See {logfile}")
                    time.sleep(0.05)
            else:
                raise RuntimeError(f"Server did not start. See {logfile}")

            for index, (path, actor, expected) in enumerate(routes):
                trace = f"{args.label}-{limit}-{index}"
                status, body = send(base, path, cookies.get(actor), trace)
                failed |= bool(expected and status not in expected)
                if args.mode == "fixed" and path == "/dashboard" and actor == "staff" and status == 200:
                    status, _ = send(base, "/livewire/update", cookies[actor], trace + "-livewire", livewire_payload(body))
                    expected_samples += 1
                    failed |= status != 200

            if args.mode == "dashboard" and args.concurrent_requests:
                staff = [value for key, value in cookies.items() if re.fullmatch(r"staff[0-9]*", key)]
                with ThreadPoolExecutor(max_workers=4) as pool:
                    jobs = [
                        pool.submit(send, base, "/dashboard", staff[index % len(staff)],
                                    f"{args.label}-{limit}-parallel-{index}")
                        for index in range(args.concurrent_requests)
                    ]
                    for job in jobs:
                        failed |= job.result()[0] != 200

            if args.browser:
                browser = Path(__file__).with_name("DashboardBrowser.mjs").resolve()
                result = subprocess.run(["node", str(browser), base, str(args.fixture.resolve())], check=False)
                failed |= result.returncode != 0

            if args.mode == "fixed":
                repeat = [("/dashboard", "staff"), ("/products", "cashier"),
                          ("/manifest.webmanifest", "staff"), ("/customer/dashboard", "customer")]
                with ThreadPoolExecutor(max_workers=4) as pool:
                    jobs = [
                        pool.submit(send, base, path, cookies[actor], f"{args.label}-{limit}-parallel-{index}")
                        for index, (path, actor) in enumerate(repeat * 2)
                    ]
                    for job in jobs:
                        failed |= job.result()[0] != 200
                    expected_samples += len(jobs)
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
            server.wait()
    if args.mode == "fixed":
        samples = [
            json.loads(line[line.index('{"metrics":'):])
            for line in logfile.read_text().splitlines() if '{"metrics":' in line
        ]
        excess = [sample["probe"] for sample in samples if sample["oom"] or sample["peak_bytes"] > 64 * 1024 * 1024]
        if len(samples) != expected_samples or excess:
            print(json.dumps({"limit": limit, "expected_samples": expected_samples, "samples": len(samples),
                              "above_budget": excess}), flush=True)
            failed = True
    return failed


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=["fixed", "dashboard", "scope"])
    parser.add_argument("fixture", type=Path, help="JSON emitted by MemoryFixture.php")
    parser.add_argument("results", type=Path)
    parser.add_argument("--source", type=Path, default=Path.cwd())
    parser.add_argument("--label", default="fixed")
    parser.add_argument("--limits", type=int, choices=[128, 256, 512], nargs="+", default=[128, 256, 512])
    parser.add_argument("--php", default="php")
    parser.add_argument("--repeat", type=int, default=1)
    parser.add_argument("--concurrent-requests", type=int, default=0)
    parser.add_argument("--browser", action="store_true")
    args = parser.parse_args()
    if args.repeat < 1 or args.concurrent_requests < 0:
        parser.error("Repeat must be positive and concurrent requests must be nonnegative.")
    if (args.concurrent_requests or args.browser) and args.mode != "dashboard":
        parser.error("Additional concurrent and browser requests are supported in dashboard mode.")
    if args.fixture.stat().st_mode & 0o077:
        parser.error("The fixture file contains synthetic session cookies and must be owner-only.")
    args.results.mkdir(parents=True, exist_ok=True)
    cookies = json.loads(args.fixture.read_text())["cookies"]

    if args.mode == "scope":
        routes = [("/", None, [302]), ("/", "staff", []), ("/manifest.webmanifest?portal=customer", "customer", [])]
    elif args.mode == "dashboard":
        routes = [("/dashboard", "staff", [200])] * args.repeat
    else:
        routes = [
            ("/", None, [302]), ("/login", None, [200]), ("/register", None, [200]),
            ("/offline", None, [200]), ("/manifest.webmanifest", None, [200]), ("/", "staff", [302]),
            ("/dashboard", "staff", [200]), ("/products", "staff", [200]),
            ("/inventory-summary", "staff", [200]), ("/pos", "staff", [200]),
            ("/branches", "staff", [200]), ("/settings/inventory", "staff", [200]),
            ("/customer/dashboard", "customer", [200]), ("/manifest.webmanifest?portal=customer", "customer", [200]),
            ("/dashboard", "cashier", [200, 403]), ("/products", "cashier", [200]),
        ]
    failed = False
    for limit in args.limits:
        failed |= run(args, limit, cookies, routes)
    return int(failed)


if __name__ == "__main__":
    raise SystemExit(main())
