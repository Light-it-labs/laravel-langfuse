<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use Carbon\CarbonImmutable;

/**
 * A score as the app sent it, recorded by `LangfuseFake`. `toArray()` gives the shape
 * `/api/public/v3/scores` reads it back in.
 */
final readonly class RecordedScore
{
    /**
     * @param mixed $metadata as sent: a map decodes to an associative array
     */
    public function __construct(
        public string $id,
        public string $name,
        public float|string $value,
        public string|null $dataType,
        public string|null $traceId,
        public string|null $observationId,
        public string|null $sessionId,
        public string|null $datasetRunId,
        public string|null $comment,
        public string|null $configId,
        public mixed $metadata,
        public string|null $environment,
        public CarbonImmutable $timestamp,
        private mixed $rawMetadata = null,
    ) {
    }

    /**
     * @param array<string, mixed> $score a request body of `POST /api/public/scores`
     */
    public static function fromBody(array $score): self
    {
        $text = static fn (string $key): string|null => is_string($score[$key] ?? null) ? $score[$key] : null;
        $value = $score['value'] ?? 0.0;
        $metadata = $score['metadata'] ?? null;

        return new self(
            id: (string) $text('id'),
            name: (string) $text('name'),
            value: is_string($value) ? $value : (float) (is_numeric($value) ? $value : 0),
            dataType: $text('dataType'),
            traceId: $text('traceId'),
            observationId: $text('observationId'),
            sessionId: $text('sessionId'),
            datasetRunId: $text('datasetRunId'),
            comment: $text('comment'),
            configId: $text('configId'),
            metadata: $metadata === null ? null : json_decode((string) json_encode($metadata), true),
            environment: $text('environment'),
            timestamp: CarbonImmutable::parse((string) $text('timestamp')),
            rawMetadata: $metadata,
        );
    }

    /**
     * What the score is about, as Langfuse names it.
     *
     * @return array{kind: string, id: string|null, traceId?: string|null}
     */
    public function subject(): array
    {
        return match (true) {
            $this->observationId !== null => ['kind' => 'observation', 'id' => $this->observationId, 'traceId' => $this->traceId],
            $this->traceId !== null => ['kind' => 'trace', 'id' => $this->traceId],
            $this->sessionId !== null => ['kind' => 'session', 'id' => $this->sessionId],
            default => ['kind' => 'experiment', 'id' => $this->datasetRunId],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $dataType = ReadBack::scoreDataType($this->value, $this->dataType);

        return [
            'id' => $this->id,
            'name' => ReadBack::scoreName($this->name, $dataType),
            'value' => ReadBack::scoreValue($this->value, $dataType),
            'dataType' => $dataType,
            'comment' => $this->comment,
            'configId' => $this->configId,
            'metadata' => ReadBack::scoreMetadata($this->rawMetadata),
            'environment' => $this->environment ?? 'default',
            'subject' => $this->subject(),
            'timestamp' => $this->timestamp->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
