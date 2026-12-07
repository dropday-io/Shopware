<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration\Fixture;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that keeps every record, so tests can assert what was logged.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return list<string>
     */
    public function messages(?string $level = null): array
    {
        return array_values(array_map(
            static fn (array $record) => $record['message'],
            array_filter($this->records, static fn (array $record) => $level === null || $record['level'] === $level)
        ));
    }

    public function hasMessageContaining(string $needle, ?string $level = null): bool
    {
        foreach ($this->messages($level) as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
