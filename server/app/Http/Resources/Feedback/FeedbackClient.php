<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Support\Contract\Example;

/**
 * The browser a feedback report was sent from, as the page said (ADM-19). Each field is null
 * where the page said nothing of it.
 */
#[Example(['userAgent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0', 'language' => 'en-US', 'timeZone' => 'America/New_York', 'pixelRatio' => 2, 'online' => true, 'touch' => false])]
final readonly class FeedbackClient
{
    /**
     * @param  ?string  $userAgent  The browser's user agent.
     * @param  ?string  $language  The browser's language.
     * @param  ?string  $timeZone  The browser's time zone, by its IANA name.
     * @param  ?FeedbackSize  $viewport  The size of the page's window.
     * @param  ?FeedbackSize  $screen  The size of the screen.
     * @param  ?float  $pixelRatio  The screen's device pixels for each pixel of the page.
     * @param  ?bool  $online  Whether the browser said it was online.
     * @param  ?bool  $touch  Whether the screen takes touch.
     */
    public function __construct(
        public ?string $userAgent,
        public ?string $language,
        public ?string $timeZone,
        public ?FeedbackSize $viewport,
        public ?FeedbackSize $screen,
        public ?float $pixelRatio,
        public ?bool $online,
        public ?bool $touch,
    ) {}

    /**
     * The browser as the report keeps it; null where nothing was kept.
     *
     * @param  ?array<string, mixed>  $kept  What the report keeps.
     */
    public static function of(?array $kept): ?self
    {
        if ($kept === null) {
            return null;
        }
        $ratio = $kept['pixelRatio'] ?? null;

        return new self(
            is_string($kept['userAgent'] ?? null) ? $kept['userAgent'] : null,
            is_string($kept['language'] ?? null) ? $kept['language'] : null,
            is_string($kept['timeZone'] ?? null) ? $kept['timeZone'] : null,
            FeedbackSize::of($kept['viewport'] ?? null),
            FeedbackSize::of($kept['screen'] ?? null),
            is_int($ratio) || is_float($ratio) ? (float) $ratio : null,
            is_bool($kept['online'] ?? null) ? $kept['online'] : null,
            is_bool($kept['touch'] ?? null) ? $kept['touch'] : null,
        );
    }
}
