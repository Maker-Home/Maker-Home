<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\SignIn\PersonalTokenList;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's personal tokens as an include of their read (docs/design.md API-25, R577, API-18, SEC-21): the
 * first page of the list of them, the newest first, at the list's own default size, which listPersonalTokens
 * goes on from. Both build their page here, so a page and its cursor are the same wherever they are read. It
 * names the private class of the person as its list does, so a caller not shown that class is not given it.
 */
final readonly class PersonalTokensInclude implements RecordInclude
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     * @param  SignInSessionService  $sessions  When each was last used.
     */
    public function __construct(
        private PersonalTokenService $tokens,
        private SignInSessionService $sessions,
    ) {}

    /**
     * One page of the person's personal tokens.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return PersonalTokenList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): PersonalTokenList|Refusal
    {
        $found = $this->tokens->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return PersonalTokenList::of($found, $this->sessions->usedAtOfMany($found->items));
    }

    /**
     * Its name: personalTokens.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::PersonalTokens;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersPersonalTokenView, Permission::MembersPersonalTokenMineView];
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
     * Five: the page, and what its rows name and when each was last used, each read once for the page. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 5;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonalTokens';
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
     * The first page of the person's personal tokens, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PersonalTokenList|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The personal tokens are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
