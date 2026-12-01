<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEventList;
use App\ApiClient\EventType;
use App\ApiClient\PendingCall;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The classes a list of class demand or of instructor pay is filtered by (docs/design.md ADM-1,
 * listEvents): the API's classes with a meeting from ninety days ago on, by the organization's day, each
 * named by its title and the day of its first meeting, asked only of a person who may list events, up to
 * the largest page it gives.
 */
#[Scoped]
final class ClassChoices implements RecordChoices
{
    /** The most classes offered: the largest page the API gives. */
    private const int CLASSES = 200;

    /** How many days back the classes offered start. */
    private const int DAYS_BACK = 90;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<CalendarEventList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today, from which the classes offered are counted.
     * @param  OrganizationTime  $time  The organization's time zone, which a class's day is in.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
        private readonly OrganizationDays $days,
        private readonly OrganizationTime $time,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listEvents')) {
            $this->asked = $this->pool->listEvents(from: $this->days->fromToday(-self::DAYS_BACK), type: EventType::ClassValue, limit: self::CLASSES);
        }
    }

    /**
     * The classes, each title and first day by its id.
     *
     * @return ?array<string, string> Null where the person may not list events, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $classes = $this->asked?->answer();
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
