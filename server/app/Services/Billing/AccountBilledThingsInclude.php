<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Billing\BillingThing;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The things billed to a payer as an include of the read of their account (API-25, PAY-32): the first page of the
 * list of each membership and recurring item the billing schedule bills them for, with its term, its last day paid
 * for, whether it renews by invoice and why its renewal is held, by what each is, fifty to a page, which
 * listPersonBilledThings goes on from. Both build their page here, so a page and its cursor are the same wherever
 * they are read.
 */
final readonly class AccountBilledThingsInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 40;

    /**
     * @param  BillingAccounts  $accounts  What is billed to the payer.
     * @param  CursorPager  $pager  Pages the things.
     */
    public function __construct(
        private BillingAccounts $accounts,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the things billed to the payer, by what each is.
     *
     * @return Page<BillingThing>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $payer, PageRequest $page): Page|Refusal
    {
        return $this->pager->slice($this->accounts->billedThings($payer), $page, static fn (BillingThing $thing): string => $thing->type->value.':'.$thing->forId, boundTo: 'billedThings:'.$payer->public_id);
    }

    /**
     * Its name: things.
     */
    #[\Override]
    public function name(): AccountInclude
    {
        return AccountInclude::Things;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyAccountView, Permission::MoneyAccountMineView];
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
     * None of its own: the read of the account already asks the payer's money, the class its list names.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements every source of billed things answers in, and the memberships among them with how each renews.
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
        return 'listPersonBilledThings';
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
     * The first page of the things billed to the payer, with the list's total.
     *
     * @param  object  $record  The payer, a {@see Person}.
     * @return Page<BillingThing>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The billed things are an include of an account.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
