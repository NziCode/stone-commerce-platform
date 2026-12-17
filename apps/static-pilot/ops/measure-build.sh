#!/bin/bash
set -euo pipefail
app=/home/CPANEL_USER/pilot-next/b04b-private
cd "$app"
source /home/CPANEL_USER/nodevenv/pilot-next/22/bin/activate
export NEXT_TELEMETRY_DISABLED=1
export NEXT_PUBLIC_B04B_API=https://pilot-api.en-tradinggroup.com/b04b-offer.php
mkdir -p evidence builds
measure_build() {
  python3 - "$@" <<'PYTHON'
import resource
import subprocess
import sys
import time

report, *command = sys.argv[1:]
started = time.monotonic()
try:
    result = subprocess.run(command, stdin=subprocess.DEVNULL, check=False)
    status = result.returncode
    if status < 0:
        status = 128 - status
except OSError as error:
    print(error, file=sys.stderr)
    status = 127 if isinstance(error, FileNotFoundError) else 126

wall = time.monotonic() - started
usage = resource.getrusage(resource.RUSAGE_CHILDREN)
with open(report, "x", encoding="utf-8") as evidence:
    evidence.write(f"Wall (seconds): {wall:.6f}\n")
    evidence.write(f"User (seconds): {usage.ru_utime:.6f}\n")
    evidence.write(f"System (seconds): {usage.ru_stime:.6f}\n")
    evidence.write(f"Max RSS (KiB): {usage.ru_maxrss}\n")
    evidence.write(f"Exit status: {status}\n")
sys.exit(status)
PYTHON
}

for profile in one all; do
  for attempt in 1 2 3; do
    id="b04b-$profile-$attempt-$(date +%s)"
    export B04B_BUILD="$profile" B04B_ASSET_PREFIX="/b04b-releases/$id"
    rm -rf -- .next out
    if measure_build "evidence/$id.time" node node_modules/next/dist/bin/next build . --webpack >"evidence/$id.log" 2>&1; then
      node ops/prepare-export.mjs out
      mv -- out "builds/$id"
      find "builds/$id" -type f | wc -l > "evidence/$id.files"
      du -sb "builds/$id" > "evidence/$id.bytes"
      find "builds/$id" -name index.html | sort > "evidence/$id.pages"
    else
      status=$?
      printf '%s exit=%s\n' "$id" "$status" >&2
      exit "$status"
    fi
  done
done
