<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Where the picture a person is shown by comes from (docs/design.md MEM-13): the photo they gave, or, where
 * they gave none, their Gravatar, which the server looked up and keeps.
 */
enum PhotoSource: string
{
    /** The photo the person gave, which they may remove. */
    case Upload = 'upload';

    /** Their Gravatar, kept by the server; nobody removes it but by its switch or the setting. */
    case Gravatar = 'gravatar';
}
