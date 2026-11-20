<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;

/**
 * The answer a check-in tablet shows the person at it after a press (docs/design.md HW-11, EVT-9): one
 * line, in one of the scan panel's three tones, kept for the next page alone, and for a check-in that
 * waits on the waiver the check-in it is, so the line can offer Sign the waiver. It holds the name the
 * server answered and nothing else of a person, and never a code or a name typed. The screen shows it
 * for {@see SHOWN_SECONDS}, or {@see WAIVER_SECONDS} where it offers the waiver, and then clears it;
 * any new scan, search or press clears it at once, since each redraws it.
 */
final readonly class TabletAnswers
{
    /** The name the answer is kept under for the next page. */
    public const string KEPT = 'tabletAnswer';

    /** How long the screen shows an answer, in seconds. */
    public const int SHOWN_SECONDS = 5;

    /** How long it shows one that offers the waiver, so there is time to press it, in seconds. */
    public const int WAIVER_SECONDS = 15;

    /**
     * @param  AdminFeedback  $feedback  Where an answer is kept for the next page.
     */
    public function __construct(private AdminFeedback $feedback) {}

    /**
     * Keep an answer for the next page.
     *
     * @param  string  $words  The line.
     * @param  ScanTone  $tone  Its tone.
     * @param  ?string  $checkInId  The check-in that waits on the waiver, where the line offers it; null for none.
     */
    public function keep(string $words, ScanTone $tone, ?string $checkInId = null): void
    {
        $this->feedback->keep(self::KEPT, ['words' => $words, 'tone' => $tone->value, 'checkInId' => $checkInId]);
    }

    /**
     * The answer kept for this page.
     *
     * @return ?array{words: string, tone: ScanTone, checkInId: ?string, seconds: int} Null where none was kept.
     */
    public function shown(): ?array
    {
        $kept = $this->feedback->kept(self::KEPT);
        $words = $kept['words'] ?? null;
        $tone = ScanTone::tryFrom($kept['tone'] ?? '');
        if ($words === null || $words === '' || $tone === null) {
            return null;
        }
        $checkInId = $kept['checkInId'] ?? null;

        return ['words' => $words, 'tone' => $tone, 'checkInId' => $checkInId, 'seconds' => $checkInId === null ? self::SHOWN_SECONDS : self::WAIVER_SECONDS];
    }
}
