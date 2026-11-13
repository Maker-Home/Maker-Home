<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * What became of a request to make an address a person's sign-in address (docs/design.md MEM-20).
 *
 * It is not a refusal, because no operation may tell its caller that another record already signs in
 * with an address (SEC-16): the operation answers the same for each, and only the server knows which.
 */
enum SignInAddressOutcome: string
{
    /** The address is now the person's sign-in address. */
    case Changed = 'changed';

    /** It was already theirs, ignoring case: nothing was written. */
    case Unchanged = 'unchanged';

    /** Another person signs in with it, ignoring case: nothing was written. */
    case Taken = 'taken';
}
