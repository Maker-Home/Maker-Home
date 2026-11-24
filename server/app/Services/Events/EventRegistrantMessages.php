<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PermissionAnswer;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Broadcasts\Broadcast;
use App\Models\Events\Event;
use App\Models\MailingLists\MailingList;
use App\Services\Broadcasts\BroadcastBook;
use App\Services\Broadcasts\BroadcastSendOrders;
use App\Services\MailingLists\MailingListBook;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Events\EventMessageRefused;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A message to the people registered for an event (docs/design.md EVT-11, MSG-3, MSG-4, MSG-8): one broadcast,
 * made and its send ordered now by the broadcasts part's own code, to the computed list of the event's
 * registrants. That list is found, or made once for the event and kept, so a second message goes to the
 * same list. Who it reaches is worked out when the send starts, as for every broadcast: the people registered
 * then, with the guardians of those under 18, and nobody once the event is canceled. The broadcast is listed
 * among the admins' broadcasts with who made it.
 *
 * It is all one transaction under the event's row lock: two messages at once find or make one list, and a
 * message the broadcasts part refuses leaves neither a list nor a broadcast behind. Who may send it is asked again
 * of the event locked, so a person taken off the class meanwhile sends nothing.
 */
final readonly class EventRegistrantMessages
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the message is made in. Its default connection is asked at each call.
     * @param  EventRules  $rules  The event's title, which names its list.
     * @param  MailingListBook  $lists  Makes the list of its registrants.
     * @param  BroadcastBook  $broadcasts  Makes the broadcast.
     * @param  BroadcastSendOrders  $orders  Judges and orders its send.
     * @param  PermissionAnswer  $permissions  Whether the caller may still message the event's registrants.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRules $rules,
        private MailingListBook $lists,
        private BroadcastBook $broadcasts,
        private BroadcastSendOrders $orders,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Send a message to the event's registrants now.
     *
     * @param  Event  $event  The event.
     * @param  BroadcastLongVersion  $message  Its subject and body.
     * @param  list<BroadcastChannel>  $channels  The channels it goes by.
     * @param  Caller  $caller  Who sends it.
     * @param  ActedBy  $maker  Who makes and orders it: the caller's person, or an integration key.
     * @return Broadcast|Refusal The broadcast, its send ordered; a refusal with code `eventCanceled` for a canceled
     *                           event, and those the broadcasts part gives for a send it does not order.
     */
    public function send(Event $event, BroadcastLongVersion $message, array $channels, Caller $caller, ActedBy $maker): Broadcast|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($event, $message, $channels, $caller, $maker): Broadcast {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                $allowed = $this->permissions->forRecord($caller, [Permission::EventsEventMessage, Permission::EventsEventMineMessage], $locked);
                if ($allowed instanceof Refusal) {
                    throw new EventMessageRefused($allowed);
                }
                if ($locked->canceled_at !== null) {
                    throw new EventMessageRefused(new Refusal(RefusalCode::EventCanceled, 'You can\'t message the people registered for a canceled event.', 'The event was canceled.'));
                }
                $list = $this->listOf($locked);
                $broadcast = $this->broadcasts->create(new BroadcastWriting($message->subject, $message, null, $channels, [$list->public_id], []), $maker);
                $ordered = $broadcast instanceof Refusal ? $broadcast : $this->orders->orderNow($broadcast, $maker, static fn (Broadcast $broadcast): ?Refusal => null);
                if ($ordered instanceof Refusal) {
                    throw new EventMessageRefused($ordered);
                }

                return $ordered;
            });
        } catch (EventMessageRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The computed list of the event's registrants, in this system's charge and in use: found, or made now.
     *
     * @param  Event  $event  The event, locked.
     *
     * @throws EventMessageRefused When the list cannot be made, which an event on record and not canceled never gives.
     */
    private function listOf(Event $event): MailingList
    {
        $found = MailingList::query()
            ->where('type', MailingListType::Computed->value)
            ->where('people_set', PeopleSetKey::EventRegistrants->value)
            ->where('people_set_record', $event->public_id)
            ->where('in_charge', MailingListCharge::System->value)
            ->whereNull('retired_at')
            ->orderBy('id')
            ->first();
        if ($found instanceof MailingList) {
            return $found;
        }
        $title = $this->rules->of([$event])[$event->id]->title ?? throw new \LogicException('An event on record has its rules.');
        $made = $this->lists->create(new MailingListWriting("{$title}: registrants", '', MailingListType::Computed, new PeopleSetChoice(PeopleSetKey::EventRegistrants, $event->public_id), false));
        if ($made instanceof Refusal) {
            throw new EventMessageRefused($made);
        }

        return $made;
    }
}
