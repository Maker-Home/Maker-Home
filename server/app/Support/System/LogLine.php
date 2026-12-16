<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Enums\LogContextKey;
use App\Enums\System\LogLevel;
use App\Support\Database\DatabaseFailure;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\RequestIds;
use Monolog\LogRecord;

/**
 * One line of the stored log as it is kept (docs/design.md LOG-1, LOG-2, LOG-3, LOG-4): when, at which
 * of the four levels, the message, the request it belongs to, the person acting, and its named context
 * with the facts Laravel's Context gave it.
 *
 * Context is kept as JSON. A value that is not plain is written as what it is: a failure as its class,
 * the description {@see DatabaseFailure} gives every stored or logged failure (so a row's values in the
 * database's own message never reach the table), where it was thrown, its frames without their
 * arguments, and the failures before it; a moment in UTC; an enum as its value; any other object
 * as its class alone. Nesting is cut at a few levels. A secret never reaches a log call in the first
 * place (LOG-3); nothing here can tell one from other text, so nothing here is trusted to remove one.
 */
final readonly class LogLine
{
    /** How deep a context value is written; deeper ones are cut. */
    private const int DEPTH = 4;

    /** How many frames of a failure's trace are kept. */
    private const int FRAME_LIMIT = 40;

    /** How many failures before a failure are kept. */
    private const int PREVIOUS_LIMIT = 5;

    /** The longest text a value keeps, in characters. */
    private const int TEXT_LIMIT = 4000;

    /**
     * @param  \DateTimeImmutable  $at  When it was logged, in UTC.
     * @param  LogLevel  $level  Its level.
     * @param  string  $message  The message, with its placeholders filled.
     * @param  ?string  $requestId  The request it belongs to (LOG-2).
     * @param  ?string  $personId  The person acting, when one was.
     * @param  array<string, mixed>  $context  Its named fields and the Context's facts, made plain.
     */
    public function __construct(
        public \DateTimeImmutable $at,
        public LogLevel $level,
        public string $message,
        public ?string $requestId,
        public ?string $personId,
        public array $context,
    ) {}

    /**
     * The line a Monolog record makes.
     *
     * @param  LogRecord  $record  The record, after the logger's processors added the Context's facts.
     */
    public static function fromRecord(LogRecord $record): self
    {
        $details = $record->extra;
        $requestIdText = $details[LogContextKey::RequestId->value] ?? null;
        $requestId = is_string($requestIdText) && RequestIds::isWellFormed($requestIdText) ? $requestIdText : null;
        $actor = $details[LogContextKey::Actor->value] ?? null;
        $personId = is_string($actor) && str_starts_with($actor, 'person:') ? self::publicIdOrNull(substr($actor, strlen('person:'))) : null;
        unset($details[LogContextKey::RequestId->value]);
        $context = [];
        foreach ([...$details, ...$record->context] as $name => $value) {
            $context[(string) $name] = self::plain($value, self::DEPTH);
        }

        return new self(
            \DateTimeImmutable::createFromInterface($record->datetime)->setTimezone(new \DateTimeZone('UTC')),
            LogLevel::fromMonolog($record->level),
            self::cut($record->message),
            $requestId,
            $personId,
            $context,
        );
    }

    /**
     * A value as the stored log writes it.
     *
     * @param  scalar|array<array-key, mixed>|object|resource|null  $value  Any value a log call was given.
     * @param  int  $depth  How many levels deeper may still be written.
     */
    private static function plain(mixed $value, int $depth): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value) => $value,
            is_float($value) => is_finite($value) ? $value : (string) $value,
            is_string($value) => self::cut($value),
            $value instanceof \Throwable => self::failure($value),
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof PublicId => $value->value,
            is_array($value) && $depth > 0 => array_map(static fn (mixed $item): mixed => self::plain($item, $depth - 1), $value),
            is_array($value) => '(nested too deep)',
            is_object($value) => '('.$value::class.')',
            default => '('.get_debug_type($value).')',
        };
    }

    /**
     * A failure as the stored log writes it: its class and description, where it was thrown, its frames
     * as file, line and function (never their arguments, which may hold a row's values), and each
     * failure before it, so the stored log alone says where a fault is.
     *
     * @param  \Throwable  $failure  The failure.
     * @return array{failure: class-string, message: string, at: string, trace: list<string>, previous: list<array{failure: class-string, message: string, at: string}>}
     */
    private static function failure(\Throwable $failure): array
    {
        $previous = [];
        for ($before = $failure->getPrevious(); $before !== null && count($previous) < self::PREVIOUS_LIMIT; $before = $before->getPrevious()) {
            $previous[] = ['failure' => $before::class, 'message' => self::cut(DatabaseFailure::describe($before)), 'at' => self::cut($before->getFile().':'.$before->getLine())];
        }

        return [
            'failure' => $failure::class,
            'message' => self::cut(DatabaseFailure::describe($failure)),
            'at' => self::cut($failure->getFile().':'.$failure->getLine()),
            'trace' => array_map(
                static fn (array $frame): string => self::cut(($frame['file'] ?? '-').':'.($frame['line'] ?? 0).' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function']),
                array_slice($failure->getTrace(), 0, self::FRAME_LIMIT),
            ),
            'previous' => $previous,
        ];
    }

    /**
     * Text cut to the limit, made valid UTF-8, and rid of the control characters but tab and newline,
     * NUL among them, which a text column refuses.
     *
     * @param  string  $text  The text.
     */
    private static function cut(string $text): string
    {
        $valid = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $valid = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $valid);

        return mb_strlen($valid) > self::TEXT_LIMIT ? mb_substr($valid, 0, self::TEXT_LIMIT).'…' : $valid;
    }

    /**
     * A public id, or null for anything else.
     *
     * @param  scalar|array<array-key, mixed>|object|null  $value  A fact from the Context.
     */
    private static function publicIdOrNull(mixed $value): ?string
    {
        return is_string($value) && ! PublicId::fromText($value) instanceof Refusal ? $value : null;
    }
}
