<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

/**
 * The span attribute keys Langfuse's OTLP receiver reads, matching the Python SDK v5. Anything
 * outside this set still arrives, but lands as opaque metadata rather than populating the trace,
 * generation, usage or cost views.
 */
final readonly class LangfuseAttributes
{
    public const OBSERVATION_TYPE = 'langfuse.observation.type';

    public const OBSERVATION_LEVEL = 'langfuse.observation.level';

    public const OBSERVATION_INPUT = 'langfuse.observation.input';

    public const OBSERVATION_OUTPUT = 'langfuse.observation.output';

    public const OBSERVATION_STATUS_MESSAGE = 'langfuse.observation.status_message';

    /**
     * One attribute per top-level key, each value JSON-encoded, as the Python SDK v5 sends it.
     * Langfuse decodes these for any scope, so a string stays a string. A single JSON object under
     * `langfuse.observation.metadata` would read back with dotted keys, but Langfuse JSON-parses
     * its string leaves, so "00123" would come back as the number 123.
     */
    public const OBSERVATION_METADATA_PREFIX = 'langfuse.observation.metadata.';

    /**
     * Metadata that isn't a map (a list, a string, a number) goes whole under the bare key.
     */
    public const OBSERVATION_METADATA = 'langfuse.observation.metadata';

    public const OBSERVATION_MODEL_NAME = 'langfuse.observation.model.name';

    public const OBSERVATION_MODEL_PARAMETERS = 'langfuse.observation.model.parameters';

    public const OBSERVATION_USAGE_DETAILS = 'langfuse.observation.usage_details';

    public const OBSERVATION_COST_DETAILS = 'langfuse.observation.cost_details';

    public const OBSERVATION_COMPLETION_START_TIME = 'langfuse.observation.completion_start_time';

    public const OBSERVATION_PROMPT_NAME = 'langfuse.observation.prompt.name';

    public const OBSERVATION_PROMPT_VERSION = 'langfuse.observation.prompt.version';

    public const VERSION = 'langfuse.version';

    public const RELEASE = 'langfuse.release';

    public const ENVIRONMENT = 'langfuse.environment';

    public const TRACE_NAME = 'langfuse.trace.name';

    public const TRACE_TAGS = 'langfuse.trace.tags';

    public const TRACE_PUBLIC = 'langfuse.trace.public';

    public const TRACE_METADATA_PREFIX = 'langfuse.trace.metadata.';

    /**
     * Makes an observation placed with an explicit trace id the root of its trace, even under a
     * parent Langfuse may never receive.
     */
    public const AS_ROOT = 'langfuse.internal.as_root';

    /**
     * The topmost observation this app exports for its part of the trace.
     */
    public const IS_APP_ROOT = 'langfuse.internal.is_app_root';

    public const USER_ID = 'user.id';

    public const SESSION_ID = 'session.id';
}
