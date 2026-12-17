#!/usr/bin/env bash
set -euo pipefail
script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
if [[ "${OSTYPE:-}" == msys* || "${OSTYPE:-}" == cygwin* ]]; then
  exec python "$script_dir/measure_home.py" "$@"
fi
exec python3 "$script_dir/measure_home.py" "$@"
