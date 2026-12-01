# Contributing

Thanks for helping. The package's one goal is to behave exactly like the Langfuse Python SDK v5, so a change is judged first by whether it moves the package closer to Python or further away. If Python does something one way, do it that way, even where another way looks nicer, and deviate only where PHP or Laravel forces it. A deviation goes into the README's *Differences from the Python SDK* list.

## Setup

```bash
composer install
composer test        # Pest: unit and feature suites
composer analyse     # PHPStan (Larastan)
```

Both run in CI on PHP 8.4 and 8.5, and a pull request needs them green.

## Against a real Langfuse

The end-to-end suite and the Python parity check run against a local Langfuse ([`docker/langfuse`](docker/langfuse/README.md)). The parity check also needs [`uv`](https://docs.astral.sh/uv/) on the PATH.

```bash
docker compose -f docker/langfuse/compose.yml up -d
composer test:e2e
composer parity      # same scenarios through langfuse==5.0.2 and this package, read back and diffed
```

When a change touches what reaches Langfuse (span names, attributes, usage, metadata, export), add or adjust a scenario in [`tests/E2e/scenarios.json`](tests/E2e/scenarios.json) and run `composer parity`. A difference you can't remove goes into [`known_differences.json`](tests/E2e/python/known_differences.json) with a reason a reviewer can check.

[`GLOSSARY.md`](GLOSSARY.md) defines the words the code and docs use (trace, observation, generation, content capture...).

## Pull requests

- Keep one change per pull request, with tests that fail without it.
- Use synthetic data in tests, fixtures and against any Langfuse.
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/) (`fix:`, `feat:`, `docs:`...).
- Add a line to [`CHANGELOG.md`](CHANGELOG.md) under *Unreleased* for anything a user would notice.
