<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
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
 * refresh of any of them writes the household's membership. For a membership that covers a household,
 * the records leading to it are those of the person who pays for it now, the one record that writes it
 * (R87): with none of theirs live it reads as never brought, though the records of the others in it
 * still lead to it. Runs are purged after a time, so a membership no run has read since reads as never
 * brought. However many memberships are asked about, they are read in a fixed number of statements.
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
    public function getLastImportedAt(array $memberships): array
    {
        return $this->broughtAt($memberships, array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->isInChargeElsewhere())));
    }

    /**
     * When the source last brought each membership, whoever bills it.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function getLastImportedAtByBiller(array $memberships): array
    {
        return $this->broughtAt($memberships, $memberships);
    }

    /**
     * When the source last brought each of some memberships, asked only of those given as asked; every
     * other is answered as never brought.
     *
     * @param  list<Membership>  $memberships  The memberships answered.
     * @param  list<Membership>  $billed  Those of them asked about.
     * @return array<int, ?\DateTimeImmutable>
     */
    private function broughtAt(array $memberships, array $billed): array
    {
        $answers = [];
        foreach ($memberships as $membership) {
            $answers[$membership->id] = null;
        }
        if ($billed === []) {
            return $answers;
        }
        $links = [];
        foreach ($this->columns->live(ImportLink::query())->where('type', ImportLinkType::Membership->value)->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $billed))->get() as $link) {
            $links[(int) $link->membership_id][] = $link;
        }
        $households = array_values(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $billed)));
        $payers = Household::query()->whereKey($households)->pluck('payer_person_id', 'id')->all();
        $placed = [];
        foreach (HouseholdMember::query()->whereIn('household_id', $households)->get() as $place) {
            $placed[$place->household_id][] = $place->person_id;
        }
        $payerRecords = $this->recordsOf(array_values(array_unique(array_values($payers))));
        $asked = [];
        foreach ($billed as $membership) {
            $theirs = $links[$membership->id] ?? [];
            if ($membership->household_id !== null && $this->columns->keepsPerson()) {
                $payer = $payers[$membership->household_id] ?? null;
                $written = $payerRecords[$payer ?? 0] ?? [];
                $theirs = array_values(array_filter($theirs, static fn (ImportLink $link): bool => isset($written[$link->plugin_id][(string) $link->person_reference])));
            }
            if ($theirs === []) {
                continue;
            }
            $people = [$membership->person_id];
            if ($membership->household_id !== null) {
                $people = [...$people, ...array_filter([$payers[$membership->household_id] ?? null]), ...($placed[$membership->household_id] ?? [])];
            }
            $asked[$membership->id] = [
                'pluginIds' => array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->plugin_id, $theirs))),
                'type' => ImportType::Memberships->value,
                'references' => array_map(static fn (ImportLink $link): string => $link->source_reference, $theirs),
                'personIds' => array_values(array_unique(array_map(intval(...), $people))),
            ];
        }
        foreach (array_combine(array_keys($asked), $this->brought->atEach(array_values($asked))) as $membershipId => $at) {
            $answers[$membershipId] = $at;
        }

        return $answers;
    }

    /**
     * The source's ids of the live records of some people, by person and source: whose membership
     * records a household's membership is written from.
     *
     * @param  list<int>  $personIds  The people's row keys.
     * @return array<int, array<int, array<string, true>>> By the person's row key, then the source's plugin record.
     */
    private function recordsOf(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $records = [];
        foreach ($this->columns->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->whereIn('person_id', $personIds)->get() as $link) {
            $records[(int) $link->person_id][$link->plugin_id][$link->source_reference] = true;
        }

        return $records;
    }
}
