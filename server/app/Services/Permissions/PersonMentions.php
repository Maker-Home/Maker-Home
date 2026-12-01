<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\CallerType;
use App\Models\People\Person;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\SeenClasses;
use App\Support\PublicId;

/**
 * Whether a person a record mentions is given to the caller (docs/design.md SEC-10): a record mentioned inside
 * another is one standard reference, its id and name, given to every person signed in and every integration key
 * that reads the record that mentions it, and opening nothing of that person; a caller not signed in is given
 * only its own person. The answer writer asks it of every reference to a person ({@see AnswerWriter}), and an
 * answer that names a person by id alone asks it the same way. A record is read by its own permission, and
 * addressing a person, by a path or a body, is never asked here but of {@see PersonReads}.
 */
final readonly class PersonMentions
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes a caller not signed in sees of a person.
     * @param  SeenClasses  $seen  Keeps what the caller sees of each person for their request, so the answer does not ask it again.
     * @param  ?VisibleClassesOfMany  $many  Says it for many people at once; null to ask once a person.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private SeenClasses $seen,
        private ?VisibleClassesOfMany $many = null,
    ) {}

    /**
     * Whether the caller is given a mention of a person known by their id.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person mentioned.
     */
    public function given(Caller $caller, PublicId $personId): bool
    {
        return self::givesEveryone($caller)
            || $this->seen->of($caller, $personId, fn (): array => $this->permissions->visibleClasses($caller, $personId)) !== [];
    }

    /**
     * Whether the caller is given a mention of a person, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function givenTo(Caller $caller): \Closure
    {
        return fn (Person $person): bool => $this->given($caller, $person->publicId());
    }

    /**
     * Whether the caller is given a mention of a person known by their id, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(PublicId): bool
     */
    public function idsGivenTo(Caller $caller): \Closure
    {
        return fn (PublicId $personId): bool => $this->given($caller, $personId);
    }

    /**
     * The people of a list whose mention the caller is given, in its order: every one for a person signed in
     * and an integration key, and for a caller not signed in only its own, asked for them all at once.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<Person>
     */
    public function givenAmong(array $people, Caller $caller): array
    {
        if ($people === [] || self::givesEveryone($caller)) {
            return $people;
        }
        if ($this->many === null) {
            return array_values(array_filter($people, fn (Person $person): bool => $this->given($caller, $person->publicId())));
        }
        $classes = $this->many->visibleClassesOfMany($caller, $people);

        return array_values(array_filter($people, static fn (Person $person): bool => ($classes[$person->public_id] ?? []) !== []));
    }

    /**
     * Whether the caller is given a mention of every person: a person signed in and an integration key are.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function givesEveryone(Caller $caller): bool
    {
        return in_array($caller->type(), [CallerType::Person, CallerType::Key], true);
    }
}
