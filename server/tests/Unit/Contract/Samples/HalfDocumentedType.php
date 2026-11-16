<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

/**
 * A type whose second value says nothing of what it means, for the contract's tests.
 */
enum HalfDocumentedType: string
{
    /** Said. */
    case Said = 'said';

    case Unsaid = 'unsaid';
}
