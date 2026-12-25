<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;
use App\Services\Hardware\CheckInTabletResources;
use App\Services\Hardware\HardwarePointing;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Hardware\SessionHardware;
use App\Support\Refusal;

/**
 * The check-in tablets a session's page may point at it, as an include of its read (API-25, HW-11): the first
 * page of them, by name, which listSessionCheckInTablets goes on from, under its permission, and its mine twin,
 * which an instructor of the session holds. Both build their page here, held whole and paged by the shared pager,
 * so a page and its cursor are the same wherever they are read. A caller who does not reach the session's
 * tablets, as the list asks them, is not given it.
 */
final readonly class SessionCheckInTabletsInclude implements GrantedToSome, RecordInclude
{
    /** How many tablets the include holds. */
    public const int SIZE = 200;

    /**
     * @param  HardwarePointing  $pointing  The tablets, and which the caller reaches.
     * @param  CheckInTabletResources  $resources  Each row.
     * @param  RecordAuthorization  $permissions  Whether the caller reaches the session's tablets, asked without
     *                                            stamping a role's use.
     * @param  CursorPager  $pager  Pages the tablets.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletResources $resources,
        private RecordAuthorization $permissions,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the tablets, by name, each as it stands for the session.
     *
     * @param  Session  $session  The session whose page asks.
     * @param  PageRequest  $page  The page asked for.
     * @return CheckInTabletList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page): CheckInTabletList|Refusal
    {
        $listed = $this->pointing->pieces();
        $sliced = $this->pager->slice($listed['pieces'], $page, static fn (Hardware $tablet): string => $tablet->public_id, boundTo: 'checkInTablets:'.$session->public_id);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new CheckInTabletList($this->resources->of($sliced->items, $listed['reached'], $session), $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore);
    }

    /**
     * Whether the caller reaches the session's tablets, as the list asks before it reads.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $record instanceof Session && $this->permissions->checkRecordUnstamped($caller, [Permission::EventsCheckInTabletView, Permission::EventsCheckInTabletMineView], new SessionHardware($record)) === true;
    }

    /**
     * Its name: checkInTablets.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::CheckInTablets;
    }

    /**
     * The list's own permission, and its mine twin, which an instructor of the session holds.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsCheckInTabletView, Permission::EventsCheckInTabletMineView];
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
        return [TokenScope::Everything, TokenScope::EventsRead];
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
     * The tablets, where each is pointed, and their sessions.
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
        return 'listSessionCheckInTablets';
    }

    /**
     * Two hundred, the largest page of the list.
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
     * The first page of the tablets, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): CheckInTabletList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The check-in tablets are an include of a session.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
