<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\MailingLists\MailingListAddressSubscriptions;
use App\Http\Resources\MailingLists\MailingListOption;
use App\Http\Resources\MailingLists\MailingListPersonSubscriptions;
use App\Models\MailingLists\MessageAddress;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\MailingLists\MailingListChoice;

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
     */
    public function __construct(
        private SubscriptionChoices $choices,
        private ListSubscriptions $subscriptions,
        private MailingListRecipients $recipients,
        private ScopeSubjectResolver $subjects,
        private Authorizer $permissions,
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
     * The answer for an address.
     *
     * @param  MessageAddress  $address  The address.
     * @param  ?list<MailingListChoice>  $choices  The lists as shown, where they were just worked out; null to
     *                                             work them out.
     */
    public function forAddress(MessageAddress $address, ?array $choices = null): MailingListAddressSubscriptions
    {
        return new MailingListAddressSubscriptions(
            $address->address,
            $this->subscriptions->unsubscribedFromEveryList($address),
            MailingListOption::ofEach($choices ?? $this->choices->of($address)),
        );
    }

    /**
     * The answer for a person, at the address known to be theirs.
     *
     * @param  Person  $person  The person.
     */
    public function forPerson(Person $person): MailingListPersonSubscriptions
    {
        $known = $this->recipients->addressOf($person);
        $address = $known === null ? null : $this->subscriptions->findAddress($known);

        return new MailingListPersonSubscriptions(
            $known !== null,
            $address !== null && $this->subscriptions->unsubscribedFromEveryList($address),
            $known === null ? [] : MailingListOption::ofEach($this->choices->of($address, [$person])),
        );
    }
}
