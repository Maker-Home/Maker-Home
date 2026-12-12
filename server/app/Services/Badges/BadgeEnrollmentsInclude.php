<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Badges\BadgeEnrollment;
use App\Models\Badges\BadgeEnrollment as BadgeEnrollmentRecord;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's phones enrolled for the badge as an include of their read (docs/design.md API-25, R577, POR-5,
 * ACC-18): the first page of the list of them, the newest first, revoked ones included, at the list's own
 * default size, which listBadgeEnrollments goes on from. Both build their page here, so a page and its cursor
 * are the same wherever they are read.
 */
final readonly class BadgeEnrollmentsInclude implements RecordInclude
{
    /**
     * @param  BadgeEnrollments  $enrollments  The enrollments.
     */
    public function __construct(
        private BadgeEnrollments $enrollments,
    ) {}

    /**
     * One page of the person's enrollments.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<BadgeEnrollment>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->enrollments->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $lastUsed = $this->enrollments->lastUsed($found->items);

        return $found->withItems(array_map(static fn (BadgeEnrollmentRecord $enrollment): BadgeEnrollment => BadgeEnrollment::of($enrollment, $lastUsed[$enrollment->id] ?? null), $found->items));
    }

    /**
     * Its name: badgeEnrollments.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::BadgeEnrollments;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessBadgeEnrollmentView, Permission::AccessBadgeEnrollmentMineView];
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
     * None: the list names no private class of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Four: the page, and when each phone was last used, read once for the page. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 4;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listBadgeEnrollments';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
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
     * The first page of the person's enrollments, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<BadgeEnrollment>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The badge enrollments are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
