<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * The no-show that called for a block from registering, as the block gives it (docs/design.md EVT-21):
 * the registration, its class and the day the class ended.
 */
final readonly class RegistrationBlockRegistration
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $event  The class.
     * @param  ?string  $endsOn  The day the class's last meeting ended, where the organization is; null for a class with no meeting.
     */
    public function __construct(
        public PublicId $id,
        #[References('event')] public Reference $event,
        #[Format(StringFormat::Date)] public ?string $endsOn,
    ) {}
}
