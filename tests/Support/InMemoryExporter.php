<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support;

use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Otel\OtelSpan;

/**
 * Keeps exported batches as raw OTLP spans, for tests that assert on the wire attributes rather
 * than the read-back shape `LangfuseFake` decodes.
 */
final class InMemoryExporter implements Exporter
{
    /** @var list<list<OtelSpan>> */
    public array $batches = [];

    public function export(array $spans): void
    {
        $this->batches[] = $spans;
    }

    /**
     * Every exported span as its OTLP array, with attributes flattened to key => scalar.
     *
     * @return list<array<string, mixed>>
     */
    public function spans(): array
    {
        $spans = [];

        foreach ($this->batches as $batch) {
            foreach ($batch as $span) {
                $rendered = $span->toArray();
                $attributes = [];

                foreach ($rendered['attributes'] as $attribute) {
                    $value = $attribute['value'];
                    $attributes[$attribute['key']] = match (true) {
                        isset($value['arrayValue']) => array_column($value['arrayValue']['values'], 'stringValue'),
                        isset($value['intValue']) => (int) $value['intValue'],
                        default => reset($value),
                    };
                }

                $rendered['attributes'] = $attributes;
                $spans[] = $rendered;
            }
        }

        return $spans;
    }

    /**
     * @return array<string, mixed>
     */
    public function span(string $name): array
    {
        foreach ($this->spans() as $span) {
            if ($span['name'] === $name) {
                return $span;
            }
        }

        throw new \RuntimeException("No span named {$name} was exported.");
    }
}
