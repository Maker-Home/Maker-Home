<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A session's signature requests as an include of its read (docs/design.md API-25, R577, AGR-6, POR-12): the
 * first page of the requests made at its check-ins, newest first, fifty to a page, each with where it stands,
 * whom it is for and who made it, which listSessionSignatureRequests goes on from. Both build their page here,
 * so a page and its cursor are the same wherever they are read. Never a code's secret.
 */
final readonly class SessionSignatureRequestsInclude implements RecordInclude
{
    /**
     * @param  SignatureRequests  $requests  The requests.
     * @param  SignatureRequestResources  $resources  The answer of each.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestResources $resources,
    ) {}

    /**
     * One page of the session's requests, newest first.
     *
     * @param  Session  $session  The session.
     * @param  PageRequest  $page  The page asked for.
     * @return SignatureRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page): SignatureRequestList|Refusal
    {
        $found = $this->requests->page($session, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new SignatureRequestList($this->resources->of($found->items), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: signatureRequests.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::SignatureRequests;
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
     * The most statements that read the page, whatever the number of requests, as the person's own include of
     * them states it: the requests, where each stands, the people, the agreements and the makers, and for the
     * answers what each names. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 37;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listSessionSignatureRequests';
    }

    /**
     * Fifty, the list's own default page, which holds one request for each registration at most.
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
     * The first page of the session's requests, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): SignatureRequestList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The signature requests are an include of a session.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
