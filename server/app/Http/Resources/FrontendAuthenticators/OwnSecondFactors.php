<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person's own second factors, as their security page on a first-party frontend shows them
 * (SEC-2, SEC-10, SEC-21): their authenticator apps and their passkeys and security
 * keys, each by id and name, how many of their recovery codes are still unused, and whether they are to
 * set one up now, each of the person's sign-in class. No secret and no code is in it.
 */
#[Example(['unusedRecoveryCodes' => 8, 'setUpDue' => false])]
final readonly class OwnSecondFactors implements PersonRecordResource
{
    /**
     * @param  list<AuthenticatorApp>  $authenticators  The authenticator apps, the oldest first.
     * @param  list<ListedPasskey>  $passkeys  The passkeys and security keys, the oldest first, whatever address each belongs to.
     * @param  int  $unusedRecoveryCodes  How many of the person's recovery codes are still unused; 0 for a person with no second factor.
     * @param  bool  $setUpDue  Whether the person holds a role or teaches a session and has no second factor, so their role's powers, or what they may do for their sessions, start only once one is set up.
     * @param  PublicId  $personId  The person whose factors these are; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[AtMost(AtMost::MOST_IN_RECORD)] public array $authenticators,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[AtMost(AtMost::MOST_IN_RECORD)] public array $passkeys,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public int $unusedRecoveryCodes,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $setUpDue,
        private PublicId $personId,
    ) {}

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
