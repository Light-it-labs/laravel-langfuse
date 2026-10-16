<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Lightit\Langfuse\Prompts\TemplateParser;

// Ported one for one from the Python SDK's tests/unit/test_prompt_compilation.py.
describe('compiling a template as the Python SDK does', function (): void {
    it('compiles', function (string $template, array|null $data, string $expected): void {
        expect(TemplateParser::compile($template, $data))->toBe($expected);
    })->with([
        'basic replacement' => ['Hello, {{ name }}!', ['name' => 'John'], 'Hello, John!'],
        'multiple replacements' => [
            '{{greeting}}, {{name}}! Your balance is {{balance}}.',
            ['greeting' => 'Hello', 'name' => 'John', 'balance' => '$100'],
            'Hello, John! Your balance is $100.',
        ],
        'no replacements' => ['This is a test.', null, 'This is a test.'],
        'content as variable name' => ['This is a {{content}}.', ['content' => 'dog'], 'This is a dog.'],
        'unmatched opening tag' => ['Hello, {{name! Your balance is $100.', ['name' => 'John'], 'Hello, {{name! Your balance is $100.'],
        'unmatched closing tag' => ['Hello, {{name}}! Your balance is $100}}', ['name' => 'John'], 'Hello, John! Your balance is $100}}'],
        'missing variable' => ['Hello, {{name}}!', null, 'Hello, {{name}}!'],
        'missing variable among others' => ['Hello, {{name}}!', ['other' => 'x'], 'Hello, {{name}}!'],
        'none variable' => ['Hello, {{name}}!', ['name' => null], 'Hello, !'],
        'strip whitespace' => ['Hello, {{    name }}!', ['name' => 'John'], 'Hello, John!'],
        'special characters' => ['Symbols: {{symbol}}.', ['symbol' => '@$%^&*'], 'Symbols: @$%^&*.'],
        'multiple templates one var' => ['{{a}} + {{a}} = {{b}}', ['a' => 1, 'b' => 2], '1 + 1 = 2'],
        'unused variable' => ['{{a}} + {{a}}', ['a' => 1, 'b' => 2], '1 + 1'],
        'single curly braces' => ['{{a}} + {a} = {{b}', ['a' => 1, 'b' => 2], '1 + {a} = {{b}'],
        'complex json' => [
            "{{a}} + {{\n    \"key1\": \"val1\",\n    \"key2\": \"val2\",\n    }}",
            ['a' => 1, 'b' => 2],
            "1 + {{\n    \"key1\": \"val1\",\n    \"key2\": \"val2\",\n    }}",
        ],
        'replacement with empty string' => ['Hello, {{name}}!', ['name' => ''], 'Hello, !'],
        'variable case sensitivity' => ['{{Name}} != {{name}}', ['Name' => 'John', 'name' => 'john'], 'John != john'],
        'start with closing braces' => ['}}', ['name' => 'john'], '}}'],
        'unescaped JSON variable value' => ['{{some_json}}', ['some_json' => "{\n  \"user\": {\"id\": 12345, \"roles\": [\"user\"]}\n}"], "{\n  \"user\": {\"id\": 12345, \"roles\": [\"user\"]}\n}"],
        'values are never parsed again' => ['{{a}}', ['a' => '{{b}}', 'b' => 'x'], '{{b}}'],
        'various: numbers' => ['{{a}} + {{b}} = {{result}}', ['a' => 1, 'b' => 2, 'result' => 3], '1 + 2 = 3'],
        'various: strings' => ['{{x}}, {{y}}', ['x' => 'X', 'y' => 'Y'], 'X, Y'],
        'various: no variables' => ['No variables', [], 'No variables'],
        'multibyte text around variables' => ['Hola {{ nombre }}, ¿qué tal? 👋', ['nombre' => 'Ana'], 'Hola Ana, ¿qué tal? 👋'],
    ]);

    it('lists the variables in template order, duplicates kept', function (): void {
        expect(TemplateParser::variableNames('{{a}} + {{ b }} = {{a}}, {c}, {{unclosed'))->toBe(['a', 'b', 'a']);
    });

    it('strips the whitespace Python\'s str.strip() strips', function (): void {
        expect(TemplateParser::compile("{{\u{00A0}name\u{3000}\t}}", ['name' => 'John']))->toBe('John');
    });
});

describe('stringifying values as Python\'s str() does', function (): void {
    it('stringifies', function (mixed $value, string $expected): void {
        expect(TemplateParser::stringify($value))->toBe($expected);
    })->with([
        'None' => [null, ''],
        'True' => [true, 'True'],
        'False' => [false, 'False'],
        'an int' => [42, '42'],
        'an integral float' => [3.0, '3.0'],
        'a float' => [0.25, '0.25'],
        'a tiny float' => [0.00001, '1e-05'],
        'a huge float' => [1e20, '1e+20'],
        // PHP cannot produce Python's repr of a dict or list.
        'a list, as JSON' => [['a', 'b'], '["a","b"]'],
    ]);
});
