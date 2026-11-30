<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * A certification a registration needs that its person does not hold yet and has on its way, with the
 * earlier registration that gives it (docs/design.md CERT-5).
 */
final readonly class RegistrationRestsOn
{
    /**
     * @param  Reference  $certification  The certification.
     * @param  EarlierRegistration  $registration  The earlier registration that gives it.
     */
    public function __construct(
        #[References('certification')] public Reference $certification,
        public EarlierRegistration $registration,
    ) {}
}
