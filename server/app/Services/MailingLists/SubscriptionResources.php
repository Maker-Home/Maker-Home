<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\MailingLists\MailingListAddressOptionList;
use App\Http\Resources\MailingLists\MailingListOption;
use App\Http\Resources\MailingLists\MailingListOptionList;
use App\Models\MailingLists\MessageAddress;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\MailingLists\MailingListChoice;
use App\Support\Refusal;

/**
 * What an address's owner is shown of the mailing lists (MSG-5, SEC-32): on the page a link to
 * manage an address's subscriptions opens, and on a person's own page; and which address a link's token
 * stands for.
 */
final readonly class SubscriptionResources
{
    /**
     * @param  SubscriptionChoices  $choices  The lists as the address's owner sees them.
     * @param  ListSubscriptions  $subscriptions  Whether the address left every list, and its record.
     * @param  MailingListRecipients  $recipients  The address known to be a person's.
     * @param  ScopeSubjectResolver  $subjects  The record a caller's token was issued for.
     * @param  Authorizer  $permissions  Says whether the caller reaches it.
     * @param  CursorPager  $pager  Pages a person's lists.
     */
    public function __construct(
        private SubscriptionChoices $choices,
        private ListSubscriptions $subscriptions,
        private MailingListRecipients $recipients,
        private ScopeSubjectResolver $subjects,
        private Authorizer $permissions,
        private CursorPager $pager,
    ) {}

    /**
     * The address a caller's token was issued for, where the permission function says the caller reaches
     * it; null for any other caller.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function addressOfToken(Caller $caller): ?MessageAddress
    {
        $subject = $this->subjects->getSubject($caller);

        return $subject instanceof MessageAddress && $this->permissions->checkRecord($caller, [Permission::MessagesAddressSubscriptionMineEdit, Permission::MessagesAddressSubscriptionMineView], $subject) === true ? $subject : null;
    }

    /**
     * One page of the lists that concern an address, the first made first, kept to those it is sent or not
     * where asked: the lists are worked out whole and filtered before the page is cut (API-5).
     *
     * @param  MessageAddress  $address  The address.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $subscribed  Only the lists it is sent, or only those it is not; null for both.
     * @return MailingListAddressOptionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageForAddress(MessageAddress $address, PageRequest $page, ?bool $subscribed = null): MailingListAddressOptionList|Refusal
    {
        $choices = $this->choices->of($address);
        if ($subscribed !== null) {
            $choices = array_values(array_filter($choices, static fn (MailingListChoice $choice): bool => $choice->subscribed === $subscribed));
        }
        $sliced = $this->pager->slice($choices, $page, static fn (MailingListChoice $choice): string => $choice->list->publicId()->value, boundTo: 'addressSubscriptions:'.$address->id.':'.self::filterWord($subscribed));
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new MailingListAddressOptionList(
            $address->address,
            $this->subscriptions->unsubscribedFromEveryList($address),
            MailingListOption::ofEach($sliced->items),
            $sliced->nextCursor,
            $sliced->previousCursor,
            $sliced->totalSize,
            $sliced->totalSizeIsMore,
        );
    }

    /**
     * One page of the lists that concern a person, at the address known to be theirs, the first made first,
     * kept to those they are sent or not where asked: the lists are worked out whole and filtered before the
     * page is cut (API-5). A person with no such address is given no list.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $subscribed  Only the lists they are sent, or only those they are not; null for both.
     * @return MailingListOptionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageForPerson(Person $person, PageRequest $page, ?bool $subscribed): MailingListOptionList|Refusal
    {
        $known = $this->recipients->addressOf($person);
        $address = $known === null ? null : $this->subscriptions->findAddress($known);
        $choices = $known === null ? [] : $this->choices->of($address, [$person]);
        if ($subscribed !== null) {
            $choices = array_values(array_filter($choices, static fn (MailingListChoice $choice): bool => $choice->subscribed === $subscribed));
        }
        $sliced = $this->pager->slice($choices, $page, static fn (MailingListChoice $choice): string => $choice->list->publicId()->value, boundTo: 'personMailingListSubscriptions:'.$person->public_id.':'.self::filterWord($subscribed));
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new MailingListOptionList(
            $known !== null,
            $address !== null && $this->subscriptions->unsubscribedFromEveryList($address),
            MailingListOption::ofEach($sliced->items),
            $sliced->nextCursor,
            $sliced->previousCursor,
            $sliced->totalSize,
            $sliced->totalSizeIsMore,
        );
    }

    /**
     * The filter a page was cut under, as its cursor is bound to it: a cursor of one filter is refused by another.
     *
     * @param  ?bool  $subscribed  Only those sent, or only those not; null for both.
     */
    private static function filterWord(?bool $subscribed): string
    {
        return match ($subscribed) {
            true => 'subscribed',
            false => 'notSubscribed',
            null => '',
        };
    }
}
