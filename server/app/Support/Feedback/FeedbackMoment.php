<?php

declare(strict_types=1);

namespace App\Support\Feedback;

/**
 * A moment a feedback report keeps as text, read back (docs/design.md ADM-19).
 */
final class FeedbackMoment
{
    /**
     * The moment; null for none, or for text that is not one.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $kept  The text kept, in ISO 8601 with its offset, as JSON decoded it.
     */
    public static function of(mixed $kept): ?\DateTimeImmutable
    {
        if (! is_string($kept)) {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vp', $kept);

        return $moment === false ? null : $moment;
    }
}
