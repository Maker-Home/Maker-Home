<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\CallerType;
use App\Models\People\Person;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\SeenClasses;
use App\Support\PublicId;

/**
 * Whom a caller may be told of where an answer mentions a person (docs/design.md SEC-10, R129): a person signed
 * in and an integration key are told of every person a record they read mentions, which opens nothing of that
 * person, so a holding of a role, who started a run or who took an item is read by its own permission alone; a
 * caller not signed in is told only of its own person, as the answer writer gives a mention
 * ({@see AnswerWriter}). Addressing a person, by a path or a body, is never asked here but of
 * {@see PersonReads}.
 */
final readonly class HoldingNames
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees of a person.
     * @param  SeenClasses  $seen  Keeps what the caller sees of each person for their request, so the answer does not ask it again.
     */
    public function __construct(private PermissionAnswer $permissions, private SeenClasses $seen) {}

    /**
     * Whether the caller is told of a person an answer mentions, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function shownTo(Caller $caller): \Closure
    {
        $byId = $this->idsShownTo($caller);

        return static fn (Person $person): bool => $byId($person->publicId());
    }

    /**
     * Whether the caller is told of a person known by their id that an answer mentions, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(PublicId): bool
     */
    public function idsShownTo(Caller $caller): \Closure
    {
        if (in_array($caller->type(), [CallerType::Person, CallerType::Key], true)) {
            return static fn (PublicId $personId): bool => true;
        }

        return fn (PublicId $personId): bool => $this->seen->of($caller, $personId, fn (): array => $this->permissions->visibleClasses($caller, $personId)) !== [];
    }
}
