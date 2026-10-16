<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Responses\Data\ToolCall;
use stdClass;
use Throwable;

/**
 * @internal What a step's generation carries, shaped as the Python SDK's OpenAI integration
 * records an OpenAI call (`langfuse/openai.py`): the request it sent, its model parameters with the
 * defaults it assumes, and its response. Native APIs, which Python has no integration for, keep
 * their own request body, with LangChain's parameters and tool calls.
 */
final class GenerationPayload
{
    private const array RESPONSES_PROMPT_FIELDS = ['tools', 'tool_choice', 'parallel_tool_calls'];

    private const array CHAT_PROMPT_FIELDS = ['functions', 'function_call', 'tools'];

    private const array LANGCHAIN_PARAMETERS = [
        'temperature', 'max_tokens', 'max_completion_tokens', 'top_p', 'frequency_penalty', 'presence_penalty',
        'request_timeout', 'decoding_method', 'min_new_tokens', 'max_new_tokens', 'stop_sequences',
    ];

    public static function name(string $driver): string
    {
        $provider = match ($driver) {
            'openai', 'azure', 'openai-compatible' => 'OpenAI',
            'xai' => 'xAI',
            'deepseek' => 'DeepSeek',
            'openrouter' => 'OpenRouter',
            default => Str::studly($driver),
        };

        return $provider.'-generation';
    }

    /**
     * The JSON body of the request laravel/ai sent for a step, recognised by the model it names:
     * every text gateway puts the requested model in its body.
     *
     * @return array<array-key, mixed>|null
     */
    public static function requestBody(Request $request, string $model): array|null
    {
        if (strtoupper($request->method()) !== 'POST') {
            return null;
        }

        try {
            $body = self::arrays(json_decode($request->body(), flags: JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }

        return is_array($body) && ($body['model'] ?? null) === $model ? $body : null;
    }

    /**
     * Decoded objects become arrays, except empty ones, which would otherwise be re-encoded as `[]`
     * rather than the `{}` that was sent.
     */
    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            if ($properties === []) {
                return $value;
            }

            $value = $properties;
        }

        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }

    /**
     * What laravel/ai would send for a step, for a step whose request was never seen, such as a
     * faked agent's.
     *
     * @return array<array-key, mixed>
     */
    public static function bodyFromOptions(WireApi $api, TextGenerationOptions|null $options, TextProvider $provider): array
    {
        if ($options === null) {
            return [];
        }

        try {
            $providerOptions = $api === WireApi::Native ? [] : $options->providerOptions(
                $api === WireApi::Responses ? $provider->driver() : $provider->name(),
            );
        } catch (Throwable) {
            $providerOptions = [];
        }

        return array_filter([
            $api === WireApi::Responses ? 'max_output_tokens' : 'max_tokens' => $options->maxTokens,
            'temperature' => $options->temperature,
            'top_p' => $options->topP,
        ], static fn (mixed $value): bool => $value !== null) + ($providerOptions ?? []);
    }

    /**
     * The prompt as Python records it: for the Responses API `_extract_responses_prompt`, for Chat
     * Completions `_extract_chat_prompt`, and the body itself for native APIs. File bytes are
     * described rather than sent, as they are everywhere else in a trace.
     *
     * @param array<array-key, mixed> $body
     */
    public static function input(WireApi $api, array $body): mixed
    {
        $body = self::withoutFileBytes($body);

        return match ($api) {
            WireApi::Responses => self::responsesPrompt($body),
            WireApi::ChatCompletions => self::chatPrompt($body),
            WireApi::Native => $body,
        };
    }

    /**
     * Python's `_get_langfuse_data_from_kwargs` for OpenAI-shaped calls, defaults included; for
     * native calls, LangChain's set parameters only.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<string, mixed>
     */
    public static function modelParameters(WireApi $api, array $body): array
    {
        if ($api === WireApi::Native) {
            $config = is_array($body['generation_config'] ?? null) ? $body['generation_config'] : [];
            $parameters = [];

            foreach (self::LANGCHAIN_PARAMETERS as $key) {
                $value = $body[$key] ?? $config[$key] ?? null;

                if ($value !== null) {
                    $parameters[$key] = $value;
                }
            }

            return $parameters;
        }

        $parameters = [
            'temperature' => $body['temperature'] ?? 1,
            'max_tokens' => $body['max_tokens'] ?? 'Infinity',
            'top_p' => $body['top_p'] ?? 1,
            'frequency_penalty' => $body['frequency_penalty'] ?? 0,
            'presence_penalty' => $body['presence_penalty'] ?? 0,
        ];

        if (isset($body['max_completion_tokens'])) {
            unset($parameters['max_tokens']);
            $parameters['max_completion_tokens'] = $body['max_completion_tokens'];
        }

        if (is_int($body['n'] ?? null) && $body['n'] > 1) {
            $parameters['n'] = $body['n'];
        }

        foreach (['seed', 'service_tier'] as $key) {
            if (isset($body[$key])) {
                $parameters[$key] = $body[$key];
            }
        }

        $reasoning = is_array($body['reasoning'] ?? null) ? $body['reasoning'] : [];
        $text = is_array($body['text'] ?? null) ? $body['text'] : [];

        $candidates = $api === WireApi::Responses
            ? [
                'reasoning_effort' => $reasoning['effort'] ?? null,
                'reasoning_summary' => $reasoning['summary'] ?? null,
                'verbosity' => $text['verbosity'] ?? null,
                'max_output_tokens' => $body['max_output_tokens'] ?? null,
            ]
            : [
                'reasoning_effort' => $body['reasoning_effort'] ?? null,
                'verbosity' => $body['verbosity'] ?? null,
            ];

        $parameters = [...$parameters, ...array_filter($candidates, static fn (mixed $value): bool => $value !== null)];

        if (array_key_exists('max_output_tokens', $parameters)) {
            unset($parameters['max_tokens']);
        }

        return $parameters;
    }

    /**
     * Python records a Chat Completions call's structured-output schema as metadata; a Responses
     * call made with `create(text=…)`, which is how laravel/ai sends one, adds nothing.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<string, mixed>|null
     */
    public static function requestMetadata(WireApi $api, array $body): array|null
    {
        return $api === WireApi::ChatCompletions && isset($body['response_format'])
            ? ['response_format' => $body['response_format']]
            : null;
    }

    /**
     * The tier that served the call, which Python takes from the response over the requested one,
     * and which Langfuse prices flex and priority calls by. Only a non-streamed step keeps its
     * response.
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>|null The parameters to record, or null when nothing changed.
     */
    public static function withServiceTier(WireApi $api, array $parameters, StepResponse $response): array|null
    {
        $tier = $api->isOpenAi() ? self::responseJson($response)['service_tier'] ?? null : null;

        return is_string($tier) && $tier !== '' ? [...$parameters, 'service_tier' => $tier] : null;
    }

    /**
     * @return string|array<array-key, mixed>|null
     */
    public static function output(WireApi $api, StepResponse $response): string|array|null
    {
        return match ($api) {
            WireApi::Responses => self::responsesOutput($response) ?? self::assembledChatOutput($response),
            WireApi::ChatCompletions => self::chatOutput($response) ?? self::assembledChatOutput($response),
            WireApi::Native => self::nativeOutput($response),
        };
    }

    /**
     * Python adds the provider's finish reason to a streamed Chat Completions call, and nothing to
     * any other.
     *
     * @return array<string, mixed>|null
     */
    public static function responseMetadata(WireApi $api, StepResponse $response, bool $streamed): array|null
    {
        return $api === WireApi::ChatCompletions && $streamed
            ? ['finish_reason' => $response->finishReason->value]
            : null;
    }

    /**
     * The cost a provider reports itself, as OpenRouter does in its usage; Langfuse prices every
     * other call from the usage.
     *
     * @return array<string, float>|null
     */
    public static function reportedCost(WireApi $api, StepResponse $response): array|null
    {
        $usage = $api->isOpenAi() ? self::responseJson($response)['usage'] ?? null : null;
        $cost = is_array($usage) ? $usage['cost'] ?? null : null;

        return is_float($cost) ? ['total' => $cost] : null;
    }

    /**
     * Python's OpenAI integration records a failed call at no cost; LangChain does the same with
     * only a total.
     *
     * @return array<string, float>
     */
    public static function failureCost(WireApi $api): array
    {
        return $api->isOpenAi() ? ['input' => 0.0, 'output' => 0.0, 'total' => 0.0] : ['total' => 0.0];
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function responsesPrompt(array $body): mixed
    {
        $fields = self::presentFields($body, self::RESPONSES_PROMPT_FIELDS);
        $input = $body['input'] ?? null;
        $instructions = $body['instructions'] ?? null;

        $prompt = match (true) {
            $instructions === null => $input,
            $input === null => ['instructions' => $instructions],
            is_string($input) => [['role' => 'system', 'content' => $instructions], ['role' => 'user', 'content' => $input]],
            is_array($input) && array_is_list($input) => [['role' => 'system', 'content' => $instructions], ...$input],
            default => ['instructions' => $instructions, 'input' => $input],
        };

        if ($fields === []) {
            return $prompt;
        }

        if (is_array($prompt) && ! array_is_list($prompt) && array_diff(array_keys($prompt), ['instructions', 'input']) === []) {
            return [...$prompt, ...$fields];
        }

        return $prompt === null ? $fields : ['input' => $prompt, ...$fields];
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function chatPrompt(array $body): mixed
    {
        $fields = self::presentFields($body, self::CHAT_PROMPT_FIELDS);
        $messages = $body['messages'] ?? [];

        return $fields === [] ? $messages : [...$fields, 'messages' => $messages];
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    private static function presentFields(array $body, array $keys): array
    {
        $fields = [];

        foreach ($keys as $key) {
            if (isset($body[$key])) {
                $fields[$key] = $body[$key];
            }
        }

        return $fields;
    }

    /**
     * The `output` items of a Responses call, streamed or not, as Python records them, less the
     * encrypted reasoning laravel/ai asks for to carry state between steps. Null when the step kept
     * none, as a faked one doesn't.
     *
     * @return array<array-key, mixed>|null
     */
    private static function responsesOutput(StepResponse $response): array|null
    {
        $items = $response->replayBlocks;

        if ($items === []) {
            $output = self::responseJson($response)['output'] ?? null;
            $items = is_array($output) ? $output : [];
        }

        $items = array_values(array_map(
            static fn (array $item): array => array_diff_key($item, ['encrypted_content' => true]),
            array_filter($items, is_array(...)),
        ));

        return match (count($items)) {
            0 => null,
            1 => $items[0],
            default => $items,
        };
    }

    /**
     * Python's `_extract_chat_response` over a non-streamed call's choices.
     *
     * @return array<array-key, mixed>|null
     */
    private static function chatOutput(StepResponse $response): array|null
    {
        $choices = self::responseJson($response)['choices'] ?? null;

        if (! is_array($choices) || $choices === []) {
            return null;
        }

        $messages = array_map(static function (mixed $choice): array {
            $message = is_array($choice) && is_array($choice['message'] ?? null) ? $choice['message'] : [];

            return [
                'role' => $message['role'] ?? null,
                ...self::presentFields($message, ['function_call', 'tool_calls']),
                'content' => $message['content'] ?? null,
            ];
        }, array_values($choices));

        return count($messages) === 1 ? $messages[0] : $messages;
    }

    /**
     * Python's output for a streamed Chat Completions call, assembled from its chunks: the text
     * alone, or the assistant turn when it called tools.
     *
     * @return string|array<string, mixed>|null
     */
    private static function assembledChatOutput(StepResponse $response): string|array|null
    {
        $content = $response->text === '' ? null : $response->text;

        if ($response->toolCalls === []) {
            return $content;
        }

        return array_filter([
            'role' => 'assistant',
            'tool_calls' => array_map(static fn (ToolCall $call): array => [
                'id' => $call->id,
                'type' => 'function',
                'function' => ['name' => $call->name, 'arguments' => self::json($call->arguments)],
            ], $response->toolCalls),
            'content' => $content,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The text alone, or the assistant turn with LangChain's tool calls and, whenever the model
     * reasoned, its reasoning: the text when the provider returned it, empty when it only reported
     * the tokens.
     *
     * @return string|array<string, mixed>
     */
    private static function nativeOutput(StepResponse $response): string|array
    {
        $reasoned = $response->reasoning !== '' || ($response->usage->reasoningTokens ?? 0) > 0;

        if ($response->toolCalls === [] && ! $reasoned) {
            return $response->text;
        }

        return array_filter([
            'role' => 'assistant',
            'reasoning' => $reasoned ? $response->reasoning : null,
            'content' => $response->text,
            'tool_calls' => $response->toolCalls === [] ? null : array_map(static fn (ToolCall $call): array => [
                'name' => $call->name,
                'args' => $call->arguments,
                'id' => $call->id,
                'type' => 'tool_call',
            ], $response->toolCalls),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function responseJson(StepResponse $response): array
    {
        try {
            $data = $response->raw?->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function json(array $arguments): string
    {
        return (string) json_encode($arguments === [] ? new stdClass() : $arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Replaces every inlined file with a description of it: data URIs (OpenAI and its compatibles),
     * base64 sources (Anthropic), inline data beside a MIME type (Gemini) and image lists (Ollama).
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function withoutFileBytes(array $value): array
    {
        $mime = $value['media_type'] ?? $value['mime_type'] ?? $value['mimeType'] ?? null;

        foreach ($value as $key => $item) {
            $value[$key] = match (true) {
                is_array($item) && $key === 'images' && array_is_list($item) => array_map(
                    static fn (mixed $image): mixed => is_string($image) ? self::described(null, $image) : $image,
                    $item,
                ),
                is_array($item) => self::withoutFileBytes($item),
                is_string($item) && preg_match('/^data:([^;,]*)[^,]*;base64,/', $item, $match) === 1 => self::described(
                    $match[1] === '' ? null : $match[1],
                    substr($item, strlen($match[0])),
                ),
                is_string($item) && $key === 'data' && (is_string($mime) || ($value['type'] ?? null) === 'base64') => self::described(
                    is_string($mime) ? $mime : null,
                    $item,
                ),
                default => $item,
            };
        }

        return $value;
    }

    private static function described(string|null $mime, string $base64): string
    {
        $bytes = intdiv(strlen(rtrim($base64, '=')) * 3, 4);

        return sprintf('[%s, %d bytes]', $mime ?? 'file', $bytes);
    }
}
