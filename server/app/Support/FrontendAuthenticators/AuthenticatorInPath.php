<?php

declare(strict_types=1);

namespace App\Support\FrontendAuthenticators;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\SecondFactor\Authenticator;

/**
 * One of a person's authenticator apps as a path names it (docs/design.md SEC-10, PRM-15): the app, as a
 * record of the person it belongs to, so the permission function reads the caller's relationship to that
 * person and nothing else.
 */
final readonly class AuthenticatorInPath implements RecordOfPerson
{
    /**
     * @param  Authenticator  $authenticator  The app.
     */
    public function __construct(public Authenticator $authenticator) {}

    /**
     * The row key of the person the app belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->authenticator->person_id;
    }
}
