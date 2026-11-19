<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Api\Caller;

/**
 * One merge as every part's {@see PersonReferenceHolder} is told of it (docs/design.md MEM-14): the
 * person merged, the person kept, whose sign-in survives, and who asked for it, so a part can refuse a
 * merge that the caller may not make (PRM-7).
 *
 * A part that keeps what belongs to a sign-in (a password, a second factor, a passkey, a session) keeps
 * the set of the person named in `keepSignInOf` and drops the other; it cannot work this out from the
 * contact points, which the people part's own holder has already moved by the time later holders run.
 */
final readonly class PersonMerge
{
    /**
     * @param  Person  $from  The person merged, who stands no longer once the merge commits.
     * @param  Person  $to  The person kept.
     * @param  ?Person  $keepSignInOf  Whose sign-in is kept, `from` or `to`; null when neither had one.
     * @param  ?Caller  $by  Who asked for the merge through the API; null where nobody calls it, as a
     *                       fixture builds sample data.
     * @param  ?ActedBy  $actedBy  Who the caller acts as, where a record the merge changes keeps who did it:
     *                             the caller's person, or an integration key that calls alone; null where
     *                             nobody calls it.
     */
    public function __construct(
        public Person $from,
        public Person $to,
        public ?Person $keepSignInOf,
        public ?Caller $by = null,
        public ?ActedBy $actedBy = null,
    ) {}

    /**
     * Whether the sign-in of the person merged is the one kept, so what belonged to the kept person's
     * own sign-in is dropped.
     */
    public function keepsSignInOfMerged(): bool
    {
        return $this->keepSignInOf !== null && $this->keepSignInOf->id === $this->from->id;
    }
}
