<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The links from a source's records to the local records they became (docs/design.md MIG-3): the one
 * place a link is made, moved or looked up. A link is made inside the transaction that makes or finds its
 * local record, so a record and its link are written together or not at all. It is changed afterwards in
 * two ways only, each audited: a merge moves it to the person kept, and {@see repoint()} moves a
 * membership's link to the membership the record now belongs to, as when its person moved to another
 * household. A person's link also keeps the chat account the import last tied its person to.
 *
 * A link ends, audited, in three ways ({@see end()}, {@see ImportLinkEnd}), and an ended link leads
 * nowhere: every read here answers live links alone, so its record matches anew or is listed as not
 * placed, and what it led to is no longer the source's. A source's record is linked once per source and
 * kind, so linking a record whose link ended makes that row live again, naming its new record.
 */
final readonly class ImportLinks
{
    /**
     * @param  ClockInterface  $clock  When a link ends.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * The link of one source's record, if there is one.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  string  $outsideId  The source's id for the record.
     */
    public function find(int $providerId, ImportLinkKind $kind, string $outsideId): ?ImportLink
    {
        return self::live()->where('provider_id', $providerId)->where('kind', $kind->value)->where('source_reference', $outsideId)->first();
    }

    /**
     * The link of one source's record that has ended, if its record's link ended and is not live again.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  string  $outsideId  The source's id for the record.
     */
    public function ended(int $providerId, ImportLinkKind $kind, string $outsideId): ?ImportLink
    {
        return ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->where('source_reference', $outsideId)->whereNotNull('ended_at')->first();
    }

    /**
     * The source's ids of every record of people that is live-linked to some people: what a refresh of one
     * person reads, with the membership records whose person is one of those records (MIG-29), so that a
     * person merged from two records keeps both.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<int>  $personIds  The people's row keys.
     * @return list<string> The source's ids for the people's records.
     */
    public function personReferences(int $providerId, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        return array_values(array_map(strval(...), self::live()->where('provider_id', $providerId)->where('kind', ImportLinkKind::Person->value)
            ->whereIn('person_id', $personIds)->orderBy('id')->pluck('source_reference')->all()));
    }

    /**
     * End a live link, inside the caller's transaction: it leads nowhere from now on.
     *
     * @param  ImportLink  $link  The link, live.
     * @param  ImportLinkEnd  $why  Why it ends.
     *
     * @throws \LogicException When it has ended already.
     */
    public function end(ImportLink $link, ImportLinkEnd $why): ImportLink
    {
        if (! $link->isLive()) {
            throw new \LogicException('A link ends once.');
        }
        $link->ended_at = CarbonImmutable::instance($this->clock->now());
        $link->end_kind = $why;
        $link->save();

        return $link;
    }

    /**
     * The live links of the membership records that lead to some memberships, from one source.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<int>  $membershipIds  The memberships' row keys.
     * @return list<ImportLink>
     */
    public function toMemberships(int $providerId, array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        return array_values(self::live()->where('provider_id', $providerId)->where('kind', ImportLinkKind::Membership->value)->whereIn('membership_id', $membershipIds)->orderBy('id')->get()->all());
    }

    /**
     * The link that names a local record, from one source, if there is one.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  int  $localId  The local record's row key.
     */
    public function to(int $providerId, ImportLinkKind $kind, int $localId): ?ImportLink
    {
        return self::live()->where('provider_id', $providerId)->where('kind', $kind->value)->where($kind->column(), $localId)->orderBy('id')->first();
    }

    /**
     * Whether a local record is linked from a source.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  int  $localId  The local record's row key.
     */
    public function isLinked(int $providerId, ImportLinkKind $kind, int $localId): bool
    {
        return $this->to($providerId, $kind, $localId) !== null;
    }

    /**
     * Link a source's record to a local record. Called inside the transaction that made or found it.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  string  $outsideId  The source's id for the record.
     * @param  int  $localId  The local record's row key.
     */
    public function link(int $providerId, ImportLinkKind $kind, string $outsideId, int $localId): ImportLink
    {
        $ended = $this->ended($providerId, $kind, $outsideId);
        if ($ended !== null) {
            // A source's record is linked once per source and kind: its ended row leads to the new record.
            $ended->setAttribute($kind->column(), $localId);
            $ended->ended_at = null;
            $ended->end_kind = null;
            $ended->tied_chat_account = null;
            $ended->save();

            return $ended;
        }
        $link = new ImportLink([
            'provider_id' => $providerId,
            'kind' => $kind,
            'source_reference' => $outsideId,
            'person_id' => $kind === ImportLinkKind::Person ? $localId : null,
            'household_id' => $kind === ImportLinkKind::Household ? $localId : null,
            'membership_id' => $kind === ImportLinkKind::Membership ? $localId : null,
            'tied_chat_account' => null,
        ]);
        $link->save();

        return $link;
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
        if ($link->kind !== ImportLinkKind::Membership) {
            throw new \LogicException('Only a membership\'s link is moved to another record.');
        }
        $link->membership_id = $membershipId;
        $link->save();

        return $link;
    }

    /**
     * Link a source's membership record to a membership, moving the link it has where it has one.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  string  $outsideId  The source's id for the record.
     * @param  int  $membershipId  The membership's row key.
     */
    public function linkMembership(int $providerId, string $outsideId, int $membershipId): ImportLink
    {
        $link = $this->find($providerId, ImportLinkKind::Membership, $outsideId);
        if ($link === null) {
            return $this->link($providerId, ImportLinkKind::Membership, $outsideId, $membershipId);
        }

        return $link->membership_id === $membershipId ? $link : $this->repoint($link, $membershipId);
    }

    /**
     * The links of a kind from a source that name a record the source did not give in a run, in the
     * order they were made.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  list<string>  $outsideIds  The source's ids it gave.
     * @return list<ImportLink>
     */
    public function notAmong(int $providerId, ImportLinkKind $kind, array $outsideIds): array
    {
        $given = array_fill_keys($outsideIds, true);
        $gone = [];
        foreach (self::live()->where('provider_id', $providerId)->where('kind', $kind->value)->lazyById(1000) as $link) {
            if (! isset($given[$link->source_reference])) {
                $gone[] = $link;
            }
        }

        return $gone;
    }

    /**
     * How many of some source ids are linked.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  list<string>  $outsideIds  The source's ids.
     */
    public function countLinked(int $providerId, ImportLinkKind $kind, array $outsideIds): int
    {
        $linked = 0;
        foreach (array_chunk(array_values(array_unique($outsideIds)), 1000) as $chunk) {
            $linked += self::live()->where('provider_id', $providerId)->where('kind', $kind->value)->whereIn('source_reference', $chunk)->count();
        }

        return $linked;
    }

    /**
     * How many links of a kind from a source name a record the source did not give in a run.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  list<string>  $outsideIds  The source's ids it gave.
     */
    public function countNotAmong(int $providerId, ImportLinkKind $kind, array $outsideIds): int
    {
        $all = self::live()->where('provider_id', $providerId)->where('kind', $kind->value)->count();

        return $all - $this->countLinked($providerId, $kind, $outsideIds);
    }

    /**
     * A query over the links that still lead to their records.
     *
     * @return Builder<ImportLink>
     */
    private static function live(): Builder
    {
        return ImportLink::query()->whereNull('ended_at');
    }
}
