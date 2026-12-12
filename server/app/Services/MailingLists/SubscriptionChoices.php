<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Models\People\Person;
use App\Support\MailingLists\MailingListChoice;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The mailing lists as an address's owner sees them and chooses them (docs/design.md MSG-5, MIG-25): on the
 * page a link to manage an address's subscriptions opens, and on a person's own page for the address known
 * to be theirs.
 *
 * The lists shown are the lists in use that concern the address: each subscribed list that takes sign-ups
 * from the public, or that the address has chosen or left before, and each computed list whose set holds
 * a person the address is known to be the address of. For each, whether the address is sent it now, which
 * {@see ListSubscriptions} decides, and whether its owner may change that here, which they may not for a
 * list the import source is still in charge of. Unsubscribing from every list may always be chosen.
 *
 * A choice is the owner's own act, written only where it changes what the address is sent, in one
 * transaction for every list a call chooses.
 */
final readonly class SubscriptionChoices
{
    /**
     * @param  MailingListRepository  $lists  The lists in use.
     * @param  ListSubscriptions  $subscriptions  Who is sent what, and the acts that change it.
     * @param  MailingListRecipients  $recipients  The people an address is for, and the sets they are in.
     * @param  ConnectionResolverInterface  $connections  The one transaction of a call's choices. Its default connection is asked at each call.
     */
    public function __construct(
        private MailingListRepository $lists,
        private ListSubscriptions $subscriptions,
        private MailingListRecipients $recipients,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The lists shown to an address's owner, the first made first.
     *
     * @param  ?MessageAddress  $address  The address; null for one never recorded, which has made no act.
     * @param  ?list<Person>  $people  The people the address is for; null to find them by the address.
     * @return list<MailingListChoice>
     */
    public function of(?MessageAddress $address, ?array $people = null): array
    {
        $people ??= $address === null ? [] : $this->recipients->peopleAt($address);
        $choices = [];
        foreach ($this->lists->inUse() as $list) {
            $inSet = $list->type === MailingListType::Computed && $this->recipients->anyInSet($list, $people);
            $shown = $list->type === MailingListType::Computed
                ? $inSet
                : MailingListRepository::takesSignUps($list) || ($address !== null && $this->subscriptions->hasActedOn($list, $address));
            if ($shown) {
                $on = $address === null ? $inSet : $this->subscriptions->isOn($list, $address, $inSet);
                $choices[] = new MailingListChoice($list, $on, $list->in_charge === MailingListCharge::System);
            }
        }

        return $choices;
    }

    /**
     * Choose what an address is sent: each list named is chosen, each other list shown is left, or the
     * address leaves every list.
     *
     * @param  MessageAddress  $address  The address.
     * @param  list<string>  $subscribed  The public ids of the lists it is to be sent, each a list shown to it.
     * @param  bool  $everyListLeft  Whether it leaves every list, in which case it names none.
     * @param  ListSubscriptionWay  $chose  How a list is chosen.
     * @param  ListUnsubscribeWay  $left  How a list is left.
     * @param  ?list<Person>  $people  The people the address is for; null to find them by the address.
     * @param  ?int  $broadcastId  The row key of the broadcast whose email carried the link the choice is made from (MSG-4), which each list left names; null for none.
     * @return list<MailingListChoice>|Refusal The lists as shown after; a refusal with code
     *                                         `unknownReference` naming `subscribed` for a list that is not
     *                                         shown to the address, and `inChargeElsewhere` for a change of a
     *                                         list the import source is in charge of.
     */
    public function choose(MessageAddress $address, array $subscribed, bool $everyListLeft, ListSubscriptionWay $chose, ListUnsubscribeWay $left, ?array $people = null, ?int $broadcastId = null): array|Refusal
    {
        $people ??= $this->recipients->peopleAt($address);
        $refused = $this->connections->connection()->transaction(function () use ($address, $subscribed, $everyListLeft, $chose, $left, $people, $broadcastId): ?Refusal {
            if ($everyListLeft) {
                $this->subscriptions->unsubscribe($address, null, $left, false, $broadcastId);

                return null;
            }
            $shown = [];
            foreach ($this->of($address, $people) as $choice) {
                $shown[$choice->list->public_id] = $choice;
            }
            foreach ($subscribed as $listId) {
                if (! isset($shown[$listId])) {
                    return new Refusal(RefusalCode::UnknownReference, 'One of those lists is not one you can choose here.', 'subscribed names a list that is not shown to this address.', ['subscribed' => 'This list is not shown to this address.']);
                }
            }
            foreach ($shown as $listId => $choice) {
                if (! $choice->changeable && $choice->subscribed !== in_array($listId, $subscribed, true)) {
                    return MailingListRepository::inChargeElsewhere();
                }
            }
            foreach ($shown as $listId => $choice) {
                $this->apply($address, $choice, in_array($listId, $subscribed, true), $chose, $left, $people, $broadcastId);
            }

            return null;
        });

        return $refused ?? $this->of($address, $people);
    }

    /**
     * Whether a list is shown to an address, as {@see of()} shows it: one that is not concerns it in no way.
     *
     * @param  ?MessageAddress  $address  The address; null where it has no record yet.
     * @param  MailingList  $list  The list.
     * @param  list<Person>  $people  The people the address is for.
     */
    public function shows(?MessageAddress $address, MailingList $list, array $people): bool
    {
        foreach ($this->of($address, $people) as $choice) {
            if ($choice->list->is($list)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Choose one list for an address, or leave it.
     *
     * @param  MessageAddress  $address  The address.
     * @param  MailingList  $list  The list.
     * @param  bool  $wanted  Whether the address is to be sent it.
     * @param  ListSubscriptionWay  $chose  How a list is chosen.
     * @param  ListUnsubscribeWay  $left  How a list is left.
     * @param  list<Person>  $people  The people the address is for.
     * @return MailingListChoice|Refusal The list as shown after; a refusal with code `notFound` for a list no
     *                                   longer shown to the address when its lock is held (the operation asks
     *                                   {@see shows()} of its caller first), and `inChargeElsewhere` for a
     *                                   change of a list the import source is in charge of.
     */
    public function chooseOne(MessageAddress $address, MailingList $list, bool $wanted, ListSubscriptionWay $chose, ListUnsubscribeWay $left, array $people): MailingListChoice|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($address, $list, $wanted, $chose, $left, $people): MailingListChoice|Refusal {
            foreach ($this->of($address, $people) as $choice) {
                if ($choice->list->is($list)) {
                    $refused = $this->apply($address, $choice, $wanted, $chose, $left, $people);
                    if ($refused !== null) {
                        return $refused;
                    }
                    $inSet = $list->type === MailingListType::Computed && $this->recipients->anyInSet($list, $people);

                    return new MailingListChoice($list, $this->subscriptions->isOn($list, $address, $inSet), $choice->changeable);
                }
            }

            return new Refusal(RefusalCode::NotFound, 'That list is not one you can choose here.', 'The list is not shown to this address.');
        });
    }

    /**
     * Carry out one choice where it changes what the address is sent.
     *
     * @param  MessageAddress  $address  The address.
     * @param  MailingListChoice  $choice  The list as shown.
     * @param  bool  $wanted  Whether the address is to be sent it.
     * @param  ListSubscriptionWay  $chose  How a list is chosen.
     * @param  ListUnsubscribeWay  $left  How a list is left.
     * @param  list<Person>  $people  The people the address is for.
     * @param  ?int  $broadcastId  The row key of the broadcast a list left names; null for none.
     * @return ?Refusal A refusal with code `inChargeElsewhere` for a change of a list the source is in charge of.
     */
    private function apply(MessageAddress $address, MailingListChoice $choice, bool $wanted, ListSubscriptionWay $chose, ListUnsubscribeWay $left, array $people, ?int $broadcastId = null): ?Refusal
    {
        if ($choice->subscribed === $wanted) {
            return null;
        }
        if (! $choice->changeable) {
            return MailingListRepository::inChargeElsewhere();
        }
        $inSet = $choice->list->type === MailingListType::Computed && $this->recipients->anyInSet($choice->list, $people);
        $wanted
            ? $this->subscriptions->subscribe($choice->list, $address, $chose, $inSet)
            : $this->subscriptions->unsubscribe($address, $choice->list, $left, $inSet, $broadcastId);

        return null;
    }
}
