<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of who is calling (docs/design.md API-25, API-27, R577): what a caller may ask for by
 * name in `include`, answered beside the token under `included`.
 */
enum CurrentTokenInclude: string implements RecordIncludeName
{
    /** What the calling app keeps about the person, as readAppData answers it for that app. Given only to a token issued through an app. */
    case AppData = 'appData';

    /**
     * The read of who is calling.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readCurrentToken';
    }
}
