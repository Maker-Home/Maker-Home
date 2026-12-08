<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Contract\StringFormat;
use App\Enums\Registrations\RegistrationLink;
use App\Http\Resources\Reference;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A registration of the same person linked to a registration (docs/design.md CERT-5, EVT-7): one rests on
 * the other for a certification on its way, so a cancel of the registration cancels this one with it.
 */
final readonly class LinkedRegistration
{
    /**
     * @param  PublicId  $id  The linked registration's id.
     * @param  Reference  $event  Its event.
     * @param  string  $startsOn  The day its event's first meeting starts, where the organization is.
     * @param  RegistrationLink  $link  Whether it rests on the registration (a later class), or the registration rests on it (an earlier class).
     */
    public function __construct(
        public PublicId $id,
        #[References('event')] public Reference $event,
        #[Format(StringFormat::Date)] public string $startsOn,
        public RegistrationLink $link,
    ) {}
}
