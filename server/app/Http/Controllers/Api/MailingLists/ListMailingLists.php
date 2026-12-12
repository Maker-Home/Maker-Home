<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\MailingLists\ListMailingListsRequest;
use App\Http\Resources\MailingLists\MailingListView;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\MailingListResources;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the mailing lists (docs/design.md MSG-3, MIG-25, W-57, API-25): the public's page to join a list, and
 * the admin's list of every list. The first made first.
 *
 * Anyone may call it, and it lists for each caller the lists they may read. A caller who holds the permission
 * to view the lists or to manage them is given every list, those not retired or the retired ones alone as asked, each whole, with its size now
 * and who is in charge of it. Anyone else, a caller with no credential, a link's token and a key without either
 * permission included, is given the lists that take a sign-up from the public (a subscribed list, open to the
 * public, in use and in this system's charge), each with its name, what it is for and nothing about who is on
 * it. A personal token lists what its person would.
 */
final readonly class ListMailingLists
{
    /**
     * @param  MailingListRepository  $lists  The lists.
     * @param  MailingListResources  $resources  The answer for each.
     * @param  Authorizer  $permissions  The words a caller is refused the permission to view the lists in.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private MailingListRepository $lists,
        private MailingListResources $resources,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the caller's lists.
     *
     * @param  ListMailingListsRequest  $request  The filter and the page.
     * @return Page<MailingListView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListMailingListsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $readsEvery = $this->lists->readsEvery($caller);
        if ($request->retired() && ! $readsEvery) {
            return $this->refused($caller);
        }
        $page = $this->lists->readable($readsEvery, $request->page(), $request->takesSignUps(), $request->retired());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->views($page->items, $readsEvery));
    }

    /**
     * The refusal of the retired lists to a caller who does not read every list: one with no credential is
     * asked to sign in, and anyone else is refused the permission to view the lists in the permission
     * function's words, counted as a refused permission is.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function refused(Caller $caller): Refusal
    {
        if ($caller->isNobody()) {
            return StandardRefusals::noCredential();
        }
        $result = $this->permissions->checkOperation($caller, Permission::MessagesMailingListView);
        $this->after->run(function () use ($caller): void {
            $this->refusals->countPermissionRefusal($caller->logName());
        });

        return $result instanceof Refusal ? $result : StandardRefusals::permissionMissing(Permission::MessagesMailingListView);
    }
}
