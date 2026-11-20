<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordAnswer;
use App\Http\Resources\People\Person as PersonAnswer;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;

/**
 * The person a merge keeps, as their read gives them to the caller, for the check of the merge's `If-Match`
 * (docs/design.md API-26, MEM-14): the person's own answer ({@see PersonReadAnswer}), taken after both
 * people's ledger locks, the first step of the ledger's one order ({@see Ledger}) that the merge itself takes
 * first, so the check holds the kept person's row no sooner than the merge would. The person merged in is
 * the one the request's body names; an id that names nobody takes no lock, and the merge refuses it.
 */
final readonly class PersonMergeAnswer implements PathRecordAnswer
{
    /** The name a merge's `If-Match` is declared of. */
    public const string NAME = 'personMerge';

    /** The field of a merge's body that names the person merged in. */
    private const string MERGED = 'mergedPersonId';

    /**
     * @param  PersonReadAnswer  $people  The kept person's answer, under their row's lock.
     * @param  Ledger  $ledger  Both people's ledger locks.
     * @param  Request  $request  The merge's request, whose body names the person merged in.
     */
    public function __construct(
        private PersonReadAnswer $people,
        private Ledger $ledger,
        private Request $request,
    ) {}

    /**
     * Take both people's ledger locks, then lock the kept person and answer them as their read would.
     *
     * @param  ResolvedPath  $path  The path's records, the kept person among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?PersonAnswer
    {
        $kept = $path->records[PersonReadAnswer::PARAMETER] ?? null;
        if (! $kept instanceof Person) {
            return null;
        }
        $mergedId = $this->request->input(self::MERGED);
        $merged = is_string($mergedId) ? Person::query()->where('public_id', $mergedId)->value('id') : null;
        $this->ledger->lockLedgersOf([], array_values(array_filter([$kept->id, is_int($merged) ? $merged : null])));

        return $this->people->lockAndAnswer($path, $caller);
    }
}
