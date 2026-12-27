<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Broadcasts\BroadcastInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Models\Broadcasts\Broadcast;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The mailing lists a broadcast goes to, as an include of its read (API-25, MSG-4): the first page of the list of
 * them, each a reference, in the order they were chosen, fifty to a page, which listBroadcastMailingLists goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class BroadcastMailingListsInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 2;

    /**
     * @param  BroadcastRepository  $broadcasts  The lists a broadcast goes to.
     * @param  CursorPager  $pager  Pages the lists.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the broadcast's mailing lists, in the order they were chosen.
     *
     * @return Page<Reference>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Broadcast $broadcast, PageRequest $page): Page|Refusal
    {
        $lists = array_map(Reference::of(...), $this->broadcasts->listsOf($broadcast));

        return $this->pager->slice($lists, $page, static fn (Reference $list): string => $list->id->value, boundTo: 'broadcastMailingLists:'.$broadcast->public_id);
    }

    /**
     * Its name: mailingLists.
     */
    #[\Override]
    public function name(): BroadcastInclude
    {
        return BroadcastInclude::MailingLists;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesBroadcastView];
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
     * None: a broadcast is no person's record.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The lists chosen, and the lists they name.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listBroadcastMailingLists';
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
     * The first page of the broadcast's mailing lists, with the list's total.
     *
     * @param  object  $record  The broadcast, a {@see Broadcast}.
     * @return Page<Reference>|Refusal
     *
     * @throws \LogicException When the record is not a broadcast.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Broadcast) {
            throw new \LogicException('The mailing lists are an include of a broadcast.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
