<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;

/**
 * The links from a source's records to the local records they became (docs/design.md MIG-3): the one
 * place a link is made, moved or looked up. A link is made inside the transaction that makes or finds its
 * local record, so a record and its link are written together or not at all. It is changed afterwards in
 * two ways only, each audited: a merge moves it to the person kept, and {@see repoint()} moves a
 * membership's link to the membership the record now belongs to, as when its person moved to another
 * household. A person's link also keeps the chat account the import last tied its person to.
 */
final readonly class ImportLinks
{
    /**
     * The link of one source's record, if there is one.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  string  $outsideId  The source's id for the record.
     */
    public function find(int $providerId, ImportLinkKind $kind, string $outsideId): ?ImportLink
    {
        return ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->where('source_reference', $outsideId)->first();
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
        return ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->where($kind->column(), $localId)->orderBy('id')->first();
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
        foreach (ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->lazyById(1000) as $link) {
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
            $linked += ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->whereIn('source_reference', $chunk)->count();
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
        $all = ImportLink::query()->where('provider_id', $providerId)->where('kind', $kind->value)->count();

        return $all - $this->countLinked($providerId, $kind, $outsideIds);
    }
}
