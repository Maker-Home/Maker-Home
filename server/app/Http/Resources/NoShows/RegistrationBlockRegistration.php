<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * The no-show that called for a block from registering, as the block gives it (EVT-21):
 * the registration, its session and the day the session ended.
 */
#[Example(['id' => 'Bs5kD8tL', 'endsOn' => '2030-04-20'])]
final readonly class RegistrationBlockRegistration
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $session  The session.
     * @param  string  $endsOn  The day the session ended, where the organization is.
     */
    public function __construct(
        public PublicId $id,
        #[References('session')] public Reference $session,
        #[Format(StringFormat::Date)] public string $endsOn,
    ) {}
}
