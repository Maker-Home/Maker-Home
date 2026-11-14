<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ProviderState;
use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whether an import source is still in charge of a person's details (docs/design.md MIG-25, INT-15): while
 * the person is linked from a source that is in use or closing, by a link that has not ended, and does
 * not sign in here. A source
 * switched off, or kept for its history only, is in charge of nobody. A person who signs in here is in
 * charge of their own details, and the import leaves them, so this answers what the import does.
 *
 * When a source last brought the person is derived from its runs (MIG-29): the latest end of a finished
 * run that wrote, of the whole source or for this person. Runs are purged after a time, so a person no
 * run has read since reads as never brought.
 */
final readonly class ImportedDetailsCharge implements ContactDetailsCharge
{
    /**
     * @param  SignInAddresses  $signIns  Whether a person signs in here.
     * @param  WorkingStore  $store  Reads the runs.
     */
    public function __construct(private SignInAddresses $signIns, private WorkingStore $store) {}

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
        $finished = $this->store->table(WorkingTable::ImportRuns)
            ->whereIn('provider_id', $this->links($person)->select('provider_id')->getQuery())
            ->where('state', ImportRunState::Finished->value)
            ->where('dry_run', false)
            ->where(static fn (QueryBuilder $run): QueryBuilder => $run->whereNull('person_id')->orWhere('person_id', $person->id))
            ->max('finished_at');

        return is_string($finished) ? CarbonImmutable::parse($finished)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * The person's links from a source that is in use or closing.
     *
     * @param  Person  $person  The person.
     * @return Builder<ImportLink>
     */
    private function links(Person $person): Builder
    {
        return ImportLink::query()->whereNull('ended_at')->where('kind', ImportLinkKind::Person->value)->where('person_id', $person->id)
            ->whereIn('provider_id', ProviderRecord::query()->select('id')->whereIn('state', [ProviderState::InUse->value, ProviderState::Closing->value]));
    }
}
