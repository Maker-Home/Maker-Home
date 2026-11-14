<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportRunState;
use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * When the import source last brought a membership it bills (docs/design.md MIG-25, MIG-29), derived from
 * its runs and never stored: the latest end of a finished run, not a dry one, of a source a live link of
 * whose leads to the membership, that read the whole source or brought its holder or its household's
 * payer up to date. Runs are purged after a time, so a membership no run has read since reads as never
 * brought.
 */
final readonly class ImportedMembershipFreshness implements MembershipImportFreshness
{
    /**
     * @param  WorkingStore  $store  Reads the runs.
     */
    public function __construct(private WorkingStore $store) {}

    /**
     * When the source last brought each membership.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function lastBroughtAt(array $memberships): array
    {
        $answers = [];
        $billed = array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->isInChargeElsewhere()));
        foreach ($memberships as $membership) {
            $answers[$membership->id] = null;
        }
        if ($billed === []) {
            return $answers;
        }
        $sources = [];
        foreach (ImportLink::query()->whereNull('ended_at')->where('kind', ImportLinkKind::Membership->value)->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $billed))->get() as $link) {
            $sources[(int) $link->membership_id][] = $link->provider_id;
        }
        $payers = Household::query()->whereKey(array_values(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $billed))))->pluck('payer_person_id', 'id')->all();
        foreach ($billed as $membership) {
            $providers = array_values(array_unique($sources[$membership->id] ?? []));
            if ($providers === []) {
                continue;
            }
            $people = array_values(array_unique(array_filter([$membership->person_id, $membership->household_id === null ? null : ($payers[$membership->household_id] ?? null)], static fn (?int $id): bool => $id !== null)));
            $finished = $this->store->table(WorkingTable::ImportRuns)
                ->whereIn('provider_id', $providers)
                ->where('state', ImportRunState::Finished->value)
                ->where('dry_run', false)
                ->where(static fn (Builder $run): Builder => $run->whereNull('person_id')->orWhereIn('person_id', $people))
                ->max('finished_at');
            $answers[$membership->id] = is_string($finished) ? CarbonImmutable::parse($finished)->utc()->toDateTimeImmutable() : null;
        }

        return $answers;
    }
}
