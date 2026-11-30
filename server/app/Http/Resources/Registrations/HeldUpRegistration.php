<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A later registration of the same person that rests on a registration (docs/design.md CERT-5, EVT-7):
 * it needs a certification the earlier class gives, which its person neither holds nor has on its way
 * otherwise, so a person's cancel of the earlier one cancels it too.
 */
final readonly class HeldUpRegistration
{
    /**
     * @param  PublicId  $id  The later registration's id.
     * @param  Reference  $event  Its event.
     * @param  string  $startsOn  The day its event's first meeting starts, where the organization is.
     */
    public function __construct(
        public PublicId $id,
        #[References('event')] public Reference $event,
        #[Format(StringFormat::Date)] public string $startsOn,
    ) {}
}
