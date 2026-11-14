<?php

declare(strict_types=1);

namespace App\Enums\Access;

use App\Services\Access\CredentialResolvers;

/**
 * The kinds of thing a person shows a reader to be let in (docs/design.md ACC-4): each kind is one
 * resolver in {@see CredentialResolvers}, which asks them in the order of these cases. Phase 4 adds the
 * badge, the access card and the class pass. The record of each check keeps the kind of what was shown,
 * never what was shown. It does not reach the contract.
 */
enum AccessCredentialKind: string
{
    /** A long random code bound to one person, which an admin makes and a scanner reads (ACC-4). */
    case PrintedCode = 'printedCode';
}
