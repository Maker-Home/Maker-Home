<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;

/**
 * When the import source last brought a membership it bills (docs/design.md MIG-25, MIG-29), derived from
 * its runs and never stored, as {@see ImportedRecordsBrought} answers it: the latest end of a finished
 * run, not a dry one, of a source a live link of whose leads to the membership, that read the whole
 * source and did not list every record leading to it as gone or not placed, or that brought up to date
 * its holder, its household's payer or anyone who has had a place in the household it covers, since a
 * refresh of any of them writes the household's membership. Runs are purged after a time, so a membership
 * no run has read since reads as never brought.
 */
final readonly class ImportedMembershipFreshness implements MembershipImportFreshness
{
    /**
     * @param  ImportedRecordsBrought  $brought  When a source last brought a record.
     * @param  ImportLinkColumns  $columns  Whether a link's end can be read yet.
     */
    public function __construct(private ImportedRecordsBrought $brought, private ImportLinkColumns $columns) {}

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
        $links = [];
        foreach ($this->columns->live(ImportLink::query())->where('kind', ImportLinkKind::Membership->value)->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $billed))->get() as $link) {
            $links[(int) $link->membership_id][] = $link;
        }
        $households = array_values(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $billed)));
        $payers = Household::query()->whereKey($households)->pluck('payer_person_id', 'id')->all();
        $placed = [];
        foreach (HouseholdMember::query()->whereIn('household_id', $households)->get() as $place) {
            $placed[$place->household_id][] = $place->person_id;
        }
        foreach ($billed as $membership) {
            $theirs = $links[$membership->id] ?? [];
            if ($theirs === []) {
                continue;
            }
            $people = [$membership->person_id];
            if ($membership->household_id !== null) {
                $people = [...$people, ...array_filter([$payers[$membership->household_id] ?? null]), ...($placed[$membership->household_id] ?? [])];
            }
            $answers[$membership->id] = $this->brought->at(
                array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->provider_id, $theirs))),
                ImportKind::Memberships->value,
                array_map(static fn (ImportLink $link): string => $link->source_reference, $theirs),
                array_values(array_unique(array_map(intval(...), $people))),
            );
        }

        return $answers;
    }
}
