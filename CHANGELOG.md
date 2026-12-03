# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `LANGFUSE_CA_CERT` (`ca_cert`): trust a private CA for a self-hosted Langfuse, given as PEM content or a file path.

### Changed

- **Breaking:** content capture is now on by default, as in the Python SDK. Set `LANGFUSE_CAPTURE_CONTENT=false` to keep automatically captured inputs and outputs in the app, as 1.x did by default.
- `LANGFUSE_CAPTURE_CONTENT` is read like the package's other flags: an unrecognised value logs a warning and falls back to the default.
- Released under the MIT license.

### Fixed

- `laravel/ai` 1.4 agent runs stay in the conversation's session.

## [1.0.0] - 2026-10-16

First release: auto-tracing of `laravel/ai` agents, the Python-style tracing API, prompt management, `Langfuse::fake()`, and OTLP export to Langfuse.

[Unreleased]: https://github.com/Light-it-labs/laravel-langfuse/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/Light-it-labs/laravel-langfuse/releases/tag/v1.0.0
