<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Change a person's names, contact details and emergency contact (docs/design.md MEM-13, PRM-15): the
 * person changes their own, a guardian keeps their child's up to date, and an admin changes anyone's, as
 * the permission function says. Only the fields sent change, and the display name follows a new legal
 * name while the two were the same. While the import source is in charge of the person's details, a
 * change of a field the import brings, the legal name, the email address or the phone number, is
 * refused; the display name, a postal address and an emergency contact, which the import never brings,
 * are entered here (MIG-25).
 */
final readonly class ChangePerson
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
     * @param  ChangePersonRequest  $request  What to change.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `inChargeElsewhere` for a change of the legal name, the
     *                        email address or the phone number while the import source keeps the details.
     */
    public function __invoke(ChangePersonRequest $request, PersonRecord $personId): Person|Refusal
    {
        $change = $request->change();
        if (($request->changesLegalName() || $change->changesEmail || $change->changesPhone) && $this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->changeDetails($personId, $change), Caller::of($request)));
    }
}
