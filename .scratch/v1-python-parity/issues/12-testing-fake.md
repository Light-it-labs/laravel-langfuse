# Testing fake

Type: grilling
Status: resolved
Blocked by: 07

## Question

What does `Langfuse::fake()` look like for application test suites? Decide what it intercepts (export only, or the whole tracer), which assertions it offers (traces sent, observation names and types, attributes, nothing sent), and how it interacts with content capture and masking.

## Answer

This mirrors how Python's own unit tests check tracing: the real tracer with an in-memory exporter (`InMemorySpanExporter`). It also follows Laravel's fake idiom (`Event::fake()`, `Http::fake()`). The [oracle research](14-python-parity-test-oracle.md) adds that assertions should target the shape Langfuse stores, not raw attributes.

**F1. What it intercepts.**
- Only the **exporter**. `Langfuse::fake()` swaps the HTTP export for an in-memory recorder and returns a `LangfuseFake`.
- Everything upstream runs for real: listeners, nesting, `propagateAttributes`, content capture, masking and sampling. A test therefore proves what production would send.
- Nothing reaches the network.

**F2. Config under the fake.**
- Tracing is forced on, and missing keys are ignored, so app tests trace without credentials.
- Content capture, masking and sample rate keep the app's config. With the default config a test can assert that no content was sent, which is the PHI guard worth having in CI.
- Tests override per case with `config()`.

**F3. Flushing.**
- Every assertion flushes ended observations into the recorder first, so tests never call `flush()`.
- The end-of-unit safety net isn't applied implicitly. `$fake->endOpenObservations()` exists for tests about abandoned work.

**F4. What it records.**
- Each observation is decoded into a readonly `RecordedObservation`, the shape read-back produces:
  - `id`, `traceId`, `parentId`, `name`, `type` (enum), `level`, `statusMessage`;
  - `input`, `output` and `metadata`, each decoded (metadata as a flat array, as Langfuse stores it);
  - `model`, `modelParameters`, `usageDetails` (array), `promptName`, `promptVersion`;
  - `userId`, `sessionId`, `tags`, `version`, `environment`, `release`, `startTime`, `endTime`.
- `traces()` returns a collection of `RecordedTrace`, each with `id`, `name`, `root()` and `observations()`.

**F5. Assertions**, named like Laravel's:
- `assertTraced(?Closure $filter = null, ?int $times = null)`;
- `assertNothingTraced()`;
- `assertObservation(string $name, ?Closure $filter = null)`;
- `assertNoObservation(string $name)`;
- `assertObservationCount(int $count, ?ObservationType $type = null)`;
- `assertNoContentSent()`, which passes when no observation has input, output or messages: the PHI guard.

Each assertion fails with a readable dump of the recorded tree.

**F6. Package tests use it too.** The package's own Feature tests run against the same fake, and the opt-in E2e suite (ticket 14) checks that the fake's decoded shape matches the real read-back from `docker/langfuse` for the same scenario. That stops the fake drifting from Langfuse.
