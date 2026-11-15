<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * One of a person's authenticator apps, as their security page lists it (docs/design.md SEC-2, SEC-10):
 * its id, what they call it and when it was set up, each of the person's sign-in class. Its secret never
 * leaves the server again.
 */
final readonly class AuthenticatorApp implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The app's id, which removing it names.
     * @param  string  $name  What the person calls it, such as the phone it is on.
     * @param  \DateTimeInterface  $createdAt  When it was set up.
     * @param  PublicId  $personId  The person whose app it is; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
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
        return new self($authenticator->publicId(), $authenticator->name, $authenticator->created_at, $person->publicId());
    }

    /**
     * The person it is about.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
