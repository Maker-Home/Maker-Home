<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\People\PersonNote;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * The admins' note about a person, as an include of their read (docs/design.md API-25, R577, ADM-2): one object, given
 * whole, as readPersonNote reads it, under the note's own permission, which no relationship gives.
 */
final readonly class PersonNoteInclude implements RecordInclude
{
    /**
     * @param  PersonNotes  $notes  The notes.
     */
    public function __construct(
        private PersonNotes $notes,
    ) {}

    /**
     * Its name: note.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Note;
    }

    /**
     * The permission of its read, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersPersonNoteView];
    }

    /**
     * It asks no reauthentication, as its read asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * Its read's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * The class Note of the person, which the note's fields are.
     */
    #[\Override]
    public function getVisibilityClass(): VisibilityClass
    {
        return VisibilityClass::Note;
    }

    /**
     * One: the note.
     */
    #[\Override]
    public function statements(): int
    {
        return 1;
    }

    /**
     * None: it is one object.
     */
    #[\Override]
    public function getListOperationId(): ?string
    {
        return null;
    }

    /**
     * None: it is one object.
     */
    #[\Override]
    public function size(): ?int
    {
        return null;
    }

    /**
     * The answer of its read.
     *
     * @return class-string<PersonNote>
     */
    #[\Override]
    public function resource(): string
    {
        return PersonNote::class;
    }

    /**
     * The person's note as it stands now.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PersonNote
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The note is an include of a person.');
        }

        return PersonNote::read($record, $this->notes);
    }
}
