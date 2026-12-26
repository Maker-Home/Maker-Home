<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * One of a person's passkeys or security keys (SEC-2, SEC-10): what they call it, the
 * address it belongs to, and whether it works at the address of the frontend that asks, each of the
 * person's sign-in class. It is the one shape of a passkey, as their security page lists it beside their
 * apps and as registering one answers it. One of another address still counts as a second factor and can
 * be removed there. Whether it signs the person in by itself is said beside it (SEC-70): one whose record
 * does not say so, or that was registered without user verification, is a second factor alone.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Security key', 'origin' => 'https://frontend.example.org', 'worksHere' => true, 'signsIn' => true, 'createdAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => '2030-05-04T18:30:00Z'])]
final readonly class ListedPasskey implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The passkey's id.
     * @param  string  $name  What the person calls it.
     * @param  string  $origin  The address it was made at and is checked for, as an origin.
     * @param  bool  $worksHere  Whether it belongs to the address of the frontend that asks, and so is offered and accepted there.
     * @param  bool  $signsIn  Whether it signs the person in by itself, with no password, being registered discoverable and with user verification; false for one that is a second factor alone.
     * @param  \DateTimeInterface  $createdAt  When it was registered.
     * @param  ?\DateTimeInterface  $lastUsedAt  When it was last used; null when it never was.
     * @param  PublicId  $personId  The person whose passkey it is; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Format(StringFormat::Uri)] public string $origin,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $worksHere,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public bool $signsIn,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        private PublicId $personId,
    ) {}

    /**
     * The answer for a passkey on file.
     *
     * @param  Passkey  $passkey  The passkey.
     * @param  bool  $worksHere  Whether it belongs to the address of the request in hand.
     * @param  Person  $person  The person whose passkey it is.
     */
    public static function of(Passkey $passkey, bool $worksHere, Person $person): self
    {
        return new self($passkey->publicId(), $passkey->name, $passkey->origin, $worksHere, $passkey->signsIn(), $passkey->created_at, $passkey->last_used_at, $person->publicId());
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
