<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A reauthentication asked for (SEC-59): where to send the person's browser to give it, and
 * until when it can be given.
 */
#[Example(['id' => 'Bs5kD8tL', 'reauthenticationUrl' => 'https://server.example.org/reauthenticate/Bs5kD8tL', 'expiresAt' => '2030-05-04T18:40:00Z'])]
final readonly class ReauthenticationRequest
{
    /**
     * @param  PublicId  $id  The reauthentication's id.
     * @param  string  $reauthenticationUrl  The address on the sign-in pages to send the browser to.
     * @param  \DateTimeInterface  $expiresAt  After which it cannot be given.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $reauthenticationUrl,
        public \DateTimeInterface $expiresAt,
    ) {}
}
