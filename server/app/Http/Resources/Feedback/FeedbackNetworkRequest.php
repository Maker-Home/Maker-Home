<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Support\Feedback\FeedbackMoment;

/**
 * A request the page made before a feedback report was sent, as the page said (docs/design.md ADM-19).
 */
final readonly class FeedbackNetworkRequest
{
    /**
     * @param  string  $url  Its address.
     * @param  ?int  $status  The HTTP status it was answered with; null where the browser did not say.
     * @param  ?int  $durationMs  How long it took, in milliseconds; null where the page did not say.
     * @param  ?\DateTimeInterface  $at  When it was made; null where the page did not say.
     * @param  ?string  $page  The address of the page it was made from, where the report covers more than one; null otherwise.
     */
    public function __construct(
        public string $url,
        public ?int $status,
        public ?int $durationMs,
        public ?\DateTimeInterface $at,
        public ?string $page,
    ) {}

    /**
     * A request as the report keeps it.
     *
     * @param  array<string, mixed>  $kept  What the report keeps.
     */
    public static function of(array $kept): self
    {
        return new self(
            is_string($kept['url'] ?? null) ? $kept['url'] : '',
            is_int($kept['status'] ?? null) ? $kept['status'] : null,
            is_int($kept['ms'] ?? null) ? $kept['ms'] : null,
            FeedbackMoment::of($kept['at'] ?? null),
            is_string($kept['page'] ?? null) ? $kept['page'] : null,
        );
    }
}
