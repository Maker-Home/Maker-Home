<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Authorizer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Jobs\Events\SendEventMessageNotices;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationMessages;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Events\EventMessageRefused;
use App\Support\Events\EventMessageTold;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Message the class (docs/design.md EVT-11, EVT-46, NTF-3, MSG-8): the instructor's message, or an events admin's,
 * to everyone registered for an event. Each registration confirmed and not canceled tells its person and, while
 * they are under 18, each of their guardians of today, by the notice of {@see EventMessageNotices}, on the
 * channels each chose. Where the registration's thread is open (a class that names an instructor, before its time
 * for messages ends), the message is written into it as the sender's, an instructor's or an admin's, and its notice
 * names that message, so a reply comes back into the thread. Nobody is told of their own message, and nothing goes
 * to an address that is no person's.
 *
 * It is all one transaction under the event's row lock, and who may send it is asked again of the event locked,
 * so a person taken off the class meanwhile sends nothing. The notices are sent by a job pushed in that
 * transaction, so a message rolled back tells nobody. A canceled event takes no message.
 */
final readonly class EventRegistrantMessages
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the message is taken in. Its default connection is asked at each call.
     * @param  Authorizer  $permissions  Whether the caller may still message the event's registrants.
     * @param  RecordAuthorization  $authorization  Whether the caller writes as an instructor of the event.
     * @param  EventRepository  $events  The event's meetings, which say when its time for messages ends.
     * @param  RegistrationMessages  $threads  Which threads are open, and writes the message into each.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  PublicIdGenerator  $ids  The send's own id, the origin of a notice with no thread.
     * @param  Dispatcher  $jobs  Pushes the job that sends the notices.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Authorizer $permissions,
        private RecordAuthorization $authorization,
        private EventRepository $events,
        private RegistrationMessages $threads,
        private GuardianshipRepository $guardianships,
        private PublicIdGenerator $ids,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Send a message to the event's registrants now.
     *
     * @param  Event  $event  The event.
     * @param  string  $subject  Its subject, already checked.
     * @param  string  $body  Its message, already checked.
     * @param  Caller  $caller  Who sends it.
     * @param  ActedBy  $by  Who writes it: the caller's person, or an integration key.
     * @return int|Refusal How many people are told; a refusal with code `eventCanceled` for a canceled event.
     */
    public function send(Event $event, string $subject, string $body, Caller $caller, ActedBy $by): int|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($event, $subject, $body, $caller, $by): int {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                $allowed = $this->permissions->checkRecord($caller, [Permission::EventsEventMessage, Permission::EventsEventMineMessage], $locked);
                if ($allowed instanceof Refusal) {
                    throw new EventMessageRefused($allowed);
                }
                if ($locked->canceled_at !== null) {
                    throw new EventMessageRefused(new Refusal(RefusalCode::EventCanceled, 'You can\'t message the people registered for a canceled event.', 'The event was canceled.'));
                }

                return $this->tell($locked, $subject, $body, $caller, $by);
            });
        } catch (EventMessageRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Write the message into each open thread, push the job that tells everyone, and count the people told.
     *
     * @param  Event  $event  The event, locked.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its message.
     * @param  Caller  $caller  Who sends it.
     * @param  ActedBy  $by  Who writes it.
     */
    private function tell(Event $event, string $subject, string $body, Caller $caller, ActedBy $by): int
    {
        $registrations = array_values(Registration::query()->where('event_id', $event->id)->whereNotNull('confirmed_at')->whereNull('canceled_at')->orderBy('id')->get()->all());
        if ($registrations === []) {
            return 0;
        }
        $windows = $this->threads->windowsOf($registrations, [$event->id => $event], $this->events->meetingsOf([$event]));
        $people = Person::query()->whereKey(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))->get()->keyBy('id')->all();
        $guardians = $this->guardianships->getGuardiansByPerson(array_values($people));
        $as = ! $by->isKey() && in_array(Relationship::Instructor, $this->authorization->listGrantingRelationships($caller, [Permission::EventsEventMessage, Permission::EventsEventMineMessage], $event), true)
            ? RegistrationMessageWrittenAs::Instructor : RegistrationMessageWrittenAs::Admin;
        $sendId = $this->ids->next()->value;
        $told = [];
        $everyone = [];
        foreach ($registrations as $registration) {
            $person = $people[$registration->person_id] ?? null;
            if ($person === null) {
                continue;
            }
            $side = [];
            foreach ([$person, ...($guardians[$person->id] ?? [])] as $each) {
                if ($each->id !== $by->person?->id) {
                    $side[$each->id] = $each->public_id;
                }
            }
            if ($side === []) {
                continue;
            }
            $open = $windows[$registration->id]->open ?? false;
            $origin = $open ? $this->threads->writeClassMessage($registration, $by, $as, $subject."\n\n".$body)->public_id : $sendId.'.'.$registration->public_id;
            $told[] = new EventMessageTold($registration->public_id, array_values($side), $origin, $open);
            $everyone += $side;
        }
        if ($told !== []) {
            $this->jobs->dispatch(new SendEventMessageNotices($event->public_id, $by->person?->public_id, $subject, $body, $told));
        }
        $this->log->info('A message was sent to the people registered for an event', ['eventId' => $event->public_id, 'registrations' => count($told), 'people' => count($everyone), 'writtenAs' => $as->value]);

        return count($everyone);
    }
}
