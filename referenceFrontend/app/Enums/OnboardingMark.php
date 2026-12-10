<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where one step of onboarding stands (<x-feature::onboarding.onboarding.step>): done, or still to do. Each is drawn with its
 * own icon, and a screen reader hears its word before the step's name, so the colour is never the only sign.
 */
enum OnboardingMark: string
{
    /** The step's record is on file. */
    case Done = 'done';

    /** The step is still to do. */
    case ToDo = 'toDo';

    /**
     * The icon drawn before the step's name, from resources/icons: a check, or an empty circle.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Done => 'circle-check',
            self::ToDo => 'circle',
        };
    }

    /**
     * The word a screen reader hears before the step's name, in place of the colour and the icon.
     */
    public function word(): string
    {
        return match ($this) {
            self::Done => 'Done',
            self::ToDo => 'To do',
        };
    }
}
