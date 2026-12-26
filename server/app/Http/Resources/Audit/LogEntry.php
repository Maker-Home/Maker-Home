<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\System\LogLevel;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\RequestIds;
use Carbon\CarbonImmutable;

/**
 * One line of the stored log, as the API gives it (LOG-1, LOG-4). It never holds a
 * secret (LOG-3).
 */
#[Example(['id' => 'Bs5kD8tL', 'at' => '2030-05-04T18:30:00Z', 'level' => 'error', 'message' => 'The payment company did not answer in time.', 'requestId' => 'Kq7m8sHd', 'context' => ['pluginId' => 'Pm3xR7cV'], 'fingerprint' => 'a1b2c3d4e5f60718'])]
final readonly class LogEntry
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  \DateTimeInterface  $at  When it was logged.
     * @param  LogLevel  $level  Its level.
     * @param  string  $message  The message.
     * @param  ?string  $requestId  The request it belongs to: a request id, never a record's (`RequestIds`).
     * @param  array<string, mixed>  $context  The named context fields of the line.
     * @param  ?string  $fingerprint  For a line at error, what it shares with the errors that are one task of the system faults list, by which the list takes them; null for any other line, and one stored with none.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $at,
        public LogLevel $level,
        public string $message,
        public ?string $requestId,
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
        $requestId = is_string($row->request_id) && RequestIds::isWellFormed($row->request_id) ? $row->request_id : null;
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
            $requestId,
            $context,
            $row->fingerprint,
        );
    }
}
