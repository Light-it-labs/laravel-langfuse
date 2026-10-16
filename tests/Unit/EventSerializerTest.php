<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Lightit\Langfuse\Support\EventSerializer;
use RuntimeException;
use stdClass;

enum SerializedColor: string
{
    case Red = 'red';
}

enum SerializedSuit
{
    case Hearts;
}

final class SerializedNode
{
    public SerializedNode|null $child = null;
}

final class SerializedPoint
{
    public string $k = 'v';

    public int $n = 1;

    private string $hidden = 'secret';

    public function hidden(): string
    {
        return $this->hidden;
    }
}

/**
 * Each expectation is what langfuse==5.0.2's `_serialize_metadata_value` returns for the Python
 * analogue of the value.
 */
describe('Python EventSerializer port', function (): void {
    it('encodes non-finite floats as Python does instead of dropping them to 0', function (): void {
        expect(EventSerializer::encode(NAN))->toBe('"NaN"')
            ->and(EventSerializer::encode(INF))->toBe('"Infinity"')
            ->and(EventSerializer::encode(-INF))->toBe('"-Infinity"')
            ->and(EventSerializer::encode(['x' => [NAN, 1.0]]))->toBe('{"x":["NaN",1.0]}');
    });

    it('sends integers beyond the JavaScript safe range as strings', function (): void {
        expect(EventSerializer::encode(2 ** 60))->toBe('"1152921504606846976"')
            ->and(EventSerializer::encode(2 ** 53 - 1))->toBe('9007199254740991')
            ->and(EventSerializer::encode(-(2 ** 53)))->toBe('"-9007199254740992"')
            ->and(EventSerializer::encode(PHP_INT_MIN))->toBe('"-9223372036854775808"');
    });

    it('keeps zero and whole floats as Python writes them', function (): void {
        expect(EventSerializer::encode(0))->toBe('0')
            ->and(EventSerializer::encode(0.0))->toBe('0.0')
            ->and(EventSerializer::encode(1.0))->toBe('1.0');
    });

    it('renders any DateTimeInterface as Python ISO 8601', function (): void {
        $utc = new DateTimeZone('UTC');

        expect(EventSerializer::encode(new DateTimeImmutable('2024-01-02 03:04:05.123456', $utc)))->toBe('"2024-01-02T03:04:05.123456Z"')
            ->and(EventSerializer::encode(new DateTimeImmutable('2024-01-02 03:04:05', $utc)))->toBe('"2024-01-02T03:04:05Z"')
            ->and(EventSerializer::encode(new DateTimeImmutable('2024-01-02T03:04:05+02:00')))->toBe('"2024-01-02T03:04:05+02:00"');
    });

    it('encodes enums, exceptions and undecodable bytes as Python does', function (): void {
        expect(EventSerializer::encode(SerializedColor::Red))->toBe('"red"')
            ->and(EventSerializer::encode(SerializedSuit::Hearts))->toBe('"Hearts"')
            ->and(EventSerializer::encode(new RuntimeException('boom')))->toBe('"RuntimeException: boom"')
            ->and(EventSerializer::encode("\xe2\x9c"))->toBe('"<not serializable bytes>"')
            ->and(EventSerializer::encode(['ok' => 'ok', "\xff" => 1]))->toBe('{"ok":"ok","<not serializable bytes>":1}');
    });

    it('encodes objects by their public properties, breaking cycles with the class name', function (): void {
        $node = new SerializedNode();
        $node->child = $node;

        expect(EventSerializer::encode(new SerializedPoint()))->toBe('{"k":"v","n":1}')
            ->and(EventSerializer::encode($node))->toBe('{"child":"SerializedNode"}')
            ->and(EventSerializer::encode(static fn (): int => 1))->toBe('{}')
            ->and(EventSerializer::encode(new stdClass()))->toBe('{}');
    });

    it('stops at depth 20 with a placeholder', function (): void {
        $deep = [];
        $cursor = &$deep;

        for ($i = 0; $i < 25; $i++) {
            $cursor['d'] = [];
            $cursor = &$cursor['d'];
        }

        expect(EventSerializer::encode($deep))->toBe(str_repeat('{"d":', 19) . '"<dict>"' . str_repeat('}', 19));
    });

    it('never fails, even on what JSON cannot hold', function (): void {
        $resource = fopen('php://memory', 'r');

        expect(EventSerializer::encode($resource))->toBe('"<resource (stream)>"')
            ->and(EventSerializer::encode((static function () {
                yield 1;
            })()))->toBe('"<Generator>"')
            ->and(EventSerializer::encode(new class () implements \JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    throw new RuntimeException('no');
                }
            }))->toStartWith('"\"<not serializable object of type: ');
    });

    it('replaces ill-formed UTF-8 in bare strings with U+FFFD', function (): void {
        expect(EventSerializer::scrub("ok \xe2\x9c end"))->toBe("ok \u{FFFD} end")
            ->and(EventSerializer::scrub('héllo ✓'))->toBe('héllo ✓');
    });
});
