<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

/**
 * A kind whose second value says nothing of what it means, for the contract's tests.
 */
enum HalfDocumentedKind: string
{
    /** Said. */
    case Said = 'said';

    case Unsaid = 'unsaid';
}
