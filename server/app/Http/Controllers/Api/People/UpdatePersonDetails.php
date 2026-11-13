<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\UpdatePersonDetailsRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Change a person's contact details and emergency contact (docs/design.md MEM-13, PRM-15): the person
 * changes their own, a guardian keeps a young person's up to date, and an admin changes anyone's, as the
 * permission function says. Only the details sent change. Refused while the import source is in charge
 * of the person's details (MIG-25).
 */
final readonly class UpdatePersonDetails
{
    /**
     * @param  PersonRecords  $people  Changes the details.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
        private PersonViews $views,
    ) {}

    /**
     * Change the details.
     *
     * @param  UpdatePersonDetailsRequest  $request  What to change.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `inChargeElsewhere` while the import source keeps the details.
     */
    public function __invoke(UpdatePersonDetailsRequest $request, PersonRecord $personId): Person|Refusal
    {
        if ($this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->changeDetails($personId, $request->change()), Caller::of($request)));
    }
}
