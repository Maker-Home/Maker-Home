<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\SetPersonLegalNameRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Set a person's legal name (docs/design.md MEM-1, MEM-13): under a role's permission only, as the
 * operation's permission says. The display name follows it while the two were the same. Refused while the
 * import source is in charge of the person's details (MIG-25).
 */
final readonly class SetPersonLegalName
{
    /**
     * @param  PersonRecords  $people  Writes the record.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
        private PersonViews $views,
    ) {}

    /**
     * Set it.
     *
     * @param  SetPersonLegalNameRequest  $request  The legal name.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `inChargeElsewhere` while the import source keeps the details.
     */
    public function __invoke(SetPersonLegalNameRequest $request, PersonRecord $personId): Person|Refusal
    {
        if ($this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->setLegalName($personId, $request->legalName()), Caller::of($request)));
    }
}
