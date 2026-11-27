"""Replays tests/E2e/scenarios.json, scores included, through the Python SDK (langfuse==5.0.2),
the same way tests/E2e/Support/ScenarioRunner.php replays it through this package, and prints
{"prompt": {...}, "traces": {scenario: trace_id}} as JSON.

Run it through parity.sh, which pins the SDK in a throwaway environment.
"""

import json
import os
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

from langfuse import Langfuse, propagate_attributes

SCENARIOS = Path(__file__).resolve().parent.parent / "scenarios.json"
PROMPT_NAME = "e2e/parity-prompt"


def node(langfuse, spec, prompt, trace_context=None):
    kwargs = {"name": spec["name"], "as_type": spec["type"]}

    if trace_context is not None:
        kwargs["trace_context"] = trace_context

    for key in ("input", "metadata", "version", "model", "model_parameters"):
        if key in spec:
            kwargs[key] = spec[key]

    if spec.get("prompt") and prompt is not None:
        kwargs["prompt"] = prompt

    with langfuse.start_as_current_observation(**kwargs) as observation:
        if spec.get("public"):
            observation.set_trace_as_public()

        if spec.get("completion_start"):
            observation.update(completion_start_time=datetime.now(timezone.utc))

        for child in spec.get("children", []):
            # Distinct start times keep sibling order unambiguous on the read-back.
            time.sleep(0.002)
            node(langfuse, child, prompt)

        update = {}
        for key in ("output", "level", "status_message", "usage_details"):
            if key in spec:
                update[key] = spec[key]
        if update:
            observation.update(**update)

        # The PHP side's Observation::fail(): ERROR with the exception's message.
        if "error" in spec:
            observation.update(level="ERROR", status_message=spec["error"])

        # "trace": true scores the whole trace (span.score_trace), otherwise the observation.
        for score in spec.get("scores", []):
            method = observation.score_trace if score.get("trace") else observation.score
            method(
                name=score["name"],
                value=score["value"],
                data_type=score.get("data_type"),
                comment=score.get("comment"),
                metadata=score.get("metadata"),
            )

        time.sleep(0.001)

        return observation.trace_id


def run(langfuse, scenario, prompt):
    propagate = scenario.get("propagate")
    # A root joining a trace started elsewhere, under a parent this run never exports.
    trace_context = (
        {"trace_id": langfuse.create_trace_id(), "parent_span_id": os.urandom(8).hex()}
        if scenario.get("trace_context") == "with-parent"
        else None
    )

    if propagate is None:
        return node(langfuse, scenario["root"], prompt, trace_context)

    with propagate_attributes(**propagate):
        return node(langfuse, scenario["root"], prompt, trace_context)


def main():
    langfuse = Langfuse(
        public_key=os.environ.get("LANGFUSE_E2E_PUBLIC_KEY", "pk-lf-local-pilot"),
        secret_key=os.environ.get("LANGFUSE_E2E_SECRET_KEY", "sk-lf-local-pilot"),
        base_url=os.environ.get("LANGFUSE_E2E_HOST", "http://localhost:3000"),
        environment="e2e",
    )

    created = langfuse.create_prompt(
        name=PROMPT_NAME,
        prompt="You are a synthetic support agent for {{product}}.",
        labels=["e2e"],
        type="text",
    )
    prompt = langfuse.get_prompt(PROMPT_NAME, version=created.version, cache_ttl_seconds=0)

    scenarios = json.loads(SCENARIOS.read_text())["scenarios"]
    only = set(sys.argv[1:])
    traces = {}

    for scenario in scenarios:
        if only and scenario["name"] not in only:
            continue
        traces[scenario["name"]] = run(langfuse, scenario, prompt)

    langfuse.flush()

    print(json.dumps({"prompt": {"name": PROMPT_NAME, "version": created.version}, "traces": traces}))


if __name__ == "__main__":
    main()
