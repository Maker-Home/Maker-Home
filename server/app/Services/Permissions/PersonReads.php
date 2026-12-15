<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\CallerType;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\RequestMemo;
use App\Support\Api\VisibleClasses;
use App\Support\PublicId;

/**
 * The one check of whether a caller may address a person (docs/design.md SEC-10, PRM-15): readPerson's rule,
 * `members.person.view` for every person, or the person's own record, or a relationship the mine twin names
 * (guardian, household adult, payer, student), with the caller's limits, a program limit among them, and the
 * scopes of their token; a token issued for one record (a link's, a hand-over's) reaches its own subject. A call that names a person, by its path or by its body, asks it here and nowhere else,
 * and gets the same answer for a person it may not read as for an id that names nobody. The answer is kept for
 * the request's caller, so a person asked about twice is worked out once. Within a request that only reads
 * ({@see RequestMemo}), a person a page already read is not read again by id ({@see self::known()}).
 */
final readonly class PersonReads
{
    /** The permissions that read a person: the every-record key and its mine twin. */
    public const array KEYS = [Permission::MembersPersonView, Permission::MembersPersonMineView];

    /** Where a person read for a request is kept, by public id. */
    private const string PERSON = self::class.'::person';

    /**
     * @param  RecordAuthorization  $authorization  The permission function, asked without stamping a use.
     * @param  VisibleClasses  $seen  What the request's caller was already answered.
     * @param  Authorizer  $classes  The classes a token issued for one record sees of its own subject. Where it
     *                               answers records too, as the permission function does, it is the one asked
     *                               in place of `$authorization`, so the person check and the rest of the request ask
     *                               one answer.
     * @param  RequestMemo  $memo  Keeps the people a request that only reads has read already.
     */
    public function __construct(
        private RecordAuthorization $authorization,
        private VisibleClasses $seen,
        private Authorizer $classes,
        private RequestMemo $memo,
    ) {}

    /**
     * Note the people a page has read, so that asking about one of them by id within a request that only reads
     * looks nobody up again.
     *
     * @param  list<Person>  $people  The people, as read.
     */
    public function known(array $people): void
    {
        foreach ($people as $person) {
            $this->memo->put(self::PERSON, $person->public_id, $person);
        }
    }

    /**
     * Whether the caller may address the person.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     */
    public function isAuthorized(Caller $caller, Person $person): bool
    {
        // A link's or a hand-over's token reaches its own subject as it always did, by the classes it sees of them (SEC-32).
        return $this->seen->holds($caller, $person, Permission::MembersPersonMineView, fn (): bool => $this->getAuthorization()->checkRecordUnstamped($caller, self::KEYS, $person) === true
            || ($caller->type() === CallerType::Nobody && $caller->personId !== null && $this->classes->visibleClasses($caller, $person->publicId()) !== []));
    }

    /**
     * Whether the caller reaches the person an id names, for an answer that holds a person read whole; false for
     * an id that names nobody. A caller who reads every person, or the person's own, is answered without the
     * person being looked up, so a read by such a caller costs nothing more; anyone else is asked as
     * {@see self::isAuthorized()} asks.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person's id.
     */
    public function isAuthorizedForId(Caller $caller, PublicId $personId): bool
    {
        if ($this->seen->holdsForEvery($caller, Permission::MembersPersonView, false, fn (): bool => $this->getAuthorization()->checkAllRecordsUnstamped($caller, Permission::MembersPersonView) === true)) {
            return true;
        }
        $read = static fn (): ?Person => Person::query()->where('public_id', $personId->value)->first();
        $person = $this->memo->one(self::PERSON, $personId->value, $read);
        // A record a step changed and did not save is read again.
        if ($person instanceof Person && $person->isDirty()) {
            $person = $read();
        }

        return $person instanceof Person && $this->isAuthorized($caller, $person);
    }

    /**
     * The answer that reaches records: the permission answer where it reaches them, else the permission function.
     */
    private function getAuthorization(): RecordAuthorization
    {
        return $this->classes instanceof RecordAuthorization ? $this->classes : $this->authorization;
    }
}
