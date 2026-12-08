<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ClassReviewPicture;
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

    /**
     * Which reviews the list keeps by their pictures, as its filter offers them.
     *
     * @return array<string, string>
     */
    public static function pictureStandings(): array
    {
        return ['waiting' => 'To approve', 'approved' => 'Approved'];
    }

    /**
     * A review's pictures in a row of the list: how many, and how many wait for approval; a dash for none, or for a reader not shown them.
     *
     * @param  ?list<ClassReviewPicture>  $pictures  Its pictures; null where the reader is not shown them.
     */
    public static function pictures(?array $pictures): string
    {
        if ($pictures === null || $pictures === []) {
            return '—';
        }
        $waiting = count(array_filter($pictures, static fn (ClassReviewPicture $picture): bool => $picture->approvedAt === null));

        return count($pictures).($waiting > 0 ? ', '.$waiting.' to approve' : '');
    }
}
