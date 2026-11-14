<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * What the second factor step of a first-party frontend follows (docs/design.md SEC-2): the `step` a call
 * to begin or to answer it names.
 */
enum SecondFactorStepKind: string
{
    /** A password that was right, before the browser is signed in. */
    case SignIn = 'signIn';

    /** A link that was pressed, before it signs the browser in or sets a new password. */
    case Link = 'link';
}
