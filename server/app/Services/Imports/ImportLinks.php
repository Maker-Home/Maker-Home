<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;

/**
 * The links from a source's records to the local records they became (docs/design.md MIG-3): the one
 * place a link is made or looked up. A link is made inside the transaction that makes or finds its local
 * record, so a record and its link are written together or not at all; it is never changed afterwards,
 * but by a merge moving it to the person kept.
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
        ]);
        $link->save();

        return $link;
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
