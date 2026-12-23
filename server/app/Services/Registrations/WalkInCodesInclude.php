<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Registrations\WalkInCodeList;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A session's walk-in codes as an include of its read (API-25, EVT-40, POR-12): the first page of its
 * codes, newest first, ten to a page, each with where it stands, who made it and the registrations made with
 * it once used, which listWalkInCodes goes on from. Both build their page here, so a page and its cursor are
 * the same wherever they are read. Never a code's secret.
 */
final readonly class WalkInCodesInclude implements RecordInclude
{
    /** How many codes the include holds: the newest, which a card keeps the open ones of. */
    public const int SIZE = 10;

    /**
     * @param  WalkInCodes  $codes  The codes.
     * @param  WalkInCodeResources  $resources  The answer for each.
     */
    public function __construct(
        private WalkInCodes $codes,
        private WalkInCodeResources $resources,
    ) {}

    /**
     * One page of the session's codes, newest first.
     *
     * @param  Session  $session  The session.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, who is given the people registered with a code the roster gives
     *                          them.
     * @return WalkInCodeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not
     *                                give.
     */
    public function page(Session $session, PageRequest $page, Caller $caller): WalkInCodeList|Refusal
    {
        $found = $this->codes->page($session, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new WalkInCodeList($this->resources->listed($found->items, $caller, $session), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: walkInCodes.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::WalkInCodes;
    }

    /**
     * The list's own permission, and its mine twin, which an instructor of the session holds: the roster's.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsRosterView, Permission::EventsRosterMineView];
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
     * The codes, where each stands, their makers, the registrations made with them and the people the roster
     * gives the caller of those, read once for the page however many codes it holds. Two more count the list's
     * total.
     */
    #[\Override]
    public function statements(): int
    {
        return 20;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listWalkInCodes';
    }

    /**
     * Ten, the newest codes.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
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
     * The first page of the session's codes, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): WalkInCodeList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The walk-in codes are an include of a session.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
