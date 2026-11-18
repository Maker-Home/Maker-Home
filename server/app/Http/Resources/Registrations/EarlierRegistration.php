<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * An earlier registration of the same person that gives a certification a registration needs before its
 * class starts (docs/design.md CERT-5).
 */
final readonly class EarlierRegistration
{
    /**
     * @param  PublicId  $id  The earlier registration's id.
     * @param  PublicId  $eventId  Its event.
     * @param  string  $eventTitle  Its event's title.
     * @param  string  $endsOn  The day its event's last meeting ends, where the organization is.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $eventId,
        public string $eventTitle,
        #[Format(StringFormat::Date)] public string $endsOn,
    ) {}
}
