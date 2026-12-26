<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An earlier registration of the same person that gives a certification a registration needs before its
 * session starts (CERT-5).
 */
#[Example(['id' => 'Bs5kD8tL', 'endsOn' => '2030-04-20'])]
final readonly class EarlierRegistration
{
    /**
     * @param  PublicId  $id  The earlier registration's id.
     * @param  Reference  $session  Its session.
     * @param  string  $endsOn  The day its session ends, where the organization is.
     */
    public function __construct(
        public PublicId $id,
        #[References('session')] public Reference $session,
        #[Format(StringFormat::Date)] public string $endsOn,
    ) {}
}
