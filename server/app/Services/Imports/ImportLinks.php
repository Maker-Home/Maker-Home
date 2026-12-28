<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The one place a link from a source's record to the local record it became is made, moved, ended or looked up (MIG-3).
 *
 * A link is made inside the transaction that makes or finds its local record, so the two are written
 * together or not at all, and is changed afterwards in two audited ways only: a merge moves it to the
 * person kept, and a membership's link is moved to the membership its record now belongs to. A person's
 * link keeps the chat account the import last tied, and a membership record's link the source's id of
 * the person it is of, so what the record placed follows that person. A link ends, audited, for one of the
 * reasons of {@see ImportLinkEnd}, and an ended link leads nowhere: every read answers live links alone, so
 * the record matches anew or is listed as not placed. A source's record is linked once per source and type,
 * so linking a record whose link ended makes that row live again. While the migrations that add a link's
 * end, its person or its digest are pending, those columns are neither read nor written.
 */
final readonly class ImportLinks
{
    /**
     * @param  ClockInterface  $clock  When a link ends.
     * @param  ImportLinkColumns  $columns  Which of the later columns are there, while their migration may be pending.
     */
    public function __construct(private ClockInterface $clock, private ImportLinkColumns $columns) {}

    /**
     * The link of one source's record, if there is one.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id for the record.
     */
    public function find(int $pluginId, ImportLinkType $type, string $externalId): ?ImportLink
    {
        return $this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->where('source_reference', $externalId)->first();
    }

    /**
     * The link of one source's record that has ended, if its record's link ended and is not live again;
     * none while the end of a link cannot be read. Held, the row is locked for the caller's transaction,
     * so a link made from it decides on what is stored: one another transaction made live meanwhile is
     * read once that transaction ends, and is then a live row.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id for the record.
     * @param  bool  $hold  Whether to lock the row until the caller's transaction ends.
     */
    public function ended(int $pluginId, ImportLinkType $type, string $externalId, bool $hold = false): ?ImportLink
    {
        if (! $this->columns->ends()) {
            return null;
        }
        $query = ImportLink::query()->where('plugin_id', $pluginId)->where('type', $type->value)->where('source_reference', $externalId)->whereNotNull('ended_at');

        return ($hold ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * The source's ids of every record of people that is live-linked to some people: what a refresh of one
     * person reads, with the membership records whose person is one of those records (MIG-29), so that a
     * person merged from two records keeps both.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<int>  $personIds  The people's row keys.
     * @return list<string> The source's ids for the people's records.
     */
    public function personReferences(int $pluginId, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        return array_values(array_map(strval(...), $this->live()->where('plugin_id', $pluginId)->where('type', ImportLinkType::Person->value)
            ->whereIn('person_id', $personIds)->orderBy('id')->pluck('source_reference')->all()));
    }

    /**
     * The source's ids of the records of people live-linked to each of some people, in one statement.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<int>  $personIds  The people's row keys.
     * @return array<int, list<string>> By the people's row keys; a person linked to none is left out.
     */
    public function personReferencesOf(int $pluginId, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $references = [];
        foreach ($this->live()->where('plugin_id', $pluginId)->where('type', ImportLinkType::Person->value)->whereIn('person_id', $personIds)->orderBy('id')->get(['person_id', 'source_reference']) as $link) {
            $references[(int) $link->person_id][] = (string) $link->source_reference;
        }

        return $references;
    }

    /**
     * End a live link, inside the caller's transaction: it leads nowhere from now on.
     *
     * @param  ImportLink  $link  The link, live.
     * @param  ImportLinkEnd  $why  Why it ends.
     *
     * @throws \LogicException When it has ended already, or while a link's end cannot be written.
     */
    public function end(ImportLink $link, ImportLinkEnd $why): ImportLink
    {
        if (! $this->canEnd()) {
            throw new \LogicException('A link ends only once the column of its end is there.');
        }
        if (! $link->isLive()) {
            throw new \LogicException('A link ends once.');
        }
        $link->ended_at = CarbonImmutable::instance($this->clock->now());
        $link->end_type = $why;
        $link->save();

        return $link;
    }

    /**
     * Whether a link can be ended, which it cannot while the migration that adds its end is pending.
     */
    public function canEnd(): bool
    {
        return $this->columns->ends();
    }

    /**
     * Whether a link can be linked or undone by hand: not while the migration that adds a link's end is
     * pending, nor the one that keeps the person of a membership record's link, without which an undoing
     * could not find the membership links that follow the person.
     */
    public function canSettleByHand(): bool
    {
        return $this->columns->ends() && $this->columns->keepsPerson();
    }

    /**
     * Whether a link can end because its membership was ended for a move to another plan, which it
     * cannot while the migration that allows that end is pending.
     */
    public function canEndForMove(): bool
    {
        return $this->columns->endsForMove();
    }

    /**
     * Whether a link can end because the source stopped giving its record, which it cannot while the
     * migration that allows that end is pending.
     */
    public function canEndGone(): bool
    {
        return $this->columns->endsAs(ImportLinkEnd::Gone);
    }

    /**
     * Whether a link can end for a reason, which it cannot while the migration that allows that end is
     * pending.
     *
     * @param  ImportLinkEnd  $why  The end.
     */
    public function canEndAs(ImportLinkEnd $why): bool
    {
        return $this->columns->endsAs($why);
    }

    /**
     * The live links of the membership records of some of a source's people, by the source's ids for the
     * people's records, in the order they were made; none while a link keeps no person.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $personReferences  The source's ids for the people's records.
     * @return list<ImportLink>
     */
    public function ofPersonRecords(int $pluginId, array $personReferences): array
    {
        if ($personReferences === [] || ! $this->columns->keepsPerson()) {
            return [];
        }

        return array_values($this->live()->where('plugin_id', $pluginId)->where('type', ImportLinkType::Membership->value)->whereIn('person_reference', $personReferences)->orderBy('id')->get()->all());
    }

    /**
     * End, as left the household, every live link of a person's membership records that leads to a
     * membership covering a household they leave, inside the transaction that takes them out (MIG-3):
     * whether or not those records came in the run, so the household's membership is theirs no more.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  int  $householdId  The household's row key.
     * @param  list<string>  $personReferences  The source's ids for the person's records.
     * @return list<ImportLink> The links ended.
     */
    public function leaveHousehold(int $pluginId, int $householdId, array $personReferences): array
    {
        if (! $this->canEnd()) {
            return [];
        }
        $covering = array_fill_keys(Membership::query()->where('household_id', $householdId)->pluck('id')->all(), true);
        $ended = [];
        foreach ($this->ofPersonRecords($pluginId, $personReferences) as $link) {
            if (isset($covering[$link->localId()])) {
                $ended[] = $this->end($link, ImportLinkEnd::LeftHousehold);
            }
        }

        return $ended;
    }

    /**
     * The source's id for the person whose record a membership record's link is of; null for none known.
     *
     * @param  ImportLink  $link  The link, of a membership.
     */
    public function personReferenceOf(ImportLink $link): ?string
    {
        return $this->columns->keepsPerson() ? $link->person_reference : null;
    }

    /**
     * The live links of the membership records that lead to some memberships, from one source.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<int>  $membershipIds  The memberships' row keys.
     * @return list<ImportLink>
     */
    public function toMemberships(int $pluginId, array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        return array_values($this->live()->where('plugin_id', $pluginId)->where('type', ImportLinkType::Membership->value)->whereIn('membership_id', $membershipIds)->orderBy('id')->get()->all());
    }

    /**
     * The link that names a local record, from one source, if there is one.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  int  $localId  The local record's row key.
     */
    public function to(int $pluginId, ImportLinkType $type, int $localId): ?ImportLink
    {
        return $this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->where($type->column(), $localId)->orderBy('id')->first();
    }

    /**
     * Whether a local record is linked from a source.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  int  $localId  The local record's row key.
     */
    public function isLinked(int $pluginId, ImportLinkType $type, int $localId): bool
    {
        return $this->to($pluginId, $type, $localId) !== null;
    }

    /**
     * Of some people, those a person's record of any source leads to by a link that has not ended: the
     * people an import brought, as against those who joined here. One statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> Their row keys, in ascending order.
     */
    public function broughtAmong(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), ImportLink::query()->where('type', ImportLinkType::Person->value)->whereNull('ended_at')
            ->whereIn('person_id', array_values(array_unique($personKeys)))->distinct()->orderBy('person_id')->pluck('person_id')->all()));
    }

    /**
     * Link a source's record to a local record. Called inside the transaction that made or found it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id for the record.
     * @param  int  $localId  The local record's row key.
     * @param  ?string  $personReference  For a membership's record, the source's id for its person's record; null otherwise.
     */
    public function link(int $pluginId, ImportLinkType $type, string $externalId, int $localId, ?string $personReference = null): ImportLink
    {
        $ended = $this->ended($pluginId, $type, $externalId);
        if ($ended !== null) {
            // A source's record is linked once per source and type: its ended row leads to the new record.
            $ended->setAttribute($type->column(), $localId);
            $ended->ended_at = null;
            $ended->end_type = null;
            $ended->linked_chat_account = null;
            $this->keepPerson($ended, $personReference);
            $ended->save();

            return $ended;
        }
        $link = new ImportLink([
            'plugin_id' => $pluginId,
            'type' => $type,
            'source_reference' => $externalId,
            'person_id' => $type === ImportLinkType::Person ? $localId : null,
            'household_id' => $type === ImportLinkType::Household ? $localId : null,
            'membership_id' => $type === ImportLinkType::Membership ? $localId : null,
            'linked_chat_account' => null,
            // A session's or a registration's column is written only for a link of its type, so a link of another type is made while its migration is pending.
            ...($type === ImportLinkType::Event ? ['session_id' => $localId] : []),
            ...($type === ImportLinkType::Registration ? ['registration_id' => $localId] : []),
            ...($type === ImportLinkType::Certification ? ['certification_id' => $localId] : []),
            ...($type === ImportLinkType::Plan ? ['plan_id' => $localId] : []),
            ...($type === ImportLinkType::Program ? ['program_id' => $localId] : []),
        ]);
        $this->keepPerson($link, $personReference);
        $link->save();

        return $link;
    }

    /**
     * Name the person of a membership record's link, where the column is there.
     *
     * @param  ImportLink  $link  The link, unsaved.
     * @param  ?string  $personReference  The source's id for the person's record; null for none.
     */
    private function keepPerson(ImportLink $link, ?string $personReference): void
    {
        if ($this->columns->keepsPerson() && $link->type === ImportLinkType::Membership) {
            $link->person_reference = $personReference;
        }
    }

    /**
     * Move a membership's link to another membership, inside the transaction that placed the record anew.
     *
     * @param  ImportLink  $link  The link, of a membership.
     * @param  int  $membershipId  The membership's row key it now names.
     *
     * @throws \LogicException When the link is not of a membership.
     */
    public function repoint(ImportLink $link, int $membershipId): ImportLink
    {
        if ($link->type !== ImportLinkType::Membership) {
            throw new \LogicException('Only a membership\'s link is moved to another record.');
        }
        $link->membership_id = $membershipId;
        $link->save();

        return $link;
    }

    /**
     * Link a source's membership record to a membership, moving the link it has where it has one.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $externalId  The source's id for the record.
     * @param  int  $membershipId  The membership's row key.
     * @param  string  $personReference  The source's id for the record of the person the record is of, which the link keeps.
     */
    public function linkMembership(int $pluginId, string $externalId, int $membershipId, string $personReference): ImportLink
    {
        $link = $this->find($pluginId, ImportLinkType::Membership, $externalId);
        if ($link === null) {
            return $this->link($pluginId, ImportLinkType::Membership, $externalId, $membershipId, $personReference);
        }
        if ($this->columns->keepsPerson() && $link->person_reference !== $personReference) {
            $link->person_reference = $personReference;
            if ($link->membership_id === $membershipId) {
                $link->save();
            }
        }

        return $link->membership_id === $membershipId ? $link : $this->repoint($link, $membershipId);
    }

    /**
     * The links of a type from a source that name a record the source did not give in a run, in the
     * order they were made.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<string>  $externalIds  The source's ids it gave.
     * @return list<ImportLink>
     */
    public function notAmong(int $pluginId, ImportLinkType $type, array $externalIds): array
    {
        $given = array_fill_keys($externalIds, true);
        $gone = [];
        foreach ($this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->lazyById(1000) as $link) {
            if (! isset($given[$link->source_reference])) {
                $gone[] = $link;
            }
        }

        return $gone;
    }

    /**
     * The local records every live link of a type leads to, from any source, each once.
     *
     * @param  ImportLinkType  $type  The type.
     * @return list<int> The local records' row keys, in order.
     */
    public function linkedOfTypeFromAnySource(ImportLinkType $type): array
    {
        $linked = [];
        foreach ($this->live()->where('type', $type->value)->orderBy('id')->get() as $link) {
            $linked[$link->localId()] = true;
        }
        $keys = array_keys($linked);
        sort($keys);

        return $keys;
    }

    /**
     * Every live link of a type from a source, as the local record each names, by the source's id.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @return array<string, int> The local record's row key, by the source's id.
     */
    public function linkedOfType(int $pluginId, ImportLinkType $type): array
    {
        $linked = [];
        foreach ($this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->orderBy('id')->get() as $link) {
            $linked[(string) $link->source_reference] = $link->localId();
        }

        return $linked;
    }

    /**
     * How many of some source ids are linked.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<string>  $externalIds  The source's ids.
     */
    public function countLinked(int $pluginId, ImportLinkType $type, array $externalIds): int
    {
        $linked = 0;
        foreach (array_chunk(array_values(array_unique($externalIds)), 1000) as $chunk) {
            $linked += $this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->whereIn('source_reference', $chunk)->count();
        }

        return $linked;
    }

    /**
     * Which of some source ids are linked.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<string>  $externalIds  The source's ids.
     * @return array<string, true> The source's ids that are linked, as keys.
     */
    public function linkedAmong(int $pluginId, ImportLinkType $type, array $externalIds): array
    {
        $linked = [];
        foreach (array_chunk(array_values(array_unique($externalIds)), 1000) as $chunk) {
            foreach ($this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->whereIn('source_reference', $chunk)->pluck('source_reference') as $reference) {
                $linked[(string) $reference] = true;
            }
        }

        return $linked;
    }

    /**
     * The live links of some source ids, one statement for each thousand.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<string>  $externalIds  The source's ids.
     * @return array<string, ImportLink> By the source's ids; one not linked is left out.
     */
    public function linksAmong(int $pluginId, ImportLinkType $type, array $externalIds): array
    {
        $links = [];
        foreach (array_chunk(array_values(array_unique($externalIds)), 1000) as $chunk) {
            foreach ($this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->whereIn('source_reference', $chunk)->get() as $link) {
                $links[(string) $link->source_reference] = $link;
            }
        }

        return $links;
    }

    /**
     * How many links of a type from a source name a record the source did not give in a run.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<string>  $externalIds  The source's ids it gave.
     */
    public function countNotAmong(int $pluginId, ImportLinkType $type, array $externalIds): int
    {
        $all = $this->live()->where('plugin_id', $pluginId)->where('type', $type->value)->count();

        return $all - $this->countLinked($pluginId, $type, $externalIds);
    }

    /**
     * A query over the links that still lead to their records.
     *
     * @return Builder<ImportLink>
     */
    private function live(): Builder
    {
        return $this->columns->live(ImportLink::query());
    }
}
