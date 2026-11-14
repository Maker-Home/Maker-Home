<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ProviderState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether an import source is still in charge of a person's details (docs/design.md MIG-25, INT-15): while
 * the person is linked from a source that is in use or closing, by a link that has not ended, and does
 * not sign in here. A source
 * switched off, or kept for its history only, is in charge of nobody. A person who signs in here is in
 * charge of their own details, and the import leaves them, so this answers what the import does.
 *
 * When a source last brought the person is derived from its runs (MIG-29), as {@see ImportedRecordsBrought}
 * answers it: the latest end of a finished run that wrote, of the whole source or for this person, and
 * never a whole run that listed the person's records as gone or not placed. Runs are purged after a
 * time, so a person no run has read since reads as never brought.
 */
final readonly class ImportedDetailsCharge implements ContactDetailsCharge
{
    /**
     * @param  SignInAddresses  $signIns  Whether a person signs in here.
     * @param  ImportedRecordsBrought  $brought  When a source last brought a record.
     * @param  ImportLinkColumns  $columns  Whether a link's end can be read yet.
     */
    public function __construct(private SignInAddresses $signIns, private ImportedRecordsBrought $brought, private ImportLinkColumns $columns) {}

    /**
     * Whether an import source is in charge of the person's details.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInChargeElsewhere(Person $person): bool
    {
        return $this->signIns->of($person) === null && $this->links($person)->exists();
    }

    /**
     * When a source in charge of the person last brought them.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function lastBroughtAt(Person $person): ?\DateTimeImmutable
    {
        if (! $this->isInChargeElsewhere($person)) {
            return null;
        }
        $links = $this->links($person)->get();

        return $this->brought->at(
            array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->provider_id, $links->all()))),
            ImportKind::People->value,
            array_values(array_map(static fn (ImportLink $link): string => $link->source_reference, $links->all())),
            [$person->id],
        );
    }

    /**
     * The person's links from a source that is in use or closing.
     *
     * @param  Person  $person  The person.
     * @return Builder<ImportLink>
     */
    private function links(Person $person): Builder
    {
        return $this->columns->live(ImportLink::query())->where('kind', ImportLinkKind::Person->value)->where('person_id', $person->id)
            ->whereIn('provider_id', ProviderRecord::query()->select('id')->whereIn('state', [ProviderState::InUse->value, ProviderState::Closing->value]));
    }
}
