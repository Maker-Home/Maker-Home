<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * What `mh` exits with when the front itself answers. A command it hands on exits with that command's
 * own code.
 */
enum ExitCode: int
{
    /** It worked. */
    case Success = 0;

    /** It failed, or it was asked wrongly. */
    case Error = 1;
}
