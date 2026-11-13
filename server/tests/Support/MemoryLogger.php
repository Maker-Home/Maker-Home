<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * A logger that keeps every entry in memory, for a test that asserts on logging. It never touches a file.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $entries = [];

    /**
     * Keep one entry.
     *
     * @param  string  $level  The PSR-3 level, such as `info`.
     * @param  string|\Stringable  $message  The message.
     * @param  array<string, mixed>  $context  The named context fields.
     */
    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->entries[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * Every entry kept, in order.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * The messages written at one level, in order.
     *
     * @param  string  $level  The PSR-3 level.
     * @return list<string>
     */
    public function messages(string $level): array
    {
        $matching = array_filter($this->entries, static fn (array $entry): bool => $entry['level'] === $level);

        return array_values(array_map(static fn (array $entry): string => $entry['message'], $matching));
    }

    /**
     * Whether a message was written at a level.
     *
     * @param  string  $level  The PSR-3 level.
     * @param  string  $message  The exact message.
     */
    public function has(string $level, string $message): bool
    {
        return in_array($message, $this->messages($level), true);
    }
}
