#!/usr/bin/env bash
# Differential parity check: runs tests/E2e/scenarios.json through the Python SDK (langfuse==5.0.2,
# in a throwaway uv environment) and through this package against the same local Langfuse, then
# diffs both read-backs. Needs docker/langfuse running and uv on the PATH.
#
#   tests/E2e/python/parity.sh [--json report.json]
set -euo pipefail

cd "$(dirname "$0")/../../.."
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

sdk() {
    uv run --isolated --no-project --quiet --python 3.12 --with langfuse==5.0.2 python "$@"
}

echo "Running the scenarios through the Python SDK..."
sdk tests/E2e/python/run_scenarios.py > "$work/python.json"

prompt_version="$(sdk -c 'import json,sys; print(json.load(open(sys.argv[1]))["prompt"]["version"])' "$work/python.json")"

echo "Running the scenarios through laravel-langfuse..."
LANGFUSE_E2E=1 \
LANGFUSE_E2E_TRACE_IDS="$work/php.json" \
LANGFUSE_E2E_PROMPT_NAME="e2e/parity-prompt" \
LANGFUSE_E2E_PROMPT_VERSION="$prompt_version" \
    vendor/bin/pest --testsuite=E2e --filter='decodes each scenario' > "$work/pest.log" || {
        cat "$work/pest.log"
        exit 1
    }

sdk tests/E2e/python/diff.py "$work/python.json" "$work/php.json" "$@"
