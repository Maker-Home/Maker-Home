<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Contract\StringFormat;
use App\Enums\Registrations\RegistrationLink;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A registration of the same person linked to a registration (CERT-5, EVT-7): one rests on
 * the other for a certification on its way, so a cancel of the registration cancels this one with it.
 */
#[Example(['id' => 'Bs5kD8tL', 'startsOn' => '2030-05-11', 'link' => 'restsOnThis'])]
final readonly class LinkedRegistration
{
    /**
     * @param  PublicId  $id  The linked registration's id.
     * @param  Reference  $session  Its session.
     * @param  string  $startsOn  The day its session starts, where the organization is.
     * @param  RegistrationLink  $link  Whether it rests on the registration (a later session), or the registration rests on it (an earlier session).
     */
    public function __construct(
        public PublicId $id,
        #[References('session')] public Reference $session,
        #[Format(StringFormat::Date)] public string $startsOn,
        public RegistrationLink $link,
    ) {}
}
