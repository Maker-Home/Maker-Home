<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResource;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;

/**
 * The person a merge keeps, as their read gives them to the caller, for the check of the merge's `If-Match`
 * (docs/design.md API-26, MEM-14): the person's own answer ({@see PersonReadResource}), built under the locks the
 * merge itself takes, in its order. Both people's ledger locks come first, the first step of the ledger's one
 * order ({@see Ledger}); then both people's rows, `FOR UPDATE` and in row-key order, as the merge locks them
 * ({@see PersonMergeService::merge()}), so the merge's own locks find them held and no other writer of either
 * person waits on it out of order. The person merged in is the one the request's body names; an id that names
 * nobody takes no lock, and the merge refuses it. A person merged away already is no record to answer.
 */
final readonly class PersonMergeResource implements PathRecordResource
{
    /** The name a merge's `If-Match` is declared of. */
    public const string NAME = 'personMerge';

    /** The field of a merge's body that names the person merged in. */
    private const string MERGED = 'mergedPersonId';

    /**
     * @param  PersonReadResource  $people  The kept person's answer, as their read gives it.
     * @param  Ledger  $ledger  Both people's ledger locks.
     * @param  ConnectionResolverInterface  $connections  The transaction the locks are held in. Its default connection is asked at each call.
     * @param  Request  $request  The merge's request, whose body names the person merged in.
     */
    public function __construct(
        private PersonReadResource $people,
        private Ledger $ledger,
        private ConnectionResolverInterface $connections,
        private Request $request,
    ) {}

    /**
     * Take both people's ledger locks, then both people's rows in key order, and answer the kept person as their
     * read would; nothing where the read would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the kept person among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?PersonResource
    {
        $kept = $path->records[PersonReadResource::PARAMETER] ?? null;
        if (! $kept instanceof Person || ! $this->people->readsFor($caller, $kept)) {
            return null;
        }
        $mergedId = $this->request->input(self::MERGED);
        $merged = is_string($mergedId) ? Person::query()->where('public_id', $mergedId)->value('id') : null;
        $keys = array_values(array_unique(array_filter([$kept->id, is_int($merged) ? $merged : null])));
        $this->ledger->lockLedgersOf([], $keys);
        $standing = $this->connections->connection()->table('people')->whereIn('id', $keys)->whereNull('merged_into_person_id')
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
        if (! in_array($kept->id, array_map(intval(...), $standing), true)) {
            return null;
        }

        return $this->people->getResource($kept, $caller);
    }
}
