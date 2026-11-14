<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Models\SecondFactor\Authenticator;
use App\Support\PublicId;

/**
 * One of a person's authenticator apps, as their security page lists it (docs/design.md SEC-2): its id,
 * what they call it and when it was set up. Its secret never leaves the server again.
 */
final readonly class AuthenticatorApp
{
    /**
     * @param  PublicId  $id  The app's id, which removing it names.
     * @param  string  $name  What the person calls it, such as the phone it is on.
     * @param  \DateTimeInterface  $createdAt  When it was set up.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for an app on file.
     *
     * @param  Authenticator  $authenticator  The app.
     */
    public static function of(Authenticator $authenticator): self
    {
        return new self($authenticator->publicId(), $authenticator->name, $authenticator->created_at);
    }
}
