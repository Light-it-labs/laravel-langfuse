"""Reads both runs of every scenario back from /api/public/v2/observations (and its scores from
/api/public/v3/scores), normalises them the way tests/support/utils.py in langfuse-python does
(plus ids, timestamps and SDK identity), and diffs them field by field per tree path.

    python diff.py python.json php.json [--json report.json]

Differences listed in known_differences.json are reported as known; any other one fails the run.
Only the standard library is used.
"""

import argparse
import base64
import json
import math
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

HERE = Path(__file__).resolve().parent
SCENARIOS = HERE.parent / "scenarios.json"
KNOWN = HERE / "known_differences.json"

FIELDS = "core,basic,time,io,metadata,model,usage,prompt,metrics,trace_context"
TIMEOUT = float(os.environ.get("LANGFUSE_E2E_READ_TIMEOUT_SECONDS", "60"))
INTERVAL = float(os.environ.get("LANGFUSE_E2E_READ_INTERVAL_SECONDS", "0.5"))

# Ids, timestamps and the project are run-specific; parentage becomes the tree path.
DROPPED = {
    "id", "traceId", "parentObservationId", "projectId", "startTime", "endTime", "createdAt",
    "updatedAt", "latency", "timeToFirstToken", "completionStartTime",
}
# Blanked by the v2 API when unset (support/utils.py).
BLANKABLE = {
    "name", "statusMessage", "version", "userId", "sessionId", "model", "internalModelId",
    "promptId", "promptName", "traceName", "release", "environment",
}
SERVER_METADATA = ("scope.", "resourceAttributes.", "attributes.")
COST_FIELDS = {"inputCost", "outputCost", "totalCost", "costDetails"}
# v3 leaves out the comment and metadata unless asked for "details".
SCORE_FIELDS = "core,details,subject"
SCORE_DROPPED = {"id", "projectId", "timestamp", "createdAt", "updatedAt"}


def env(name, default):
    return os.environ.get(name, default)


HOST = env("LANGFUSE_E2E_HOST", "http://localhost:3000").rstrip("/")
AUTH = base64.b64encode(
    f"{env('LANGFUSE_E2E_PUBLIC_KEY', 'pk-lf-local-pilot')}:{env('LANGFUSE_E2E_SECRET_KEY', 'sk-lf-local-pilot')}".encode()
).decode()


def lenient_json(body):
    """4.59.0 can return a string with a bare backslash, which is invalid JSON."""
    try:
        return json.loads(body), False
    except json.JSONDecodeError:
        return json.loads(re.sub(r'\\(?!["\\/bfnrtu])', r"\\\\", body)), True


def fetch(trace_id):
    latest, cursor, repaired = {}, None, False
    while True:
        query = {"traceId": trace_id, "fields": FIELDS, "limit": 1000}
        if cursor:
            query["cursor"] = cursor
        request = urllib.request.Request(
            f"{HOST}/api/public/v2/observations?{urllib.parse.urlencode(query)}",
            headers={"Authorization": f"Basic {AUTH}", "Accept": "application/json"},
        )
        try:
            with urllib.request.urlopen(request, timeout=10) as response:
                body, fixed = lenient_json(response.read().decode())
        except urllib.error.HTTPError as error:
            if error.code == 404:
                return [], repaired
            raise
        repaired = repaired or fixed
        for row in body.get("data", []):
            known = latest.get(row["id"])
            if known is None or row["updatedAt"] >= known["updatedAt"]:
                latest[row["id"]] = row
        cursor = body.get("meta", {}).get("cursor")
        if not cursor or not body.get("data"):
            break
    return sorted(latest.values(), key=lambda row: row["startTime"]), repaired


def get(path, query):
    request = urllib.request.Request(
        f"{HOST}{path}?{urllib.parse.urlencode(query)}",
        headers={"Authorization": f"Basic {AUTH}", "Accept": "application/json"},
    )
    with urllib.request.urlopen(request, timeout=10) as response:
        return lenient_json(response.read().decode())[0]


def read_back_scores(trace_id, expected):
    """Polls, as wait_for_scores does, until the trace's scores are all in."""
    deadline = time.monotonic() + TIMEOUT
    while True:
        rows = get("/api/public/v3/scores", {"traceId": trace_id, "fields": SCORE_FIELDS, "limit": 100}).get("data", [])
        if len(rows) >= expected:
            return rows
        if time.monotonic() > deadline:
            raise TimeoutError(f"trace {trace_id}: {len(rows)} of {expected} scores after {TIMEOUT:.0f} s")
        time.sleep(INTERVAL)


def read_back(trace_id, expected):
    deadline = time.monotonic() + TIMEOUT
    while True:
        rows, repaired = fetch(trace_id)
        roots = [row for row in rows if row.get("isRootObservation")]
        if len(rows) >= expected and len(roots) == 1:
            return rows, repaired
        if time.monotonic() > deadline:
            raise TimeoutError(f"trace {trace_id}: {len(rows)} of {expected} observations after {TIMEOUT:.0f} s")
        time.sleep(INTERVAL)


def count_nodes(node):
    return 1 + sum(count_nodes(child) for child in node.get("children", []))


def count_scores(node):
    return len(node.get("scores", [])) + sum(count_scores(child) for child in node.get("children", []))


def parse_io(value):
    if isinstance(value, str) and value.lstrip()[:1] in ("{", "["):
        try:
            return json.loads(value)
        except json.JSONDecodeError:
            return value
    return value


def normalise(rows):
    """Rows keyed by tree path, e.g. 'span:reply-to-ticket/agent:SupportAgent/generation:step 0'."""
    by_id = {row["id"]: row for row in rows}
    children = {}
    for row in rows:
        children.setdefault(row.get("parentObservationId"), []).append(row)

    paths = {}

    def walk(parent_id, prefix):
        seen = {}
        for row in sorted(children.get(parent_id, []), key=lambda r: r["startTime"]):
            label = f"{row['type'].lower()}:{row['name']}"
            index = seen.get(label, 0)
            seen[label] = index + 1
            path = f"{prefix}{label}" + (f"#{index}" if index else "")
            paths[row["id"]] = path
            walk(row["id"], path + "/")

    walk(None, "")
    for row in rows:  # parents that were never exported
        if row["id"] not in paths:
            paths[row["id"]] = f"?/{row['type'].lower()}:{row['name']}"

    normalised, attribute_copies = {}, {}
    for row in rows:
        clean = {key: value for key, value in row.items() if key not in DROPPED}
        for key in BLANKABLE:
            if clean.get(key) == "":
                clean[key] = None
        clean["parent"] = paths.get(row.get("parentObservationId"))
        clean["endTimeSet"] = row.get("endTime") is not None
        clean["completionStartTimeSet"] = row.get("completionStartTime") is not None
        clean["input"] = parse_io(row.get("input"))
        clean["output"] = parse_io(row.get("output"))
        metadata = row.get("metadata") or {}
        clean["metadata"] = {k: v for k, v in metadata.items() if not k.startswith(SERVER_METADATA)}
        attribute_copies[paths[row["id"]]] = sorted(k for k in metadata if k.startswith("attributes."))
        if isinstance(clean.get("tags"), list):
            clean["tags"] = sorted(clean["tags"])
        normalised[paths[row["id"]]] = clean
    return normalised, attribute_copies, paths


def normalise_scores(rows, paths):
    """Scores keyed by name, e.g. 'score:accuracy', with the scored observation as its tree path."""
    normalised = {}
    for row in sorted(rows, key=lambda r: r["name"]):
        clean = {key: value for key, value in row.items() if key not in SCORE_DROPPED}
        subject = row.get("subject") or {}
        clean["subject"] = {
            "kind": subject.get("kind"),
            "observation": paths.get(subject.get("id")) if subject.get("kind") == "observation" else None,
        }
        key, index = f"score:{row['name']}", 1
        while key in normalised:
            key, index = f"score:{row['name']}#{index}", index + 1
        normalised[key] = clean
    return normalised


def close(a, b):
    if isinstance(a, (int, float)) and isinstance(b, (int, float)):
        return math.isclose(a, b, rel_tol=1e-9, abs_tol=1e-12)
    if isinstance(a, dict) and isinstance(b, dict):
        return a.keys() == b.keys() and all(close(a[k], b[k]) for k in a)
    return a == b


def compare(python, php):
    differences = []
    for path in sorted(set(python) | set(php)):
        if path not in python or path not in php:
            differences.append({"path": path, "field": "(observation)", "python": path in python, "php": path in php})
            continue
        left, right = python[path], php[path]
        for field in sorted(set(left) | set(right)):
            a, b = left.get(field), right.get(field)
            if field == "metadata":
                for key in sorted(set(a or {}) | set(b or {})):
                    va, vb = (a or {}).get(key, "<absent>"), (b or {}).get(key, "<absent>")
                    if va != vb or type(va) is not type(vb):
                        differences.append({"path": path, "field": f"metadata.{key}", "python": va, "php": vb})
                continue
            same = close(a, b) if field in COST_FIELDS else (a == b and type(a) is type(b))
            if not same:
                differences.append({"path": path, "field": field, "python": a, "php": b})
    return differences


def is_known(scenario, difference, known):
    for entry in known:
        if entry.get("scenario", scenario) != scenario:
            continue
        if not re.fullmatch(entry.get("path", ".*"), difference["path"]):
            continue
        if not re.fullmatch(entry["field"], difference["field"]):
            continue
        return entry["reason"]
    return None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("python_ids", help="run_scenarios.py output")
    parser.add_argument("php_ids", help="the file LANGFUSE_E2E_TRACE_IDS pointed the Pest run at")
    parser.add_argument("--json", dest="report_path", help="also write the report as JSON")
    args = parser.parse_args()
    report_path = args.report_path
    python_ids = json.loads(Path(args.python_ids).read_text())["traces"]
    php_ids = json.loads(Path(args.php_ids).read_text())
    scenarios = {s["name"]: s for s in json.loads(SCENARIOS.read_text())["scenarios"]}
    known = json.loads(KNOWN.read_text())["differences"] if KNOWN.exists() else []

    report, unexpected = {}, 0
    for name, scenario in scenarios.items():
        if name not in python_ids or name not in php_ids:
            print(f"## {name}: skipped (not run by both SDKs)")
            continue
        expected = count_nodes(scenario["root"])
        python_rows, python_repaired = read_back(python_ids[name], expected)
        php_rows, php_repaired = read_back(php_ids[name], expected)
        python, python_copies, python_paths = normalise(python_rows)
        php, php_copies, php_paths = normalise(php_rows)

        differences = compare(python, php)
        scores = count_scores(scenario["root"])
        if scores:
            differences += compare(
                normalise_scores(read_back_scores(python_ids[name], scores), python_paths),
                normalise_scores(read_back_scores(php_ids[name], scores), php_paths),
            )
        for difference in differences:
            difference["known"] = is_known(name, difference, known)
            unexpected += difference["known"] is None

        copies = sum(len(keys) for keys in php_copies.values()) - sum(len(keys) for keys in python_copies.values())
        report[name] = {
            "python_trace": python_ids[name],
            "php_trace": php_ids[name],
            "differences": differences,
            "php_extra_attribute_copies": copies,
            "lenient_json_needed": {"python": python_repaired, "php": php_repaired},
        }

        print(f"## {name}  (python {python_ids[name]}, php {php_ids[name]})")
        print(f"   attributes.* copies only on the php side: {copies}")
        if python_repaired or php_repaired:
            print(f"   read-back needed the lenient JSON parser: python={python_repaired} php={php_repaired}")
        if not differences:
            print("   identical after normalisation")
        for difference in differences:
            tag = f"known: {difference['known']}" if difference["known"] else "UNEXPECTED"
            print(f"   [{tag}] {difference['path']} :: {difference['field']}")
            print(f"       python: {json.dumps(difference['python'], ensure_ascii=False)}")
            print(f"       php:    {json.dumps(difference['php'], ensure_ascii=False)}")

    if report_path:
        Path(report_path).write_text(json.dumps(report, indent=2, ensure_ascii=False))

    print(f"\n{unexpected} unexpected difference(s).")
    return 1 if unexpected else 0


if __name__ == "__main__":
    sys.exit(main())
