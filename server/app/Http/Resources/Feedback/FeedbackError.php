<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Enums\Feedback\FeedbackErrorType;
use App\Support\Contract\Example;
use App\Support\Feedback\FeedbackMoment;

/**
 * An error the page had before a feedback report was sent, as the page said (ADM-19).
 */
#[Example(['type' => 'exception', 'message' => 'Cannot read properties of null (reading \'value\')', 'source' => 'https://frontend.example.org/assets/app.js', 'line' => 120, 'column' => 14, 'stack' => null, 'at' => '2030-05-04T18:30:00Z', 'count' => 1, 'page' => null])]
final readonly class FeedbackError
{
    /**
     * @param  FeedbackErrorType  $type  What it was.
     * @param  string  $message  Its text.
     * @param  ?string  $source  The address of the script it was thrown in; null where none was given.
     * @param  ?int  $line  The line it was thrown at; null where none was given.
     * @param  ?int  $column  The column it was thrown at; null where none was given.
     * @param  ?string  $stack  Its stack; null where none was given.
     * @param  ?\DateTimeInterface  $at  When it first happened; null where the page did not say.
     * @param  int  $count  How many times in a row it happened.
     * @param  ?string  $page  The address of the page it happened on, where the report covers more than one; null otherwise.
     */
    public function __construct(
        public FeedbackErrorType $type,
        public string $message,
        public ?string $source,
        public ?int $line,
        public ?int $column,
        public ?string $stack,
        public ?\DateTimeInterface $at,
        public int $count,
        public ?string $page,
    ) {}

    /**
     * An error as the report keeps it.
     *
     * @param  array<string, mixed>  $kept  What the report keeps.
     */
    public static function of(array $kept): self
    {
        return new self(
            FeedbackErrorType::tryFrom(is_string($kept['type'] ?? null) ? $kept['type'] : '') ?? FeedbackErrorType::Other,
            is_string($kept['message'] ?? null) ? $kept['message'] : '',
            is_string($kept['source'] ?? null) ? $kept['source'] : null,
            is_int($kept['line'] ?? null) ? $kept['line'] : null,
            is_int($kept['column'] ?? null) ? $kept['column'] : null,
            is_string($kept['stack'] ?? null) ? $kept['stack'] : null,
            FeedbackMoment::of($kept['at'] ?? null),
            is_int($kept['count'] ?? null) ? $kept['count'] : 1,
            is_string($kept['page'] ?? null) ? $kept['page'] : null,
        );
    }
}
