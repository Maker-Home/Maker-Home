<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Programs\ProgramInclude;
use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The chat channels synced with the people who completed a program, as an include of its read (docs/design.md API-25,
 * R577, SLK-4): the first page of the list of directory syncs with the set completedProgram and the program as its
 * filters, by the channel's name, fifty to a page, which listDirectorySyncs goes on from with the same filters.
 */
final readonly class ProgramDirectorySyncsInclude implements KeptByFilter, RecordInclude
{
    /** How many syncs the include holds. */
    public const int SIZE = 50;

    /**
     * @param  DirectorySyncs  $channels  The syncs.
     * @param  DirectorySyncResources  $resources  Each row.
     */
    public function __construct(
        private DirectorySyncs $channels,
        private DirectorySyncResources $resources,
    ) {}

    /**
     * Its name: directorySyncs.
     */
    #[\Override]
    public function name(): ProgramInclude
    {
        return ProgramInclude::DirectorySyncs;
    }

    /**
     * The list's own permission, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesDirectorySyncView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The syncs, and the sets and records they name. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 6;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listDirectorySyncs';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * The list's filters set, completedProgram, and recordId, the program read.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['set', 'recordId'];
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the program's syncs, with the list's total.
     *
     * @param  object  $record  The program, a {@see Program}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<DirectorySync>|Refusal
     *
     * @throws \LogicException When the record is not a program.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Program) {
            throw new \LogicException('The directory syncs are an include of a program.');
        }
        $page = $this->channels->page(new PageRequest(null, self::SIZE, returnTotalSize: true), PeopleSetKey::CompletedProgram, $record->public_id);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->many($page->items));
    }
}
