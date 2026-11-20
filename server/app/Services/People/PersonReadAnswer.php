<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Resources\People\Person as PersonAnswer;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A person as their read gives them to the caller, built again under the lock every writer of the people part
 * takes ({@see StandingPeople}), for the check of a write's `If-Match` (docs/design.md API-26, MEM-14): what
 * {@see ReadPerson} answers without includes, and nothing to a caller the read's permission does not reach for
 * that person ({@see ReadPermission}), who so drew no version. A person merged away is no record to answer.
 */
final readonly class PersonReadAnswer implements PathRecordAnswer
{
    /** The path parameter that names a person. */
    public const string PARAMETER = 'personId';

    /**
     * @param  PersonViews  $views  The read's view of the person.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares, for this person.
     */
    public function __construct(
        private PersonViews $views,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the person the path names, and answer them as their read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the person among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?PersonAnswer
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Person || ! $this->reads->holdsFor($caller, ReadPerson::class, $named)) {
            return null;
        }
        // The mode every writer of the person takes, so the check holds no stronger lock than the write it guards.
        $locked = Person::query()->whereKey($named->id)->whereNull('merged_into_person_id')->lock('for no key update')->first();

        return $locked === null ? null : PersonAnswer::of($this->views->of($locked, $caller));
    }
}
