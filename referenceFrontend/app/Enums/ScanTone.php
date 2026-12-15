<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the last answer under the scan panel stands (<x-feature::sessions.scan-panel>): accepted, a warning, or a refusal.
 * Each is drawn in its own colour with its own icon, and a screen reader hears its word before the
 * answer, so the colour is never the only sign.
 */
enum ScanTone: string
{
    /** The code was accepted: the person is checked in. */
    case Accepted = 'accepted';

    /** Something to heed: something left to sign, or a person checked in already. */
    case Warning = 'warning';

    /** The code was refused. */
    case Refused = 'refused';

    /**
     * The icon drawn before the answer, from resources/icons.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Accepted => 'circle-check',
            self::Warning => 'alert-triangle',
            self::Refused => 'circle-x',
        };
    }

    /**
     * The word a screen reader hears before the answer, in place of the colour and the icon.
     */
    public function word(): string
    {
        return match ($this) {
            self::Accepted => 'Accepted',
            self::Warning => 'Warning',
            self::Refused => 'Not accepted',
        };
    }

    /**
     * The tone the answer is drawn in, as an alert of the kit (<x-alert>).
     */
    public function tone(): Tone
    {
        return match ($this) {
            self::Accepted => Tone::Success,
            self::Warning => Tone::Warning,
            self::Refused => Tone::Danger,
        };
    }
}
