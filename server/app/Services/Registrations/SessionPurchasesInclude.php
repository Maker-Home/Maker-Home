<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Purchases\Purchase;
use App\Http\Resources\Purchases\PurchaseList;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The open purchases of seats at a session, as an include of its read (docs/design.md API-25, R577, EVT-6): the first
 * page of listSessionPurchases in its own state, open, fifty to a page, which the list goes on from.
 */
final readonly class SessionPurchasesInclude implements RecordInclude
{
    /** How many purchases the include holds. */
    public const int SIZE = 50;

    /**
     * @param  SessionHolds  $holds  The purchases holding seats.
     */
    public function __construct(
        private SessionHolds $holds,
    ) {}

    /**
     * Its name: purchases.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::Purchases;
    }

    /**
     * The list's own permission, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionPurchaseView];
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
     * The purchases, and their people and lines. Two more count the list's total.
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
        return 'listSessionPurchases';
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
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the session's open purchases, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PurchaseList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The purchases are an include of a session.');
        }
        $page = $this->holds->page($record, PurchaseState::Open, new PageRequest(null, self::SIZE, returnTotalSize: true));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PurchaseList(array_map(Purchase::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
