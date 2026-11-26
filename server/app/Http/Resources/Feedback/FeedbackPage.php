<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Support\Feedback\FeedbackMoment;

/**
 * A page a recording went through before a feedback report was sent, as the page said (docs/design.md
 * ADM-19).
 */
final readonly class FeedbackPage
{
    /**
     * @param  string  $url  Its address.
     * @param  ?string  $title  Its title; null where none was given.
     * @param  ?\DateTimeInterface  $at  When it was reached; null where the page did not say.
     */
    public function __construct(
        public string $url,
        public ?string $title,
        public ?\DateTimeInterface $at,
    ) {}

    /**
     * A page as the report keeps it.
     *
     * @param  array<string, mixed>  $kept  What the report keeps.
     */
    public static function of(array $kept): self
    {
        return new self(
            is_string($kept['url'] ?? null) ? $kept['url'] : '',
            is_string($kept['title'] ?? null) ? $kept['title'] : null,
            FeedbackMoment::of($kept['at'] ?? null),
        );
    }
}
