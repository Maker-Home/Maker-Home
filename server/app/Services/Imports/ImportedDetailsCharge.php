<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;

/**
 * Whether an import source is still in charge of a person's details (docs/design.md MIG-25): while the
 * person is linked from a source and does not sign in here. A person who signs in here is in charge of
 * their own details, and the import leaves them, so this answers what the import does.
 */
final readonly class ImportedDetailsCharge implements ContactDetailsCharge
{
    /**
     * @param  SignInAddresses  $signIns  Whether a person signs in here.
     */
    public function __construct(private SignInAddresses $signIns) {}

    /**
     * Whether an import source is in charge of the person's details.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInChargeElsewhere(Person $person): bool
    {
        return $this->signIns->of($person) === null
            && ImportLink::query()->where('kind', ImportLinkKind::Person->value)->where('person_id', $person->id)->exists();
    }
}
