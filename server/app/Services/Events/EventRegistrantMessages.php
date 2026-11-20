<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PermissionAnswer;
use App\Enums\Blasts\BlastChannel;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Blasts\Blast;
use App\Models\Events\Event;
use App\Models\MailingLists\MailingList;
use App\Services\Blasts\BlastBook;
use App\Services\Blasts\BlastSendOrders;
use App\Services\MailingLists\MailingListBook;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Blasts\BlastLongVersion;
use App\Support\Blasts\BlastWriting;
use App\Support\Events\EventMessageRefused;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A message to the people registered for an event (docs/design.md EVT-11, MSG-3, MSG-4, MSG-8): one blast,
 * made and its send ordered now by the blasts part's own code, to the computed list of the event's
 * registrants. That list is found, or made once for the event and kept, so a second message goes to the
 * same list. Who it reaches is worked out when the send starts, as for every blast: the people registered
 * then, with the guardians of those under 18, and nobody once the event is canceled. The blast is listed
 * among the admins' blasts with who made it.
 *
 * It is all one transaction under the event's row lock: two messages at once find or make one list, and a
 * message the blasts part refuses leaves neither a list nor a blast behind. Who may send it is asked again
 * of the event locked, so a person taken off the class meanwhile sends nothing.
 */
final readonly class EventRegistrantMessages
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the message is made in. Its default connection is asked at each call.
     * @param  EventRules  $rules  The event's title, which names its list.
     * @param  MailingListBook  $lists  Makes the list of its registrants.
     * @param  BlastBook  $blasts  Makes the blast.
     * @param  BlastSendOrders  $orders  Judges and orders its send.
     * @param  PermissionAnswer  $permissions  Whether the caller may still message the event's registrants.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRules $rules,
        private MailingListBook $lists,
        private BlastBook $blasts,
        private BlastSendOrders $orders,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Send a message to the event's registrants now.
     *
     * @param  Event  $event  The event.
     * @param  BlastLongVersion  $message  Its subject and body.
     * @param  list<BlastChannel>  $channels  The channels it goes by.
     * @param  Caller  $caller  Who sends it.
     * @param  ActedBy  $maker  Who makes and orders it: the caller's person, or an integration key.
     * @return Blast|Refusal The blast, its send ordered; a refusal with code `eventCanceled` for a canceled
     *                       event, and those the blasts part gives for a send it does not order.
     */
    public function send(Event $event, BlastLongVersion $message, array $channels, Caller $caller, ActedBy $maker): Blast|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($event, $message, $channels, $caller, $maker): Blast {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                $allowed = $this->permissions->forRecord($caller, Permission::EventsRegistrantMessageSend, $locked);
                if ($allowed instanceof Refusal) {
                    throw new EventMessageRefused($allowed);
                }
                if ($locked->canceled_at !== null) {
                    throw new EventMessageRefused(new Refusal(RefusalCode::EventCanceled, 'You can\'t message the people registered for a canceled event.', 'The event was canceled.'));
                }
                $list = $this->listOf($locked);
                $blast = $this->blasts->create(new BlastWriting($message->subject, $message, null, $channels, [$list->public_id], []), $maker);
                $ordered = $blast instanceof Refusal ? $blast : $this->orders->orderNow($blast, $maker, static fn (Blast $blast): ?Refusal => null);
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
