<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\LegacySubscriptions\LegacySubscription;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\LegacySubscriptions\LegacySubscriptionFilter;
use App\Support\Refusal;

/**
 * The subscriptions a payment company runs itself for a payer, as an include of the read of their account (API-25,
 * PAY-53, PAY-59): the first page of the list of legacy subscriptions kept to the payer, by the name of the person
 * each pays for, ten to a page, which listLegacySubscriptions goes on from with the same filter.
 */
final readonly class AccountLegacySubscriptionsInclude implements KeptByFilter, RecordInclude
{
    /** How many legacy subscriptions the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 8;

    /**
     * @param  LegacySubscriptionListing  $listing  Reads the list.
     */
    public function __construct(
        private LegacySubscriptionListing $listing,
    ) {}

    /**
     * One page of the payer's legacy subscriptions, by the name of the person each pays for.
     *
     * @return Page<LegacySubscription>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $payer, PageRequest $page, Caller $caller): Page|Refusal
    {
        return $this->listing->page(new LegacySubscriptionFilter($payer->public_id), $page, $caller);
    }

    /**
     * Its name: legacySubscriptions.
     */
    #[\Override]
    public function name(): AccountInclude
    {
        return AccountInclude::LegacySubscriptions;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyLegacySubscriptionView];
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
     * None: its list keeps to the people the caller is shown in its own query.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of subscriptions, the people they pay for and what the caller is shown of them. Two more count the list's total.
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
        return 'listLegacySubscriptions';
    }

    /**
     * Ten, as the payer's billing page shows them.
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
     * The list's filters that keep it to the record: the person the subscriptions pay for.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['personId'];
    }

    /**
     * The first page of the payer's legacy subscriptions, with the list's total.
     *
     * @param  object  $record  The payer, a {@see Person}.
     * @return Page<LegacySubscription>|Refusal
     *
     * @throws \LogicException When the record is not a payer.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The legacy subscriptions are an include of a payer.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
