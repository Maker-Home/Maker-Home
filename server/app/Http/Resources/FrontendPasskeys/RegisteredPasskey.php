<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendPasskeys;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\FrontendAuthenticators\ListedPasskey;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A passkey or security key just registered, as the API gives it (SEC-2, SEC-10):
 * the passkey, in the one shape readSecondFactors lists it in, and the person's new recovery codes, each
 * of the person's sign-in class. Every factor set up comes with a new set of codes, which replaces the set
 * before it; they are in this answer and nowhere else, and are never shown again.
 */
#[Example(['recoveryCodes' => ['7kq2-m9xd', 'p4tw-z8hn', 'c6vr-b3sy']])]
final readonly class RegisteredPasskey implements PersonRecordResource
{
    /**
     * @param  ListedPasskey  $passkey  The passkey, which belongs to the frontend's address and works there alone.
     * @param  list<string>  $recoveryCodes  The person's new recovery codes, each good once, in place of any they had.
     * @param  PublicId  $personId  The person whose passkey it is; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ListedPasskey $passkey,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[\SensitiveParameter] public array $recoveryCodes,
        private PublicId $personId,
    ) {}

    /**
     * The answer for a passkey registered.
     *
     * @param  Passkey  $passkey  The passkey, stored.
     * @param  bool  $worksHere  Whether it belongs to the address of the request in hand, as one just made does.
     * @param  Person  $person  The person whose passkey it is.
     * @param  list<string>  $recoveryCodes  The codes that came with it.
     */
    public static function of(Passkey $passkey, bool $worksHere, Person $person, #[\SensitiveParameter] array $recoveryCodes): self
    {
        return new self(ListedPasskey::of($passkey, $worksHere, $person), $recoveryCodes, $person->publicId());
    }

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
