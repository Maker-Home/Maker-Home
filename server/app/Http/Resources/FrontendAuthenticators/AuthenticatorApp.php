<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One of a person's authenticator apps, as their security page lists it (SEC-2, SEC-10):
 * its id, what they call it, when it was set up and when it was last used, each of the person's sign-in class. Its secret never
 * leaves the server again.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Work phone', 'createdAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => null])]
final readonly class AuthenticatorApp implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The app's id, which removing it names.
     * @param  string  $name  What the person calls it, such as the phone it is on.
     * @param  \DateTimeInterface  $createdAt  When it was set up.
     * @param  ?\DateTimeInterface  $lastUsedAt  When a code of it was last accepted; null where none has been.
     * @param  PublicId  $personId  The person whose app it is; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        private PublicId $personId,
    ) {}

    /**
     * The answer for an app on file.
     *
     * @param  Authenticator  $authenticator  The app.
     * @param  Person  $person  The person whose app it is.
     */
    public static function of(Authenticator $authenticator, Person $person): self
    {
        return new self($authenticator->publicId(), $authenticator->name, $authenticator->created_at, $authenticator->last_used_at, $person->publicId());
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
