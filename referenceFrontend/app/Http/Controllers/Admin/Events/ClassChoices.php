<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEventList;
use App\ApiClient\EventType;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The classes a list of class demand or of instructor pay is filtered by (docs/design.md ADM-1,
 * listEvents): the API's classes with a meeting from ninety days ago on, by the organization's day, each
 * named by its title and the day of its first meeting, asked only of a person who may list events, up to
 * the largest page it gives.
 */
final readonly class ClassChoices implements RecordChoices
{
    /** The most classes offered: the largest page the API gives. */
    private const int CLASSES = 200;

    /** How many days back the classes offered start. */
    private const int DAYS_BACK = 90;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today, from which the classes offered are counted.
     * @param  OrganizationTime  $time  The organization's time zone, which a class's day is in.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private OrganizationTime $time,
    ) {}

    /**
     * The classes, each title and first day by its id.
     *
     * @return ?array<string, string> Null where the person may not list events, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        if (! $this->access->mayCall('listEvents')) {
            return null;
        }
        $classes = $this->api->listEvents(from: $this->days->fromToday(-self::DAYS_BACK), type: EventType::ClassValue, limit: self::CLASSES);
        if (! $classes instanceof CalendarEventList) {
            return null;
        }
        $zone = $this->time->zone();
        $choices = [];
        foreach ($classes->items as $class) {
            $first = $class->meetings[0] ?? null;
            $choices[$class->id] = $first === null ? $class->title : $class->title.', '.$first->startsAt->setTimezone($zone)->format('j M Y');
        }

        return $choices;
    }
}
