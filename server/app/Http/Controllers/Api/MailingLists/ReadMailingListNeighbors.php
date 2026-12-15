<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\MailingLists\ReadMailingListNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListRepository;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Read where a mailing list stands in the list of mailing lists (docs/design.md ADM-1, MSG-3): the lists
 * before and after it under the list's own filter, the first made first, its place and the total, so that a
 * mailing list's page can step through the list. Each neighbor is named by its name, as the list's row names
 * it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call, under the one sight: a caller who views or manages
 * every list steps through every list, those not retired or the retired ones alone as asked; anyone else through the lists that take a
 * sign-up from the public. A list outside the caller's sight is refused as reading it refuses it, before
 * anything of the list is read: a caller with no credential is asked to sign in, and anyone else is refused
 * the permission to view the lists in the permission function's words, counted as a refused permission is.
 * An id that names no list is answered as reading it answers it: refused in the same words to a caller who
 * does not read every list, and not found to one who does, counted either way as reading it counts it, so
 * nobody tells a list outside their sight from an id of none. One the filter does not keep now holds its
 * place.
 */
final readonly class ReadMailingListNeighbors
{
    /**
     * @param  MailingListRepository  $lists  The lists.
     * @param  Authorizer  $permissions  The words a caller is refused the permission to view the lists in.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private MailingListRepository $lists,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * The list's place.
     *
     * @param  ReadMailingListNeighborsRequest  $request  The list's filter.
     * @param  MailingList  $mailingListId  The list the path named.
     * @return ListNeighbors|Refusal For a list the caller may not read, a refusal with code `noCredential` to a
     *                               caller with none, and otherwise `permissionMissing` naming
     *                               `messages.mailingList.view`.
     */
    public function __invoke(ReadMailingListNeighborsRequest $request, MailingList $mailingListId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $readsEvery = $this->lists->readsEvery($caller);
        if ($request->retired() && ! $readsEvery) {
            return $this->refused($caller);
        }
        $neighbors = $this->lists->neighbors($mailingListId, $readsEvery, $request->takesSignUps(), $request->retired());
        if ($neighbors === false) {
            return $this->refused($caller);
        }

        return ListNeighbors::of($neighbors->map(static fn (MailingList $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }

    /**
     * An id that names no list, answered as reading it answers it: the refusal of a list the caller may not
     * read to a caller who does not read every list, and not found to one who does, counted as a security
     * session either way. The route gives it as its answer to a missing record, which the step that resolves a
     * path asks of a public operation.
     *
     * @param  Caller  $caller  Who is asking.
     */
    public function unknownId(Caller $caller): Refusal
    {
        if (! $this->lists->readsEvery($caller)) {
            return $this->refused($caller);
        }
        $this->after->run(function () use ($caller): void {
            $this->refusals->countPermissionRefusal($caller->logName());
        });

        return StandardRefusals::notFound();
    }

    /**
     * The refusal of a list the caller may not read, as reading it refuses it.
     *
     * @param  Caller  $caller  Who is asking.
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
