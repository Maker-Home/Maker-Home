<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\System\LogLevel;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * One line of the stored log, as the API gives it (docs/design.md LOG-1, LOG-4). It never holds a
 * secret (LOG-3).
 */
final readonly class LogEntry
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  \DateTimeInterface  $at  When it was logged.
     * @param  LogLevel  $level  Its level.
     * @param  string  $message  The message.
     * @param  ?PublicId  $requestId  The request it belongs to.
     * @param  array<string, mixed>  $context  The named context fields of the line.
     * @param  ?string  $fingerprint  For a line at error, what it shares with the errors that are one item of the system faults queue, by which the list takes them; null for any other line, and one kept before lines had fingerprints.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $at,
        public LogLevel $level,
        public string $message,
        public ?PublicId $requestId,
        public array $context,
        public ?string $fingerprint,
    ) {}

    /**
     * The answer for a stored line.
     *
     * @param  object{public_id: string, at: string, level: string, message: string, request_id: ?string, person_id: ?string, context: string, fingerprint: ?string}  $row  The line's row.
     *
     * @throws \JsonException When its context is not JSON, which only a broken row can be.
     * @throws \LogicException When its id is not an id, which only a broken row can be.
     */
    public static function of(object $row): self
    {
        $id = PublicId::fromText($row->public_id);
        if ($id instanceof Refusal) {
            throw new \LogicException('A line of the stored log has an id.');
        }
        $requestId = $row->request_id === null ? null : PublicId::fromText($row->request_id);
        $decoded = json_decode($row->context, true, 64, JSON_THROW_ON_ERROR);
        $context = [];
        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            $context[(string) $name] = $value;
        }

        return new self(
            $id,
            CarbonImmutable::parse($row->at)->utc(),
            LogLevel::from($row->level),
            $row->message,
            $requestId instanceof Refusal ? null : $requestId,
            $context,
            $row->fingerprint,
        );
    }
}
