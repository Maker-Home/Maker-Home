<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\SignIn\SignInSession;
use App\Http\Resources\SignIn\SignInSessionList;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession as SignInSessionRecord;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's sign-in sessions as an include of their read (docs/design.md API-25, R577, SEC-21, POR-16): the
 * first page of the list of where they are signed in, at the list's own default size, which listSignInSessions
 * goes on from. Both build their page here, so a page and its cursor are the same wherever they are read. It
 * names the private class of the person as its list does, so a caller not shown that class is not given it.
 */
final readonly class SignInSessionsInclude implements RecordInclude
{
    /**
     * @param  SignInSessionService  $sessions  The sessions, and when each was last used.
     */
    public function __construct(
        private SignInSessionService $sessions,
    ) {}

    /**
     * One page of the person's sign-in sessions, the one the caller signed in with marked.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return SignInSessionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page, Caller $caller): SignInSessionList|Refusal
    {
        $found = $this->sessions->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $current = $caller->signInSessionId?->value;
        // When each was last used is read once for the page.
        $used = $this->sessions->usedAtOfMany($found->items);

        return new SignInSessionList(array_map(static fn (SignInSessionRecord $session): SignInSession => new SignInSession(
            $session->publicId(),
            $session->device,
            $session->created_at,
            $used[$session->id] ?? $session->created_at,
            $session->public_id === $current,
            $person->publicId(),
        ), $found->items), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: signInSessions.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::SignInSessions;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersSignInSessionView, Permission::MembersSignInSessionMineView];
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
     * The private class, which its list names of the person its path names.
     */
    #[\Override]
    public function getVisibilityClass(): VisibilityClass
    {
        return VisibilityClass::Private;
    }

    /**
     * Four: the page, and when each session was last used, read once for the page. Two more count the list's total.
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
        return 'listSignInSessions';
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
     * The first page of the person's sign-in sessions, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): SignInSessionList|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The sign-in sessions are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true), $caller);
    }
}
