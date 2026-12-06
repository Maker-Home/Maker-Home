<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ClassReviewState;
use App\Enums\Tone;

/**
 * Where a class review stands, in words, as the admin's list of reviews shows it and filters by it
 * (docs/design.md EVT-47): Open while it may be answered, Answered once sent, Closed once its days passed
 * unanswered.
 */
final class ClassReviewWords
{
    /** @var array<string, string> Each state's words, by its value. */
    private const array STATES = [
        'open' => 'Open',
        'answered' => 'Answered',
        'closed' => 'Closed',
    ];

    /**
     * The states, as the list's filter offers them.
     *
     * @return array<string, string>
     */
    public static function states(): array
    {
        return self::STATES;
    }

    /**
     * A state in words; one this frontend does not know is shown as the server sent it.
     *
     * @param  ClassReviewState|string  $state  The review's state.
     */
    public static function state(ClassReviewState|string $state): string
    {
        $value = $state instanceof ClassReviewState ? $state->value : $state;

        return self::STATES[$value] ?? $value;
    }

    /**
     * A state's color.
     *
     * @param  ClassReviewState|string  $state  The review's state.
     */
    public static function tone(ClassReviewState|string $state): Tone
    {
        return match ($state) {
            ClassReviewState::Answered => Tone::Success,
            ClassReviewState::Open => Tone::Info,
            default => Tone::Neutral,
        };
    }
}
