<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * How a linked registration is linked to the one asked about (docs/design.md CERT-5, EVT-7): it rests on
 * that one, or that one rests on it.
 */
enum RegistrationLink: string
{
    /** It rests on the one asked about: a later session that needs what that one gives. */
    case RestsOnThis = 'restsOnThis';

    /** The one asked about rests on it: an earlier session that gives what that one needs. */
    case ThisRestsOn = 'thisRestsOn';
}
