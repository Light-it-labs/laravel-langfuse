<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Prompts\ChatPrompt;

function supportChat(): ChatPrompt
{
    return new ChatPrompt('test_prompt', 1, [
        ['type' => 'message', 'role' => 'system', 'content' => 'You are a {{role}} assistant'],
        ['type' => 'placeholder', 'name' => 'examples'],
        ['type' => 'message', 'role' => 'user', 'content' => 'Help me with {{task}}'],
    ]);
}

// Ported from the Python SDK's tests/unit/test_prompt.py::test_compile_with_placeholders; a null
// expectation is an unresolved placeholder.
describe('compiling a chat prompt as the Python SDK does', function (): void {
    it('compiles', function (array $variables, int $count, array $contents): void {
        $compiled = supportChat()->compile(...$variables);

        expect($compiled)->toHaveCount($count);

        foreach ($contents as $index => $content) {
            $content === null
                ? expect($compiled[$index])->toBe(['type' => 'placeholder', 'name' => 'examples'])
                : expect($compiled[$index]['content'])->toBe($content);
        }
    })->with([
        'variables only' => [['role' => 'helpful', 'task' => 'coding'], 3, ['You are a helpful assistant', null, 'Help me with coding']],
        'nothing' => [[], 3, ['You are a {{role}} assistant', null, 'Help me with {{task}}']],
        'placeholder only' => [
            ['examples' => [['role' => 'user', 'content' => 'Example question'], ['role' => 'assistant', 'content' => 'Example answer']]],
            4,
            ['You are a {{role}} assistant', 'Example question', 'Example answer', 'Help me with {{task}}'],
        ],
        'variables inside placeholder messages' => [
            ['role' => 'helpful', 'task' => 'coding', 'examples' => [['role' => 'user', 'content' => 'Show me {{task}}'], ['role' => 'assistant', 'content' => "Here's {{task}}"]]],
            4,
            ['You are a helpful assistant', 'Show me coding', "Here's coding", 'Help me with coding'],
        ],
        'an unused placeholder' => [
            ['role' => 'helpful', 'task' => 'coding', 'unused' => [['role' => 'user', 'content' => "Won't appear"]]],
            3,
            ['You are a helpful assistant', null, 'Help me with coding'],
        ],
        'a placeholder that is not a list' => [
            ['role' => 'helpful', 'task' => 'coding', 'examples' => 'not a list'],
            3,
            ['You are a helpful assistant', 'not a list', 'Help me with coding'],
        ],
        // Python writes the whole list's repr; PHP writes it as JSON.
        'a list with an invalid item' => [
            ['role' => 'helpful', 'task' => 'coding', 'examples' => ['invalid message', ['role' => 'user', 'content' => 'valid message']]],
            4,
            ['You are a helpful assistant', '["invalid message",{"role":"user","content":"valid message"}]', 'valid message', 'Help me with coding'],
        ],
    ]);

    it('keeps tool calls and other fields of the messages filling a placeholder', function (): void {
        $prompt = new ChatPrompt('tool_calls_test', 1, [
            ['type' => 'message', 'role' => 'system', 'content' => 'You are a helpful assistant.'],
            ['type' => 'placeholder', 'name' => 'message_history'],
            ['type' => 'message', 'role' => 'user', 'content' => 'Help me with {{task}}'],
        ]);
        $toolCall = ['id' => 'call_123', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"location": "Springfield"}']];

        $compiled = $prompt->compile(task: 'weather inquiry', message_history: [
            ['role' => 'user', 'content' => "What's the weather like?"],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$toolCall]],
            ['role' => 'tool', 'content' => "It's sunny", 'tool_call_id' => 'call_123', 'name' => 'get_weather'],
        ]);

        expect($compiled)->toBe([
            ['role' => 'system', 'content' => 'You are a helpful assistant.'],
            ['role' => 'user', 'content' => "What's the weather like?"],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$toolCall]],
            ['role' => 'tool', 'content' => "It's sunny", 'tool_call_id' => 'call_123', 'name' => 'get_weather'],
            ['role' => 'user', 'content' => 'Help me with weather inquiry'],
        ]);
    });

    it('gives a placeholder message without a role Python\'s NOT_GIVEN', function (): void {
        expect(supportChat()->compile(examples: [['content' => 'no role']])[1])->toBe(['content' => 'no role', 'role' => 'NOT_GIVEN']);
    });

    it('warns once about unresolved placeholders', function (): void {
        Log::spy();

        supportChat()->compile();

        Log::shouldHaveReceived('warning')->once()->with('Placeholders [examples] have not been resolved. Pass them as named arguments to compile().');
    });

    it('lists the variables of its messages, not its placeholders', function (): void {
        expect(supportChat()->variables())->toBe(['role', 'task']);
    });
});

describe('normalizing chat messages', function (): void {
    it('reads messages and placeholders as Python does', function (): void {
        expect(ChatPrompt::normalize([
            ['type' => 'chatmessage', 'role' => 'system', 'content' => 'Hi'],
            ['type' => 'placeholder', 'name' => 'history'],
        ]))->toBe([
            ['type' => 'message', 'role' => 'system', 'content' => 'Hi'],
            ['type' => 'placeholder', 'name' => 'history'],
        ]);
    });

    it('rejects what is neither', function (mixed $messages): void {
        expect(ChatPrompt::normalize($messages))->toBeNull();
    })->with([
        'a string' => ['Hi'],
        'a message without content' => [[['role' => 'system']]],
        'a placeholder without a name' => [[['type' => 'placeholder']]],
    ]);
});
