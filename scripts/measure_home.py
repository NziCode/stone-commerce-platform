"""Pair a readiness-neutral network floor with a page using curl."""
import argparse
import json
from math import ceil
import os
import subprocess
import time
from urllib.parse import urlsplit

FORMAT = "%{http_code} %{time_starttransfer} %{time_total} %{size_download}"
CURL = "curl.exe" if os.name == "nt" else "curl"

def target(url):
    parsed = urlsplit(url)
    return (parsed.scheme.lower(), parsed.hostname, parsed.port or (443 if parsed.scheme == "https" else 80))

def fetch(url, allowed):
    result = subprocess.run([CURL, "-sS", "--max-time", "25", "-o", os.devnull, "-w", FORMAT, url],
                            check=True, capture_output=True, text=True)
    status, ttfb, total, size = result.stdout.split()
    if int(status) not in allowed:
        raise RuntimeError(f"Unexpected {status}: {url}")
    return dict(status=int(status), ttfb=float(ttfb), total=float(total), bytes=int(size))

def pair(page, floor, reader=fetch):
    base = reader(floor, {200, 204, 301, 302, 307, 308})
    value = reader(page, {200})
    return {"floor": base, "page": value, "extra": {
        "ttfb": round(value["ttfb"] - base["ttfb"], 6),
        "total": round(value["total"] - base["total"], 6),
    }}

def stats(samples):
    result = {}
    for group in ("page", "floor", "extra"):
        result[group] = {}
        for metric in samples[0][group]:
            if metric == "status":
                continue
            values = sorted(x[group][metric] for x in samples)
            result[group][metric] = {
                "p50": values[ceil(len(values) * .5)-1],
                "p95": values[ceil(len(values) * .95)-1],
                "max": values[-1],
            }
    return result

def self_test():
    assert target("http://LOCALHOST/a") == target("http://localhost:80/b")
    assert target("https://localhost/a") != target("http://localhost/b")
    calls = []
    def fixture(url, allowed):
        calls.append(url)
        return dict(status=200, ttfb=.25 if url == "floor" else .85,
                    total=.30 if url == "floor" else 1.4, bytes=2 if url == "floor" else 500)
    row = pair("page", "floor", fixture)
    assert calls == ["floor", "page"] and row["extra"] == {"ttfb": .6, "total": 1.1}
    varied = [{"page": {"ttfb": v}, "floor": {"ttfb": 0}, "extra": {"ttfb": v}}
              for v in range(1,21)]
    assert stats(varied)["extra"]["ttfb"] == {"p50": 10, "p95": 19, "max": 20}
    print("4 measurement self-test checks passed.")

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("page", nargs="?")
    parser.add_argument("floor", nargs="?")
    parser.add_argument("--warm", type=int, default=20)
    parser.add_argument("--idle", type=int, default=3)
    parser.add_argument("--pause", type=float, default=1800)
    parser.add_argument("--vantage", default="unspecified")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        self_test()
        return
    if not args.page or not args.floor or target(args.page) != target(args.floor) or target(args.page)[0] not in ("http", "https"):
        parser.error("Provide page and floor URLs on the same origin.")
    if min(args.warm, args.idle) < 1 or args.pause < 0:
        parser.error("Sample counts must be positive and pause nonnegative.")
    for _ in range(2):
        fetch(args.page, {200})
    warm = [pair(args.page, args.floor) for _ in range(args.warm)]
    idle = []
    for _ in range(args.idle):
        time.sleep(args.pause)
        idle.append(pair(args.page, args.floor))
    print(json.dumps({"units": "seconds and bytes", "vantage": args.vantage,
        "urls": {"page": args.page, "floor": args.floor},
        "warm_n": len(warm), "idle_n": len(idle), "pause_seconds": args.pause,
        "warm": stats(warm), "after_idle": stats(idle), "samples": {"warm": warm, "after_idle": idle}}, indent=2))

if __name__ == "__main__":
    main()
