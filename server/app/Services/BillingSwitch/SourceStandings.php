<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Enums\BillingSwitch\SourceRenewal;
use App\Enums\Imports\ImportRunState;
use App\Models\Imports\ImportedMembershipRecord;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Support\BillingSwitch\SourceStanding;

/**
 * What the import source says of each of some memberships now (docs/design.md MIG-14, MIG-29, MIG-23),
 * asked of the import part alone, for whichever import source is in use: no source is named (P3). The
 * records that lead to a membership are its live links' records; for a household's membership, those of
 * the person who pays for it now, the one record that writes it (R87), as the import's freshness reads
 * them. How it renews and the day it is paid through come from the source's own record of each, kept by
 * the import as the source gave it, and when it was last brought from the source's runs. Everything is
 * read in a fixed number of statements however many memberships are asked about: a few for each source.
 * It writes nothing.
 */
final readonly class SourceStandings
{
    /**
     * @param  ImportRuns  $runs  The sources in use, and whether a run of one waits or runs.
     * @param  ImportLinks  $links  The live links that lead to each membership.
     * @param  ImportedMembershipRecords  $records  What the source says of each record.
     * @param  MembershipImportFreshness  $freshness  When the source last brought each membership.
     */
    public function __construct(
        private ImportRuns $runs,
        private ImportLinks $links,
        private ImportedMembershipRecords $records,
        private MembershipImportFreshness $freshness,
    ) {}

    /**
     * What the source says of each membership, by its row key.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  array<int, Person>  $payers  Who pays for each, by the membership's row key.
     * @return array<int, SourceStanding>
     */
    public function of(array $memberships, array $payers): array
    {
        $keys = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $households = [];
        foreach ($memberships as $membership) {
            if ($membership->household_id !== null) {
                $households[$membership->id] = $payers[$membership->id]->id;
            }
        }
        $linked = [];
        $kept = [];
        $running = [];
        foreach ($this->runs->sources() as $source) {
            $pluginId = $source->recordId;
            if ($pluginId === null) {
                continue;
            }
            $payerRecords = array_fill_keys($this->links->personReferences($pluginId, array_values(array_unique(array_values($households)))), true);
            $references = [];
            foreach ($this->links->toMemberships($pluginId, $keys) as $link) {
                $membershipId = (int) $link->membership_id;
                if (isset($households[$membershipId]) && ! $this->writes($link, $payerRecords)) {
                    continue;
                }
                $linked[$membershipId][$pluginId][] = $link->source_reference;
                $references[] = $link->source_reference;
            }
            $kept[$pluginId] = $this->records->ofEach($pluginId, array_values(array_unique($references)));
            $current = $this->runs->currentRun($pluginId);
            $running[$pluginId] = $current !== null && in_array($current->state, [ImportRunState::Waiting, ImportRunState::Running], true);
        }
        $brought = $this->freshness->getLastImportedAtByBiller($memberships);
        $standings = [];
        foreach ($memberships as $membership) {
            $theirs = $linked[$membership->id] ?? [];
            $records = [];
            $missing = false;
            foreach ($theirs as $pluginId => $references) {
                foreach ($references as $reference) {
                    $record = $kept[$pluginId][$reference] ?? null;
                    if ($record === null) {
                        $missing = true;
                    } else {
                        $records[] = $record;
                    }
                }
            }
            $standings[$membership->id] = new SourceStanding(
                array_map(intval(...), array_keys($theirs)),
                $brought[$membership->id] ?? null,
                array_filter(array_keys($theirs), static fn (int $pluginId): bool => $running[$pluginId] ?? false) !== [],
                self::renewalOf($records, $missing),
                self::paidThroughOf($records, $missing),
            );
        }

        return $standings;
    }

    /**
     * Whether a membership record's link is of the record that writes a household's membership: its
     * person's record is one of the payer's, or its person is not kept yet.
     *
     * @param  ImportLink  $link  The link.
     * @param  array<string, true>  $payerRecords  The source's ids of the payer's records.
     */
    private function writes(ImportLink $link, array $payerRecords): bool
    {
        $person = $this->links->personReferenceOf($link);

        return $person === null || isset($payerRecords[$person]);
    }

    /**
     * How some records say a membership renews.
     *
     * @param  list<ImportedMembershipRecord>  $records  The records kept.
     * @param  bool  $missing  Whether a record that leads to it has none kept.
     */
    private static function renewalOf(array $records, bool $missing): SourceRenewal
    {
        $says = array_map(static fn (ImportedMembershipRecord $record): ?bool => $record->renews_automatically, $records);

        return match (true) {
            in_array(true, $says, true) => SourceRenewal::Automatic,
            $missing || $records === [] || in_array(null, $says, true) => SourceRenewal::Unknown,
            default => SourceRenewal::ByHand,
        };
    }

    /**
     * The earliest last paid day some records give; null where one gives none, or none is kept.
     *
     * @param  list<ImportedMembershipRecord>  $records  The records kept.
     * @param  bool  $missing  Whether a record that leads to it has none kept.
     */
    private static function paidThroughOf(array $records, bool $missing): ?string
    {
        $days = array_map(static fn (ImportedMembershipRecord $record): ?string => $record->paid_through, $records);
        if ($missing || $days === [] || in_array(null, $days, true)) {
            return null;
        }

        return min(array_map(strval(...), $days));
    }
}
