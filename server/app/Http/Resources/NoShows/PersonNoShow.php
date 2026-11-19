<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Registrations\NoShowExcuse;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * One no-show in a person's history, as the API gives it to the admin who decides their blocks
 * (docs/design.md EVT-21): the registration and its class with the day it ended, where it stands on the
 * ladder now, why an admin excused it, and the block it called for. One that no longer counts is history
 * all the same. It is its person's record, given only to a caller who may see that person's name (SEC-10).
 */
final readonly class PersonNoShow implements PersonRecordAnswer
{
    /**
     * @param  RegistrationBlockRegistration  $registration  The registration, its class and the day the class ended.
     * @param  RegistrationNoShow  $noShow  Where it stands on the ladder now: whether it counts, its step, and when it was acknowledged and excused.
     * @param  ?NoShowExcuse  $noShowExcuse  Why an admin excused it, and who did; null where it is not excused.
     * @param  ?PersonNoShowBlock  $block  The block it called for; null where it called for none.
     * @param  PublicId  $personId  The person whose no-show it is.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public RegistrationBlockRegistration $registration,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public RegistrationNoShow $noShow,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?NoShowExcuse $noShowExcuse,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?PersonNoShowBlock $block,
        private PublicId $personId,
    ) {}

    /**
     * The person whose no-show it is.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
