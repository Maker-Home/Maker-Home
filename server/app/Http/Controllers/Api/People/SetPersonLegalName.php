<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\People\SetPersonLegalNameRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Set a person's legal name (docs/design.md MEM-1, MEM-13): under a role's permission only, as the
 * operation's permission says. The display name follows it while the two were the same, and the reason
 * sent is kept with the change, or none. Refused while the import source is in charge of the person's
 * details (MIG-25). Once an ID check has accepted the name, changing it asks a reason, and nobody changes
 * their own; until the update that keeps the reason has run, a locked name is not changed and no reason
 * is taken. Each of these is decided under the person's lock, by the one write path. A name that is the
 * one stored writes nothing.
 */
final readonly class SetPersonLegalName
{
    /**
     * @param  PersonRepository  $people  Writes the record.
     * @param  ContactDetailsOwnership  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  ActedByCaller  $actors  Who the caller acts as: its person, or an integration key.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     */
    public function __construct(
        private PersonRepository $people,
        private ContactDetailsOwnership $charge,
        private PersonViews $views,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Set it.
     *
     * @param  SetPersonLegalNameRequest  $request  The legal name and the reason.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `inChargeElsewhere` while the import source keeps the
     *                        details; `ownRecord` for a change of the caller's own locked name, or that of the maker of the integration key that calls; `invalidArgument`
     *                        for a change of a locked name without a reason, or for a reason or a change of
     *                        a locked name before the update that keeps the reason.
     */
    public function __invoke(SetPersonLegalNameRequest $request, PersonRecord $personId): Person|Refusal
    {
        if ($this->charge->isManagedExternally($personId)) {
            return ImportCharge::refusal();
        }
        $caller = Caller::of($request);
        // A key acts within its maker's authority, so a locked legal name is its maker's own where it is theirs.
        $by = $caller->personId === null ? $this->actors->of($caller) : null;
        $answerable = $caller->personId ?? ($by === null ? null : $this->responsible->of($by)?->publicId());
        $set = $this->people->correctLegalName($personId, $request->legalName(), $request->reason(), $answerable);
        if ($set instanceof Refusal) {
            return $set;
        }

        return Person::of($this->views->of($set, $caller));
    }
}
