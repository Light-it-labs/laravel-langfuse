# Python generation serialization vs ours

What a **generation's content** looks like when the Langfuse Python SDK v5.0.2 records an LLM call, compared field by field with what `lightit/laravel-langfuse` records for a laravel/ai 1.2.3 step.

## Sources

- **Python, tag `v5.0.2`:**
  - `langfuse/openai.py` (cited as `openai.py:N`)
  - `langfuse/langchain/CallbackHandler.py` (`CB:N`)
  - `langfuse/langchain/utils.py` (`lcutils.py:N`)
  - `langfuse/_client/attributes.py` (`attributes.py:N`)
  - `langfuse/_utils/serializer.py` (`serializer.py:N`)
  - `langfuse/_client/span.py` (`span.py:N`)
- **Langfuse server (`langfuse/langfuse` main):**
  - `packages/shared/src/server/ingestion/types.ts` (`OpenAIResponseUsageSchema`, `OpenAICompletionUsageSchema`)
  - `packages/shared/src/server/otel/OtelIngestionProcessor.ts` (`extractModelParameters`, `sanitizeModelParams`)
  - `worker/src/constants/default-model-prices.json`
- **Ours, at `de80d47`:**
  - `src/Listeners/TraceAgentInvocations.php` (`TAI:N`)
  - `src/Listeners/AgentPayload.php` (`AP:N`)
  - `src/Tracing/SpanEncoder.php` (`SE:N`)
  - `src/Tracing/UsageDetails.php` (`UD:N`)
  - `src/Tracing/Observation.php` (`OB:N`)
- **laravel/ai 1.2.3** (`vendor/laravel/ai/src`):
  - `Gateway/OpenAi/Concerns/{BuildsTextRequests,MapsMessages,MapsTools,HandlesTextSteps,HandlesTextGeneration,ParsesTextResponses}.php`
  - `Gateway/OpenAiCompatible/Concerns/{BuildsTextRequests,PerformsChatCompletionSteps}.php`
  - `Gateway/Concerns/CreatesClient.php`

## Which Python code path is the right yardstick

Python v5.0.2 ships only two LLM integrations: `langfuse.openai` and the LangChain `CallbackHandler`. There is no native Anthropic or Gemini integration in the SDK.

| laravel/ai gateway | Wire API | Python analog |
|---|---|---|
| `OpenAiGateway`, `AzureOpenAiGateway` | Responses API (`POST responses`) | `openai.py`, Responses path (`resource.object == "Responses"`) |
| `OpenAiCompatibleGateway` and its subclasses `GroqGateway`, `MistralGateway`, `DeepSeekGateway`, `OpenRouterGateway` | Chat Completions | `openai.py`, chat path (an OpenAI client with `base_url`) |
| `AnthropicGateway`, `GeminiGateway`, others | Native APIs | No direct analog. The closest is LangChain (`ChatAnthropic`, `ChatGoogleGenerativeAI`) through `CB` |

### Facts about laravel/ai that decide the comparison

- **Instructions travel inside `input`.** The OpenAI gateway sends the instructions as `input[0] = {"role":"system","content":…}`, never as the `instructions` kwarg (`MapsMessages.php:23-28`). Python's `_extract_responses_prompt` therefore takes its `instructions is None` branch (`openai.py:358-359`): the prompt is the raw `input` list.
- **Continuation steps send only the tool results.** With the default `store` (not `false`), every step after the first is a stateful continuation. The body is `previous_response_id` plus `input = [function_call_output…]` only (`BuildsTextRequests.php:38-54`, `HandlesTextSteps.php:82-84`).
- **Some request fields are always added:**
  - `tool_choice` is always `"auto"` when tools are present, unless the agent sets one (`BuildsTextRequests.php:86-95`).
  - `maxTokens` goes out as `max_output_tokens` (`:101-103`).
  - Structured output goes out as `text.format` (`:97-99`).
  - For reasoning models, `include: ["reasoning.encrypted_content"]` is added (`:124-129`).
- **The raw response is only there for non-streamed calls.** Non-streamed steps carry `StepResponse->raw`, the Laravel `Http\Client\Response` (`HandlesTextSteps.php:38`). Streamed steps do not.
  - Streamed OpenAI steps still carry the full `response.completed` output items in `StepResponse->replayBlocks` (`HandlesTextGeneration.php:289-315`).
  - Streamed OpenAI steps set no `reasoning` text.
- **Every gateway call is observable over HTTP.** Each call goes through the `Http` facade (`CreatesClient.php:28`), so Laravel dispatches `Illuminate\Http\Client\Events\RequestSending` (exact request body) and `ResponseReceived` for streamed and non-streamed calls alike.
  - For non-streamed calls, the exact request body is also reachable from the response: `$response->raw->transferStats?->getRequest()->getBody()`.
  - No tool or app code runs between `StartingStep` and the provider call, so the one request sent while a step's generation is open is that step's request.

---

## 1. Generation name

| | |
|---|---|
| **Python** | `openai.py:510-516`: `"OpenAI-generation"`, unless the caller passes `name=` (`"OpenAI-embedding"` for embeddings). LangChain `CB:384-418, 1196`: the runnable name, e.g. `"ChatOpenAI"`, `"ChatAnthropic"`. |
| **Ours** | `TAI:125`: the agent's short class name, e.g. `"SupportAgent"`, which is also the agent observation's name. |
| **Verdict** | **Differs** |
| **Change** | For the OpenAI-shaped gateways (Responses and Chat Completions), name the generation `"OpenAI-generation"`. For Anthropic and Gemini, Python offers only LangChain's class names, so keeping the agent name, or using a provider-based name, is a free choice. This contradicts decision 06 ("Name: the agent's short class name") and needs that decision revisited. |

## 2. Input

### 2a. Responses API (OpenAI, Azure)

| | |
|---|---|
| **Python** | `openai.py:341-381` (`_extract_responses_prompt`).<br>**No tools:** the prompt is `input` as sent.<br>**With tools:** `{"input": [...], "tools": [...], "tool_choice": "auto"}` (`_RESPONSES_PROMPT_FIELDS = ("tools","tool_choice","parallel_tool_calls")`, `openai.py:195`, merged at `:372-379`).<br>`text`, `reasoning`, `include`, `store` and `previous_response_id` are **not** part of the input. Structured output from `responses.create(text=…)` is invisible; only `responses.parse(text_format=Model)` records the schema, as metadata (§6). |
| **Python example, step 0** | `{"input":[{"role":"system","content":"You are…"},{"role":"user","content":[{"type":"input_text","text":"Weather in Paris?"}]}],"tools":[{"type":"function","name":"get_weather","description":"…","strict":true,"parameters":{"type":"object","properties":{…},"required":[…],"additionalProperties":false}}],"tool_choice":"auto"}` |
| **Python example, step 1 (stateful continuation)** | `{"input":[{"type":"function_call_output","call_id":"call_abc","output":"18°C"}],"tools":[…],"tool_choice":"auto"}`. Only the tool output, because that is all laravel/ai sends. |
| **Ours** | `TAI:128-130` and `AP:38-53, 265-292`: a chat transcript rebuilt from `StartingStep->messages`, with `{role:system}` prepended. Every step shows the **full history**.<br>User content is a plain string (`AP:268-272`). Attachments are described, never inlined (`AP:224-242`).<br>Assistant turns are `{role:"assistant",content,tool_calls:[{id,name,arguments:{…}}]}` (`AP:273-280, 297-300`). Tool results are `{role:"tool",tool_call_id,name,content}` (`AP:281-289`).<br>No `tools` and no `tool_choice` on the generation: tool names and descriptions, without parameter schemas, sit in the **agent** observation's `metadata.tools` (`TAI:360`, `AP:180-205`). |
| **Ours, example step 0** | `[{"role":"system","content":"You are…"},{"role":"user","content":"Weather in Paris?"}]` |
| **Ours, example step 1** | `[{"role":"system",…},{"role":"user",…},{"role":"assistant","content":"","tool_calls":[{"id":"fc_1","name":"get_weather","arguments":{"city":"Paris"}}]},{"role":"tool","tool_call_id":"fc_1","name":"get_weather","content":"18°C"}]` |
| **Verdict** | **Differs** in four ways: message shapes, tool definitions on the generation, `tool_choice`, and full history versus what was actually sent on continuations. |
| **Change** | Capture the exact request body:<br>• Listen to `RequestSending` while a step generation is open (works for streams and failures).<br>• Or, non-streamed only, read `$response->raw->transferStats->getRequest()`.<br>Then apply a port of `_extract_responses_prompt`: `input` alone, or `{input, tools, tool_choice, parallel_tool_calls}`, and set it as the generation input (an input update at `StepCompleted`/`StepFailed` is allowed while the observation is open).<br>Base64 `input_image`/`input_file` data URIs in the body must still be replaced by descriptions. Python uploads them as Langfuse media instead (`span.py:695-790`), and decision 06 forbids bytes. |

### 2b. Chat Completions (Groq, Mistral, DeepSeek, OpenRouter, generic OpenAI-compatible)

| | |
|---|---|
| **Python** | `openai.py:384-406` (`_extract_chat_prompt`).<br>**No tools:** the `messages` list as sent. Only `input_audio` parts are rewritten, into media (`openai.py:409-443`).<br>**With tools:** `{"tools":[…],"messages":[…]}`. `tool_choice` is **not** included, and neither is `response_format` (that goes to metadata, §6). |
| **Python example** | `{"tools":[{"type":"function","function":{"name":"get_weather","description":"…","parameters":{…}}}],"messages":[{"role":"system","content":"…"},{"role":"user","content":"Weather in Paris?"},{"role":"assistant","content":null,"tool_calls":[{"id":"call_1","type":"function","function":{"name":"get_weather","arguments":"{\"city\":\"Paris\"}"}}]},{"role":"tool","tool_call_id":"call_1","content":"18°C"}]}` |
| **Ours** | Same transcript builder as 2a. Close to Chat Completions in spirit, but:<br>• tool calls are `{id,name,arguments:{object}}` instead of `{id,type:"function",function:{name,arguments:"<json string>"}}`;<br>• tool messages carry an extra `name`;<br>• no `tools` wrapper. |
| **Verdict** | **Differs**: tool-call shape and missing tool definitions. |
| **Change** | Same as 2a: take the request body (`RequestSending`) and apply a port of `_extract_chat_prompt`. Without the body, at least emit tool calls in OpenAI shape and wrap the messages as `{"tools":[…],"messages":[…]}` when the agent has tools, using `AgentPayload::tools` extended with parameter schemas. |

### 2c. Anthropic and Gemini (no Python analog)

| | |
|---|---|
| **Python (LangChain only)** | `CB:859-891, 1152-1172, 1419-1460`.<br>Messages become `{role, content}` dicts. AI messages add `tool_calls:[{name,args,id,type:"tool_call"}]`, tool messages carry `tool_call_id`, and `additional_kwargs` is kept.<br>Tool definitions are **appended to the input list** as `{"role":"tool","content":{"type":"function","function":{…}}}` (`CB:1165-1172`, `lcutils.py:14-41`). |
| **Ours** | As in 2a. |
| **Verdict** | **Python has no equivalent.** The LangChain shape differs mainly in how tool calls and tool definitions are carried. |
| **Change** | Optional. If one shape is wanted everywhere, the Chat Completions shape from 2b is the one Langfuse's UI renders best. |

## 3. Output

### 3a. Responses API, non-streamed

| | |
|---|---|
| **Python** | `openai.py:941-942, 277-289`: `response.output`, serialized via `model_dump(mode="json")`. A single item is unwrapped to an object; several items stay a list; no items gives `None`.<br>Reasoning items keep `encrypted_content` when it was requested, and laravel/ai requests it for reasoning models. `model_dump` also emits declared fields the API omitted, as `null`. |
| **Python example** | `[{"id":"rs_1","type":"reasoning","summary":[],"encrypted_content":"gAAAA…","content":null,"status":null},{"id":"fc_1","type":"function_call","call_id":"call_abc","name":"get_weather","arguments":"{\"city\":\"Paris\"}","status":"completed"}]`, or for a plain answer `{"id":"msg_1","type":"message","role":"assistant","status":"completed","content":[{"type":"output_text","text":"18°C in Paris","annotations":[],"logprobs":[]}]}` |
| **Ours** | `AP:61-67, 94-115`: the raw response JSON's `output` items with the same unwrap rule, but **`encrypted_content` stripped** (`AP:110`). The fields are the raw JSON's, so there is no `null` padding. |
| **Verdict** | **Same**, except for `encrypted_content` (a deliberate omission) and the null-padding of absent fields, which is invisible in practice. |
| **Change** | None needed. Keep the strip as a documented deviation, or drop it for strict parity. |

### 3b. Responses API, streamed

| | |
|---|---|
| **Python** | `openai.py:755-775`: from the last chunk that carries `response` (`response.completed`), the same `_extract_response_api_completion(output)`. The output is identical to the non-streamed one. |
| **Ours** | `AP:69-83`: there is no raw response, so the output falls back to `text`, or to `{"role":"assistant","reasoning":"","content":…,"tool_calls":[{id,name,arguments}]}`. A streamed OpenAI step has no reasoning text, so `reasoning` is `""` whenever reasoning tokens were reported. |
| **Verdict** | **Differs** |
| **Change** | For OpenAI and Azure steps, build the output from `$response->replayBlocks`, which are exactly `response.completed`'s `output` items (`HandlesTextGeneration.php:310`), with the same unwrap and strip. Gate this on the gateway or driver (`openai`, `azure`), not on shape, because Anthropic and Gemini also fill `replayBlocks`. This also makes non-streamed steps independent of `raw`. |

### 3c. Chat Completions, non-streamed

| | |
|---|---|
| **Python** | `openai.py:944-955, 446-476`: `choices[0].message` reduced to `role`, `function_call`, `tool_calls` and `audio` (each only when set) plus `content`, which is always present and may be `null`. With n>1 it is a list of those. It is **always a dict**, never a bare string. Provider extras such as DeepSeek's `reasoning_content` or `refusal` are dropped. |
| **Python example** | `{"role":"assistant","content":"18°C in Paris"}`, or `{"role":"assistant","tool_calls":[{"id":"call_1","type":"function","function":{"name":"get_weather","arguments":"{\"city\":\"Paris\"}"}}],"content":null}` |
| **Ours** | `AP:69-83`: a **bare string** when there are no tool calls and no reasoning. Otherwise `{"role":"assistant","reasoning":…,"content":…,"tool_calls":[{id,name,arguments:{…}}]}`. |
| **Verdict** | **Differs**: bare string versus message dict, tool-call shape, and an extra `reasoning` key. |
| **Change** | For Chat Completions gateways, read `raw->json()['choices']` and apply a port of `_extract_chat_response`. `raw` is set for non-streamed steps (`PerformsChatCompletionSteps.php:39`). |

### 3d. Chat Completions, streamed

| | |
|---|---|
| **Python** | `openai.py:778-920`: chunks are accumulated.<br>**No tool calls:** a **bare content string** (`get_response_for_chat`, `:887-912`).<br>**With tool calls:** `{"role":"assistant","tool_calls":[{"id","type":"function","function":{"name","arguments":"<concatenated string>"}}],"content"?}`, where `content` appears only when non-null. |
| **Ours** | Same builder as 3c, minus `raw`. |
| **Verdict** | **Same** for plain text. **Differs** for tool calls (shape) and reasoning (an extra key). |
| **Change** | Emit `tool_calls` in OpenAI shape, with arguments `json_encode`d, from `StepResponse->toolCalls`, and drop `reasoning` on this path. |

### 3e. Anthropic and Gemini

| | |
|---|---|
| **Python (LangChain)** | `CB:1293-1312, 1419-1460`: `{"role":"assistant","content":<string or content-block list>,"tool_calls":[{name,args,id,type:"tool_call"}]}`, **always a dict**. Thinking appears only inside Anthropic's content blocks. |
| **Ours** | A bare string, or `{"role":"assistant","reasoning":…,"content":…,"tool_calls":[…]}`. |
| **Verdict** | **Python has no equivalent.** Wrapping as a dict would match LangChain. |
| **Change** | Optional. |

## 4. Model name

| | |
|---|---|
| **Python** | `openai.py:561`: starts with the requested `kwargs["model"]`. The success update sets the responded `response.model` (`:929`, `:1313`). Streams use the last chunk's model (`:765`, `:785`). On error the requested model stays (`:1327`).<br>LangChain: `ls_model_name` (requested, `CB:1263-1283, 1763`), overwritten by `llm_output.model_name` when present (`CB:1315`). |
| **Ours** | `TAI:136` sets the requested `StartingStep->model`. `TAI:163` sets `meta->model ?? requested`; `meta->model` is the response's `model` for streams too (`HandlesTextGeneration.php:307`). On failure the requested model stays. |
| **Verdict** | **Same** |
| **Change** | None |

## 5. Model parameters

| | |
|---|---|
| **Python, both OpenAI paths** | `openai.py:574-663`. **Always present, with defaults:**<br>• `temperature` (default `1`)<br>• `max_tokens` (default `float("inf")`, serialized as `"Infinity"`, `serializer.py:87-88`)<br>• `top_p` (`1`)<br>• `frequency_penalty` (`0`)<br>• `presence_penalty` (`0`)<br>**Conditional:**<br>• `max_completion_tokens` replaces `max_tokens` when given (`:648-650`)<br>• `n` when >1<br>• `seed`<br>• `service_tier` from the request<br>**Reasoning-model flattening** (`:479-506`):<br>• Responses: `reasoning.effort` → `reasoning_effort`, `reasoning.summary` → `reasoning_summary`, `text.verbosity` → `verbosity`, plus `max_output_tokens`, which **removes** `max_tokens` (`:662-663`)<br>• Chat: top-level `reasoning_effort` and `verbosity`<br>**After the response:** its `service_tier` overrides the parameter (`_merge_service_tier_into_model_parameters`, `:976-989`, used at `:1319`, `:1055`). Every OpenAI call therefore records e.g. `"service_tier":"default"`.<br>**Never recorded:** `tool_choice`, `text.format`, `include`, `store`, `stream`. |
| **Python example** (laravel/ai OpenAI agent with `#[MaxTokens(1000)]`, `#[Temperature(0.2)]` and provider option `reasoning.effort=low`) | `{"temperature":0.2,"top_p":1,"frequency_penalty":0,"presence_penalty":0,"reasoning_effort":"low","max_output_tokens":1000,"service_tier":"default"}` |
| **Python example** (same agent on Groq, Chat Completions) | `{"temperature":0.2,"max_tokens":1000,"top_p":1,"frequency_penalty":0,"presence_penalty":0}` |
| **Python, LangChain** | `CB:1231-1261`: only the non-null values among temperature, max_tokens, max_completion_tokens, top_p, frequency_penalty, presence_penalty, request_timeout, decoding_method, min_new_tokens, max_new_tokens and stop_sequences. No defaults. |
| **Ours** | `AP:120-172`: non-null values of:<br>• `max_tokens` (from `maxTokens`, whatever the wire name)<br>• `temperature`, `top_p`<br>• **`max_steps`** and **`tool_choice`**, which Python never records<br>• **every provider-option key passed through** (`store`, `include`, `prompt_cache_key`, `service_tier`, `metadata`, …), with `reasoning` and `text` flattened like Python. A `text` without `verbosity` stays nested and is sanitized to a JSON string by the server.<br>No defaults. Nothing is taken from the response. `null` when nothing is set. |
| **Ours, example** (same agent) | `{"max_tokens":1000,"temperature":0.2,"max_steps":10,"reasoning_effort":"low"}` (`max_steps` only when the agent sets it) |
| **Verdict** | **Differs** in five ways: default keys, `max_output_tokens` naming on Responses, `max_steps`/`tool_choice` extras, provider-option pass-through, and the missing response `service_tier`.<br>The missing response `service_tier` has a **cost impact**: Langfuse's default price tiers for `gpt-5*`, `o3` and similar select "Flex" or "Fast mode" by `model_parameters.service_tier` (`default-model-prices.json`, e.g. gpt-5 tier conditions `{source: model_parameters, key: service_tier, in: [flex]}`), so our flex or priority calls are priced at Standard. |
| **Change** | Port `_get_langfuse_data_from_kwargs`'s parameter block, fed with the **request body** captured as in §2 (`max_output_tokens` versus `max_tokens` then falls out naturally). Drop `max_steps`, `tool_choice` and the pass-through. Merge `service_tier` from the response: `raw->json()['service_tier']` for non-streamed calls. For streams `service_tier` is not exposed by laravel/ai; the request's `service_tier` (if any) is the best available, otherwise propose upstream that `Meta` carry it. For Anthropic and Gemini there is no Python analog; follow LangChain (no defaults). |

## 6. Metadata the integration adds

| | |
|---|---|
| **Python, OpenAI non-streamed** | Only the caller's `metadata=` kwarg plus structured output: `response_format` (Chat) or `text_format` (Responses `.parse`) serialized, the Pydantic class as its JSON schema (`openai.py:196, 250-274, 307`). Responses `create(text={format…})` adds **nothing**. With none of these there are **no metadata attributes at all**. |
| **Python, Chat streamed** | `{"finish_reason":"stop"}`: the raw provider value from the last chunk (`openai.py:918`). |
| **Python, Responses streamed** | Every top-level field of the final `response` except `created_at`, `model`, `output`, `usage` and `text` (`openai.py:768-770`): `id`, `object`, `status`, `error`, `incomplete_details`, `instructions`, `max_output_tokens`, `parallel_tool_calls`, `previous_response_id`, `reasoning`, `service_tier`, `store`, `temperature`, `tool_choice`, `tools`, `top_p`, `truncation`, `user`, `metadata`, `background`, `prompt_cache_key`, `safety_identifier`, … Example: `metadata.id="resp_68…"`, `metadata.status="completed"`, `metadata.previous_response_id="resp_67…"`. |
| **Python, LangChain** | Tags plus the run's metadata (`ls_provider`, `ls_model_name`, `ls_temperature`, …) with `langfuse_*` keys stripped (`CB:502-523, 1401-1417`). |
| **Python, serialization** | One attribute per key, `langfuse.observation.metadata.<key>`, each value JSON-encoded, strings included (`attributes.py:164-213`). |
| **Ours** | `TAI:131-135, 162, 203`: `step`, `provider`, `invocation_id`, `finish_reason` (laravel/ai's normalized enum: `stop`, `tool_calls`, `length`, …) and `failed_over`, on every provider and both modes. Serialized the same way (`SE:48-50`). |
| **Verdict** | **Differs.** Python has no equivalent of our keys. Python records structured-output schemas (Chat) and response fields (streamed Responses), which we don't. |
| **Change** | For parity:<br>• Chat Completions with a schema: add `response_format` from the request body.<br>• Streamed Chat: keep only `finish_reason`, ideally the raw provider value.<br>• Streamed Responses: add the response fields. laravel/ai doesn't expose them for streams; only `id` (`continuationToken`) and `model` survive, so this needs an upstream change or the `ResponseReceived` body, which is unavailable for streams.<br>Whether to keep `step`, `provider`, `invocation_id` and `failed_over` is a product call, because Python has no equivalent; they cost nothing visually beyond the metadata panel. |

## 7. Usage details

| | |
|---|---|
| **Python, OpenAI** | `openai.py:710-740, 971, 704`: the provider's usage object is sent **verbatim, nested**: `{"input_tokens":1200,"input_tokens_details":{"cached_tokens":1024},"output_tokens":300,"output_tokens_details":{"reasoning_tokens":256},"total_tokens":1500}`.<br>The **server** flattens it (`types.ts` `OpenAIResponseUsageSchema` / `OpenAICompletionUsageSchema`): `input_<detail>` and `output_<detail>` keys, subtracted from `input` and `output`; `total` kept; **zeros kept**; unknown numeric keys kept.<br>Stored: `{"input":176,"input_cached_tokens":1024,"output":44,"output_reasoning_tokens":256,"total":1500}`.<br>Chat Completions gives the same with `prompt_tokens_details` and `completion_tokens_details` (`input_cached_tokens`, `input_audio_tokens`, `output_reasoning_tokens`, `output_audio_tokens`, `output_accepted_prediction_tokens`, `output_rejected_prediction_tokens`). Azure's `cache_write_tokens` becomes `input_cache_write_tokens`. |
| **Python, LangChain** | `CB:1499-1694`: `usage_metadata` is mapped client-side to `input`, `output` and `total`; `input_token_details.*` becomes `input_<k>` (subtracted) and `output_token_details.*` becomes `output_<k>` (subtracted). Zeros are kept when present.<br>Example (Anthropic): `{"input":176,"input_cache_read":1024,"input_cache_creation":0,"output":300,"total":1500}`. |
| **Ours** | `UD:21-36`, `TAI:158, 164`: `{"input":176,"input_cache_read":1024,"input_cache_creation":…,"output":44,"output_reasoning":256}`. **Zeros omitted**, **no `total`**. |
| **Verdict** | **Differs in naming.** Our keys are LangChain's, not the OpenAI integration's. Prices are identical: OpenAI model definitions list both aliases (`input_cached_tokens` and `input_cache_read`, `output_reasoning_tokens` and `output_reasoning`). Zero buckets and an explicit `total` show in Python's usage tooltip and not in ours. |
| **Change** | For the OpenAI and Chat Completions gateways, send `raw->json()['usage']` verbatim (non-streamed), or rebuild the nested OpenAI shape from `TextUsage` (streamed): `input_tokens`, `output_tokens`, `total_tokens`, `input_tokens_details.cached_tokens` (plus `cache_write_tokens` when set), `output_tokens_details.reasoning_tokens`, including zeros. The server then produces Python's keys. For Anthropic and Gemini, LangChain's keys (ours) plus `total` and zeros-as-reported would match LangChain. This reverses decision 09's "no total, omit zeros". |

## 8. Cost details

| | |
|---|---|
| **Python** | Success: `_parse_cost` (`openai.py:743-752`) sends `{"total": usage.cost}` **only** when the usage has a float `cost`, which is OpenRouter's usage accounting; otherwise nothing. Error: `{"input":0,"output":0,"total":0}` (`openai.py:1332`); LangChain errors send `{"total":0}` (`CB:1359`). |
| **Ours** | Never sent. There is no `cost_details` field on `Observation` (`OB:81-94`) and no attribute in `SpanEncoder`. |
| **Verdict** | **Differs.** OpenRouter generations get no cost in ours, because Langfuse has no OpenRouter price definitions. Failed generations show an empty cost instead of $0. |
| **Change** | Add `costDetails` to `Observation::update` and `SpanEncoder` (`langfuse.observation.cost_details`, JSON, as `attributes.py:144`). On success, for OpenRouter, read `raw->json()['usage']['cost']`; OpenRouter only returns it when `usage: {include: true}` is requested. On `StepFailed`, send `{"input":0,"output":0,"total":0}`. |

## 9. completion_start_time

| | |
|---|---|
| **Python** | Streams only: the timestamp of the **first chunk** yielded by the OpenAI SDK (`openai.py:1108-1109, 1170-1171, 1470-1471, 1544-1545`), passed in the final update (`:691`). For Responses the first chunk is `response.created`, not the first text token. Non-streamed: not set. LangChain: the first `on_llm_new_token` (`CB:169-189`). Serialized as a quoted ISO-8601 JSON string (`attributes.py:145-147`). |
| **Ours** | Never set (decision 11, S4). The encoder supports it (`SE:67-69`). |
| **Verdict** | **Differs** for streams. **Same** for non-streamed calls. |
| **Change** | While a streamed step's generation is open, listen to `Illuminate\Http\Client\Events\ResponseReceived` (dispatched for laravel/ai's `Http` client, including `stream => true` requests) and stamp `completion_start_time = now()` once. For SSE, response headers arrive with or just before the first event, so this matches Python's "first chunk" closely for Responses (`response.created`) and Chat (role delta). This needs a probe to confirm the gap is milliseconds. No upstream change is needed. |

## 10. Errors (level, status_message)

| | |
|---|---|
| **Python** | `openai.py:1325-1333`: `level="ERROR"`, `status_message=str(ex)` (e.g. `"Error code: 429 - {'error': {...}}"`), `model` = requested, `cost_details` zeros, OTel status ERROR (`span.py:808-809`). LangChain: `level` ERROR (DEFAULT for control-flow exceptions), `status_message=str(error)`, `cost_details={"total":0}`. |
| **Ours** | `TAI:175-192`, `OB:134-140`, `SE:32-35, 83-84`: `level` ERROR, `status_message` = the laravel/ai exception's message (e.g. `"OpenAI Error: [rate_limit_exceeded] …"`), OTel status ERROR. No cost. Failover adds `metadata.failed_over=true`. |
| **Verdict** | **Same**, except zero `cost_details` (§8) and the message text, which is laravel/ai's rather than the OpenAI SDK's. That difference cannot be closed and doesn't matter. |
| **Change** | Add the zero `cost_details` on `StepFailed`. |

## 11. Tool-call representation, summary

| Path | Python | Ours |
|---|---|---|
| Responses output | Raw `function_call` item `{id:"fc_…",type:"function_call",call_id:"call_…",name,arguments:"<json string>",status}` | Same when non-streamed (raw). For streams, `{id,name,arguments:{obj}}` inside `tool_calls` |
| Responses input (history) | Raw replayed `function_call` items and `function_call_output` items, when stateless or on step 0 history | `{role:"assistant",tool_calls:[{id,name,arguments:{obj}}]}` and `{role:"tool",tool_call_id,name,content}` |
| Chat output and input | `{id,type:"function",function:{name,arguments:"<json string>"}}` | `{id,name,arguments:{obj}}` |
| LangChain | `{name,args:{obj},id,type:"tool_call"}` | `{id,name,arguments:{obj}}` |
| Tool definitions | On the **generation** input (`tools` key, or appended `role:"tool"` messages in LangChain) | On the **agent** observation's `metadata.tools` (name and description only); the server moves them into the agent's input |

Our tool-call shape matches none of Python's.

## 12. Serialization details (attributes.py versus SpanEncoder)

| Field | Python | Ours | Verdict |
|---|---|---|---|
| input/output | A string goes as-is; anything else is `json.dumps` with default separators and ASCII escaping (`attributes.py:157-161`) | A string goes as-is; anything else is compact JSON with unescaped unicode (`SE:92-106`) | Same once the server parses it |
| model.parameters, usage_details, cost_details | JSON string | JSON string (cost not sent) | Same, cost aside |
| metadata | One attribute per key, every value JSON-encoded, `None` skipped | Same (`SE:48-50`, `OB:109-112`) | Same |
| completion_start_time | `"\"2026-10-16T12:00:00.123456Z\""` | Same format when set | Same |
| level | Attribute only when set | Omitted for DEFAULT (`SE:32-34`) | Same |

---

## Prioritized differences a user would notice comparing a Python trace and ours in the Langfuse UI

1. **Generation input on continuation steps.** For OpenAI and Azure (stateful by default), Python shows only what was sent: `function_call_output` items plus `tools` and `tool_choice`. Ours shows the full rebuilt conversation on every step, and every message shape differs: user `content` as a string versus `input_text` parts, tool calls, and tool results (§2a).
2. **Tool definitions.** Python puts `tools` (full JSON schemas) and `tool_choice` in each generation's input, so the UI renders a tools section on the generation. Ours has none on generations; only names and descriptions appear on the agent observation (§2, §11).
3. **Model parameters.** Python always shows `temperature:1`, `max_tokens:"Infinity"`, `top_p:1`, `frequency_penalty:0`, `presence_penalty:0`. Responses calls show `max_output_tokens` instead of `max_tokens`. Every call shows the response's `service_tier`. Ours shows only explicit values, under laravel/ai names, plus `max_steps`, `tool_choice` and raw provider options. The missing `service_tier` also **mis-prices flex and priority calls** (§5).
4. **Usage keys.** Python's OpenAI usage reads `input_cached_tokens`, `output_reasoning_tokens` and `total`, with zeros shown. Ours reads `input_cache_read` and `output_reasoning`, with no `total` key and zeros hidden. The cost is the same (§7).
5. **Streamed OpenAI output.** Python shows the same `output` items (reasoning and message items) as non-streamed. Ours degrades to text, or an `{role, reasoning:"", content, tool_calls}` dict. Fixable from `replayBlocks` (§3b).
6. **Generation name.** `OpenAI-generation` versus the agent class name (§1).
7. **Plain-text output for Chat Completions providers.** Python shows `{"role":"assistant","content":…}`; ours shows a bare string. Tool calls are `{type:"function",function:{arguments:"…"}}` versus `{name,arguments:{}}` (§3c/3d, §11).
8. **completion_start_time (time to first token)** is shown for Python streams and absent in ours (§9).
9. **Metadata.** Python non-streamed generations have none. Streamed Responses carry the response fields (`id`, `status`, `previous_response_id`, …), and streamed Chat carries `finish_reason`. Ours always has `step`, `provider`, `invocation_id` and `finish_reason` (§6).
10. **Cost on errors and on OpenRouter.** Python shows $0 on failed generations and OpenRouter's reported cost. Ours shows no cost in both cases (§8, §10).
11. **Reasoning `encrypted_content`.** Python shows the blob in reasoning items; ours strips it, deliberately (§3a).
12. **Attachments.** Python uploads base64 images and files as Langfuse media and renders them inline; ours lists type, name, mime and size only (decision 06; §2a).

### Enablers in laravel/ai (no upstream change needed)

- `Illuminate\Http\Client\Events\RequestSending` gives the exact body of each step's request, streamed or not, including failed requests. It enables items 1, 2, 3 and the Chat `response_format` metadata.
- `Illuminate\Http\Client\Events\ResponseReceived` gives a first-byte timestamp for streams. It enables item 8.
- `StepResponse->raw` (non-streamed) gives the response's `service_tier`, OpenAI usage verbatim, OpenRouter `usage.cost` and Chat `choices[0].message`. It enables items 3, 4, 7 and 10.
- `StepResponse->replayBlocks` holds the Responses output items, streamed or not. It enables item 5.

### Gaps that need laravel/ai upstream

- The streamed Responses `service_tier` and the other response fields (item 9, and item 3's response-side tier for streams).
