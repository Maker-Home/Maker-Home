<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueKey;
use App\ApiClient\QueueRecordType;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What an item of the queue "Attendance due" says (docs/design.md QUE-3, EVT-24): the class by its title
 * and first day and who teaches it, "Router Table, Saturday, March 14. Taught by Sample Teacher."; and
 * where it opens: the class's attendance page on the admin's side, for an admin who may read every event.
 * The item names only the event, so each is read (`readEvent`). A class of another queue, one that needs
 * a teacher, is not this queue's. Where it cannot be read, the item says
 * nothing more, and still opens the attendance page.
 */
final readonly class AttendanceDueItems
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the admin may open the attendance page.
     * @param  UrlGenerator  $urls  The attendance page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each item about an event says, and where it leads.
     *
     * @param  list<QueueItem>  $items  The page's items.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the item's id, for the items about an event alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        foreach ($items as $item) {
            if ($item->record->type !== QueueRecordType::Event || $item->queueKey !== QueueKey::AttendanceDue) {
                continue;
            }
            $event = $this->api->readEvent($item->record->id);
            $shown[$item->id] = [
                'line' => $event instanceof CalendarEvent ? self::line($event) : null,
                'link' => $this->access->holds(PermissionKey::EventsEventViewAll)
                    ? ['label' => 'The attendance', 'address' => $this->urls->route('admin.events.attendance', ['eventId' => $item->record->id])]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The item's line: the class with its first day, and who teaches it.
     *
     * @param  CalendarEvent  $event  The class.
     */
    private static function line(CalendarEvent $event): string
    {
        $days = array_map(static fn (CalendarMeeting $meeting): string => $meeting->day, $event->meetings);
        sort($days);
        $names = array_map(static fn (CalendarInstructor $instructor): string => $instructor->name, $event->instructors ?? []);

        return $event->title.($days === [] ? '' : ', '.OnItsWayWords::day($days[0])).'. '
            .($names === [] ? 'Nobody teaches it.' : 'Taught by '.implode(', ', $names).'.');
    }
}
