<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Services\Registrations\RegistrationSearch;
use App\Support\Contract\AtMost;

/**
 * The confirmed registrations for a session whose person's name matches what was typed, at most five, by
 * name (EVT-9, HW-11). Never the roster: nothing is listed without a name typed.
 */
final readonly class RegistrationMatchList
{
    /**
     * @param  list<RegistrationMatch>  $items  The matches, at most five, by name.
     */
    public function __construct(
        #[AtMost(RegistrationSearch::MOST)] public array $items,
    ) {}
}
