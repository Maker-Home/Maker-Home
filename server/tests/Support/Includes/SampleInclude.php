<?php

declare(strict_types=1);

namespace Tests\Support\Includes;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of a sample read, for the tests of the registry, the reader and the walk: three names,
 * read by the list of people, which takes none.
 */
enum SampleInclude: string implements RecordIncludeName
{
    /** The first sample include. */
    case First = 'first';

    /** The second sample include. */
    case Second = 'second';

    /** The third sample include. */
    case Third = 'third';

    /**
     * The read the sample includes are of.
     */
    #[\Override]
    public static function read(): string
    {
        return 'listPeople';
    }
}
