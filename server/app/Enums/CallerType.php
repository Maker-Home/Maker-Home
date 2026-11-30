<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who a caller is, as an answer is written for it (docs/design.md SEC-10, API-17, API-22): decided once,
 * by the step that identifies the caller, from what it already holds.
 */
enum CallerType: string
{
    /**
     * A person signed in: a token from signing in, an outside app's token, or a personal token, narrowed
     * or not, whose scopes reach beyond one record.
     */
    case Person = 'person';

    /** An integration key alone whose type is general, a key tied to hardware among them. */
    case Key = 'key';

    /** A frontend's key alone, which calls for a visitor who is not signed in, whether or not it states an address. */
    case Visitor = 'visitor';

    /**
     * No credential, a single-purpose link's token, a hand-over's token, or a token whose every scope was
     * issued for one record.
     */
    case Nobody = 'nobody';
}
