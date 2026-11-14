<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendPasskeys;

use App\Models\SecondFactor\Passkey;
use App\Support\PublicId;

/**
 * A passkey or security key just registered, as the API gives it (docs/design.md SEC-2, R274): its id,
 * its name, the address it belongs to and works at, and the person's new recovery codes. Every factor set
 * up comes with a new set of codes, which replaces the set before it; they are in this answer and nowhere
 * else, and are never shown again.
 */
final readonly class RegisteredPasskey
{
    /**
     * @param  PublicId  $id  The passkey's id.
     * @param  string  $name  What the person calls it.
     * @param  string  $address  The address it was made at and works at alone: the frontend's origin.
     * @param  list<string>  $recoveryCodes  The person's new recovery codes, each good once, in place of any they had.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $address,
        public array $recoveryCodes,
    ) {}

    /**
     * The answer for a passkey registered.
     *
     * @param  Passkey  $passkey  The passkey, stored.
     * @param  list<string>  $recoveryCodes  The codes that came with it.
     */
    public static function of(Passkey $passkey, #[\SensitiveParameter] array $recoveryCodes): self
    {
        return new self($passkey->publicId(), $passkey->name, $passkey->origin, $recoveryCodes);
    }
}
