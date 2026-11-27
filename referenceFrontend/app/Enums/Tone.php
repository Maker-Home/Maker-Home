<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The color of a status or an alert of the kit (<x-status>, <x-alert>, docs/codingStandards.md, Pages):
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
}
