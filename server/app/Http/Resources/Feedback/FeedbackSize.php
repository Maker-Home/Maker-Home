<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Support\Contract\Example;

/**
 * A width and a height in pixels, as the page that sent a feedback report gave them (ADM-19).
 */
#[Example(['width' => 1440, 'height' => 900])]
final readonly class FeedbackSize
{
    /**
     * @param  int  $width  The width, in pixels.
     * @param  int  $height  The height, in pixels.
     */
    public function __construct(
        public int $width,
        public int $height,
    ) {}

    /**
     * A size as the report keeps it; null for none.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $kept  The pair kept, width first, as JSON decoded it.
     */
    public static function of(mixed $kept): ?self
    {
        return is_array($kept) && is_int($kept[0] ?? null) && is_int($kept[1] ?? null) ? new self($kept[0], $kept[1]) : null;
    }
}
