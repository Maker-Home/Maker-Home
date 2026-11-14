<?php

declare(strict_types=1);

namespace App\Enums\Files;

/**
 * Why a file was not kept (docs/design.md SEC-17, CNT-3). The operation that took the file answers
 * `fileRefused` with the reason's words.
 */
enum FileRefusalReason: string
{
    /** Its bytes are of no type its purpose takes, whatever its name says. */
    case TypeNotTaken = 'typeNotTaken';

    /** It is larger than its purpose takes. */
    case TooLarge = 'tooLarge';

    /** It holds nothing. */
    case Empty = 'empty';
}
