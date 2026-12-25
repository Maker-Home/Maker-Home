<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Http\Requests\MailingLists\ChangePersonMailingListSubscriptionRequest;
use App\Http\Resources\MailingLists\MailingListOption;
use App\Models\People\Person;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\MailingLists\SubscriptionChoices;
use App\Services\Permissions\RecordPermissions;
use App\Support\MailingLists\PersonMailingList;
use App\Support\Refusal;

/**
 * Choose one mailing list for a person, or leave it (MSG-5, POR-9): for the email address
 * known to be theirs, the one lists are sent to, which needs no email to confirm it since it is known to be
 * theirs already. Only the person chooses, signed in or by their personal token. The choice is their own
 * act, kept for ever, and one that would change nothing writes nothing. A list the import source is in
 * charge of is not changed here. A list that does not concern the person is refused exactly as an id that
 * names no list.
 */
final readonly class ChangePersonMailingListSubscription
{
    /**
     * @param  MailingListRecipients  $recipients  The address known to be the person's.
     * @param  ListSubscriptions  $subscriptions  Its record.
     * @param  SubscriptionChoices  $choices  Whether the list concerns them, and makes the choice.
     * @param  RecordPermissions  $records  Refuses a list that does not concern them as one that does not exist.
     */
    public function __construct(
        private MailingListRecipients $recipients,
        private ListSubscriptions $subscriptions,
        private SubscriptionChoices $choices,
        private RecordPermissions $records,
    ) {}

    /**
     * Choose.
     *
     * @param  ChangePersonMailingListSubscriptionRequest  $request  Whether the list is wanted.
     * @param  Person  $personId  The person the path names.
     * @param  PersonMailingList  $mailingListId  The list the path names, as the person has it.
     * @return MailingListOption|Refusal The list after; a refusal for a list that does not concern them, as
     *                                   for an id that names no list; `channelNeeded` for a person with no
     *                                   email address known to be theirs; `notFound` for a list that stopped
     *                                   concerning them meanwhile; and `inChargeElsewhere` for a list the
     *                                   import source is in charge of.
     */
    public function __invoke(ChangePersonMailingListSubscriptionRequest $request, Person $personId, PersonMailingList $mailingListId): MailingListOption|Refusal
    {
        $known = $this->recipients->addressOf($personId);
        if (! $this->choices->shows($known === null ? null : $this->subscriptions->findAddress($known), $mailingListId->list, [$personId])) {
            return $this->records->asMissing($request, 'mailingListId');
        }
        if ($known === null) {
            return new Refusal(RefusalCode::ChannelNeeded, 'Lists are sent to an email address confirmed as yours, and you have none yet. Confirm your address first.', 'The person has no email address known to be theirs.');
        }
        $address = $this->subscriptions->address($known);
        $choice = $this->choices->chooseOne($address, $mailingListId->list, $request->wanted(), ListSubscriptionWay::Portal, ListUnsubscribeWay::Portal, [$personId]);

        return $choice instanceof Refusal ? $choice : MailingListOption::of($choice);
    }
}
