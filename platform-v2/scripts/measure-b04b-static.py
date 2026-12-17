import argparse
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root / "scripts"))

origin = "https://pilot.en-tradinggroup.com"
floor_url = origin + "/floor.txt"
evidence = root / "docs/build-reports/evidence/B04b-home-speed.jsonl"
fmt = "%{http_code} %{time_namelookup} %{time_appconnect} %{time_starttransfer} %{time_total} %{size_download} %{ssl_verify_result}"

def verify(status, url, body):
    digest = hashlib.sha256(body).hexdigest()
    if status != 200 or digest != expected[url]:
        raise RuntimeError(f"Unexpected HTTP {status} or SHA-256 {digest}: {url}")
    return digest

def curl(url, is_floor):
    with tempfile.TemporaryDirectory() as directory:
        body = Path(directory) / "response"
        result = subprocess.run(
            ["curl.exe", "-sS", "--max-time", "25", "-o", str(body), "-w", fmt, url],
            check=True, capture_output=True, text=True,
        )
        status, dns, tls, ttfb, total, size, verified = result.stdout.split()
        if verified != "0":
            raise RuntimeError("TLS validation failed")
        digest = verify(int(status), url, body.read_bytes())
    return dict(status=int(status), dns=float(dns), tls=float(tls), ttfb=float(ttfb),
                total=float(total), bytes=int(size), sha256=digest)

def browser_fetch(browser, url, is_floor):
    with browser.new_context(viewport={"width": 390, "height": 844}, service_workers="block") as context:
        page = context.new_page()
        page.route("**/*", lambda route: route.continue_() if (urlsplit(route.request.url).netloc == urlsplit(origin).netloc or
            route.request.url == "https://pilot-api.en-tradinggroup.com/b04b-offer.php") else route.abort())
        if not is_floor:
            page.add_init_script("""window.__lcp = 0;
                new PerformanceObserver(list => { for (const e of list.getEntries()) window.__lcp = e.startTime; })
                .observe({type:'largest-contentful-paint', buffered:true});""")
        response = page.goto(url, wait_until="load", timeout=35000)
        if response.url != url:
            raise RuntimeError(f"Unexpected redirect: {url} -> {response.url}")
        digest = verify(response.status, url, response.body())
        if not is_floor:
            page.wait_for_function("window.__lcp > 0", timeout=10000)
            page.wait_for_timeout(1000)
        data = page.evaluate("""() => {
            const nav = performance.getEntriesByType('navigation')[0];
            return {ttfb: (nav.responseStart-nav.startTime)/1000, lcp: window.__lcp/1000 || null}
        }""")
        return dict(data, status=response.status, sha256=digest)

def measure(read, mode, tool, locale, sample, pause=0):
    start = dt.datetime.now(dt.timezone.utc).isoformat()
    floor = read(floor_url, True)
    page = read(page_urls[locale], False)
    extra = {key: round(page[key] - floor[key if key != "lcp" else "ttfb"], 6)
             for key in ("ttfb", "total", "lcp") if page.get(key) is not None}
    row = dict(utc=start, network=args.network, cron="off", mode=mode, tool=tool, locale=locale,
               sample=sample, url=page_urls[locale], floor_url=floor_url, pause_seconds=pause, floor=floor, page=page, extra=extra)
    with evidence.open("a", encoding="utf-8") as file:
        file.write(json.dumps(row) + "\n")
        file.flush()
        os.fsync(file.fileno())
    if mode == "idle" or sample % 5 == 0:
        print(mode, tool, locale, sample, extra, page["sha256"], flush=True)


parser = argparse.ArgumentParser()
parser.add_argument("--resume", action="store_true")
parser.add_argument("--warm-only", action="store_true")
parser.add_argument("--plan", action="store_true", help="Inspect evidence without making requests")
parser.add_argument("--route", choices=("home", "catalog", "product"), default="home")
for name in ("fa", "en", "floor"):
    parser.add_argument(f"--{name}-sha256", required=True)
parser.add_argument("--network", default="owner Windows workstation")
parser.add_argument("--evidence", type=Path, default=evidence)
args = parser.parse_args()
evidence = args.evidence.resolve()
suffix = {"home": "", "catalog": "stones/", "product": "stones/sample/"}[args.route]
page_urls = {locale: f"{origin}/{locale}/{suffix}" for locale in ("fa", "en")}
expected = {page_urls["fa"]: args.fa_sha256.lower(), page_urls["en"]: args.en_sha256.lower(),
            floor_url: args.floor_sha256.lower()}
if any(len(h) != 64 or set(h) - set("0123456789abcdef") for h in expected.values()):
    parser.error("Provide a 64-digit SHA-256 for each downloaded-file reference.")

warm = [("warm", tool, locale, i)
        for tool, count in (("curl", 20), ("chromium", 10))
        for locale in ("fa", "en") for i in range(1, count + 1)]
idle = [("idle", tool, locale, i) for i in range(1, 4)
        for tool in ("curl", "chromium") for locale in ("fa", "en")]
schedule = warm if args.warm_only else warm + idle

def pending():
    rows = []
    if evidence.exists():
        if not (args.resume or args.plan):
            raise RuntimeError("Evidence exists; use --resume or choose a separate file.")
        with evidence.open("rb") as stream:
            for number, line in enumerate(stream, 1):
                if not line.endswith(b"\n"):
                    raise RuntimeError(f"Incomplete evidence line {number}; preserve original and recover into a new file.")
                row = json.loads(line)
                if (row["network"] != args.network or row["cron"] != "off" or row["url"] != page_urls[row["locale"]]
                        or row["page"]["sha256"] != expected[page_urls[row["locale"]]]
                        or row["floor"]["sha256"] != expected[floor_url]):
                    raise RuntimeError(f"Incompatible evidence at line {number}; use a separate file.")
                rows.append(tuple(row[key] for key in ("mode", "tool", "locale", "sample")))
    if rows != schedule[:len(rows)]:
        raise RuntimeError("Evidence is not an ordered prefix of this plan.")
    return schedule[len(rows):]

if args.plan:
    remaining = pending()
    print(f"{len(remaining)} remaining; next: {remaining[0] if remaining else None}; "
          f"idle minutes: {30 * sum(row[0] == 'idle' for row in remaining)}")
    sys.exit(0)

import msvcrt
import traceback

# OS releases the lock even if Windows terminates the worker.
with evidence.with_suffix(evidence.suffix + ".lock").open("a+b") as lock:
    lock.seek(0)
    msvcrt.locking(lock.fileno(), msvcrt.LK_NBLCK, 1)
    try:
        remaining = pending()
        print(dt.datetime.now().astimezone().isoformat(), f"START {args.network}, cron=off, {len(remaining)} remaining", flush=True)
        if remaining:
            with sync_playwright() as pw:
                chrome = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
                browser = pw.chromium.launch(executable_path=chrome)
                readers = {"curl": curl, "chromium": lambda url, ref: browser_fetch(browser, url, ref)}
                previous = None
                for mode, tool, locale, sample in remaining:
                    read = readers[tool]
                    if mode == "warm" and (tool, locale) != previous:
                        for _ in range(2):
                            read(page_urls[locale], False)
                    pause = 1800 if mode == "idle" else 0
                    if pause:
                        print(dt.datetime.now().astimezone().isoformat(), "IDLE", tool, locale, sample, flush=True)
                        time.sleep(pause)
                    measure(read, mode, tool, locale, sample, pause)
                    previous = (tool, locale)
                browser.close()
        print(dt.datetime.now().astimezone().isoformat(), "COMPLETE", flush=True)
    except Exception:
        print(dt.datetime.now().astimezone().isoformat(), "FAILED", flush=True)
        traceback.print_exc(file=sys.stdout)
        sys.exit(1)
