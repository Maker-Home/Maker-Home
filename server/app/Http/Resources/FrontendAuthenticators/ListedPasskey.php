<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Enums\Contract\StringFormat;
use App\Models\SecondFactor\Passkey;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * One of a person's passkeys or security keys, as their security page lists it beside their apps
 * (docs/design.md SEC-2, R274): what they call it, the address it belongs to, and whether it works at the
 * address of the frontend that asks. One of another address still counts as a second factor and can be
 * removed there.
 */
final readonly class ListedPasskey
{
    /**
     * @param  PublicId  $id  The passkey's id.
     * @param  string  $name  What the person calls it.
     * @param  string  $origin  The address it was made at and is checked for, as an origin.
     * @param  bool  $worksHere  Whether it belongs to the address of the frontend that asks, and so is offered and accepted there.
     * @param  \DateTimeInterface  $createdAt  When it was registered.
     * @param  ?\DateTimeInterface  $lastUsedAt  When it was last used; null when it never was.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Format(StringFormat::Uri)] public string $origin,
        public bool $worksHere,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $lastUsedAt,
    ) {}

    /**
     * The answer for a passkey on file.
     *
     * @param  Passkey  $passkey  The passkey.
     * @param  bool  $worksHere  Whether it belongs to the address of the request in hand.
     */
    public static function of(Passkey $passkey, bool $worksHere): self
    {
        return new self($passkey->publicId(), $passkey->name, $passkey->origin, $worksHere, $passkey->created_at, $passkey->last_used_at);
    }
}
