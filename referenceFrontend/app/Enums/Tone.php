<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The color of a status or an alert of the kit (<x-status>, <x-alert>, `docs/reference/frontend.md`, The kit's components):
 * one color for one meaning, on every page.
 */
enum Tone: string
{
    /** Done, active, or in good standing. */
    case Success = 'success';

    /** Something to heed before it becomes a fault. */
    case Warning = 'warning';

    /** A fault, a refusal, or something stopped. */
    case Danger = 'danger';

    /** A fact the person should know, with nothing wrong. */
    case Info = 'info';

    /** No meaning of its own, such as a draft or a count. */
    case Neutral = 'neutral';

    /**
     * The kit's class of the colour a status of this tone is drawn in, beside `badge`.
     */
    public function statusColour(): string
    {
        return match ($this) {
            self::Neutral => 'bg-secondary-lt',
            default => 'bg-'.$this->value.'-lt',
        };
    }

    /**
     * The kit's class of the colour an alert of this tone is drawn in, beside `alert`.
     */
    public function alertColour(): string
    {
        return match ($this) {
            self::Neutral => 'alert-secondary',
            default => 'alert-'.$this->value,
        };
    }

    /**
     * The role an alert of this tone takes where its view names none: a fault is said at once (`alert`),
     * the rest politely (`status`), as WCAG 2.1 SC 4.1.3 asks.
     */
    public function alertRole(): string
    {
        return $this === self::Danger ? 'alert' : 'status';
    }
}
