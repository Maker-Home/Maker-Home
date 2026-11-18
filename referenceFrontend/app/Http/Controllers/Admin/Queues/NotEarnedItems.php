<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationState;
use App\ApiClient\CertificationSummary;
use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueRecordType;
use App\ApiClient\Registration;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What an item of the queue "Certification not earned" says (docs/design.md QUE-3, CERT-5): the person,
 * the class and its first day, and the certification its course requires that the person does not hold,
 * "Router Table, Saturday, March 14. Needs Wood Shop Safety."; and where it opens: the registration's row
 * on the admins' page of its event, for an admin who may see every registration. The item names only the
 * registration, so each is read (`readEventRegistration`), with its event (`readEvent`) and the person's
 * certifications (`listPersonCertificationHoldings`). Where the person's certifications cannot be read,
 * every certification the course requires is named; where the registration or its event cannot be, the
 * item says nothing more than the person.
 */
final readonly class NotEarnedItems
{
    /** How many of the person's certifications are read. */
    private const int HOLDINGS = 200;

    /** The states in which a certification counts as held. */
    private const array HELD = [CertificationState::Current, CertificationState::DueForRenewal];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the admin may open the event's registrations.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each item about a registration says, and where it leads.
     *
     * @param  list<QueueItem>  $items  The page's items.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the item's id, for the items about a registration alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        foreach ($items as $item) {
            if ($item->record->type !== QueueRecordType::Registration) {
                continue;
            }
            $registration = $this->api->readEventRegistration($item->record->id);
            $event = $registration instanceof Registration ? $this->api->readEvent($registration->eventId) : null;
            if (! $registration instanceof Registration || ! $event instanceof CalendarEvent) {
                $shown[$item->id] = ['line' => null, 'link' => null];

                continue;
            }
            $shown[$item->id] = [
                'line' => $this->line($registration, $event, $item->person->id ?? null),
                'link' => $this->access->holds(PermissionKey::EventsRegistrationViewAll)
                    ? ['label' => 'The registration', 'address' => $this->urls->route('admin.events.show', ['eventId' => $registration->eventId]).'#registrant-'.$registration->id]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The item's line: the class and its first day, and what it needs that is not held.
     *
     * @param  Registration  $registration  The registration.
     * @param  CalendarEvent  $event  Its event.
     * @param  ?string  $personId  The person, whose certifications are read; null where the item names nobody.
     */
    private function line(Registration $registration, CalendarEvent $event, ?string $personId): string
    {
        $days = array_map(static fn (CalendarMeeting $meeting): string => $meeting->day, $event->meetings);
        sort($days);
        $line = $registration->eventTitle.($days === [] ? '' : ', '.OnItsWayWords::day($days[0])).'.';
        $needs = $this->notHeld($event->requiredCertifications ?? [], $personId);

        return $needs === [] ? $line : $line.' Needs '.implode(', ', array_map(static fn (CertificationSummary $certification): string => $certification->name, $needs)).'.';
    }

    /**
     * The certifications of a list that the person does not hold: all of them, where what they hold cannot be read.
     *
     * @param  list<CertificationSummary>  $required  What the course requires.
     * @param  ?string  $personId  The person.
     * @return list<CertificationSummary>
     */
    private function notHeld(array $required, ?string $personId): array
    {
        if ($required === [] || $personId === null) {
            return $required;
        }
        $holdings = $this->api->listPersonCertificationHoldings($personId, null, self::HOLDINGS);
        if (! $holdings instanceof CertificationHoldingList) {
            return $required;
        }
        $held = [];
        foreach ($holdings->items as $holding) {
            if (in_array($holding->state, self::HELD, true)) {
                $held[] = $holding->certification->id;
            }
        }

        return array_values(array_filter($required, static fn (CertificationSummary $certification): bool => ! in_array($certification->id, $held, true)));
    }
}
