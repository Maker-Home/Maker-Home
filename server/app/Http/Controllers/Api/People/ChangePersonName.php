<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\ChangePersonNameRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Correct a person's name (docs/design.md MEM-1): under a role's permission only, as the operation's permission
 * says. Refused while the import source is in charge of the person's details (MIG-25).
 */
final readonly class ChangePersonName
{
    /**
     * @param  PersonRecords  $people  Corrects the record.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
        private PersonViews $views,
    ) {}

    /**
     * Correct it.
     *
     * @param  ChangePersonNameRequest  $request  The corrected value.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `inChargeElsewhere` while the import source keeps the details.
     */
    public function __invoke(ChangePersonNameRequest $request, PersonRecord $personId): Person|Refusal
    {
        if ($this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->correctName($personId, $request->name()), Caller::of($request)));
    }
}
