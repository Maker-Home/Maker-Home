<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramType;
use App\ApiClient\SessionList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The classes a list of class demand or of instructor pay is filtered by (docs/design.md ADM-1,
 * listSessions): the API's classes from ninety days ago on, by the organization's day, each named by its
 * title and the day it starts, asked only of a person who may list sessions, up to
 * the largest page it gives.
 */
#[Scoped]
final class RecentSessionChoices implements RecordChoices
{
    /** The most classes offered: the largest page the API gives. */
    private const int CLASSES = 200;

    /** How many days back the classes offered start. */
    private const int DAYS_BACK = 90;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<SessionList> The read asked; null until it is, or where the person may not make it. */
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
        if ($this->access->mayCall('listSessions')) {
            $this->asked = $this->pool->listSessions(from: $this->days->fromToday(-self::DAYS_BACK), type: ProgramType::ClassValue, limit: self::CLASSES);
        }
    }

    /**
     * The classes, each title and first day by its id.
     *
     * @return ?array<string, string> Null where the person may not list sessions, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $classes = $this->asked?->answer();
        if (! $classes instanceof SessionList) {
            return null;
        }
        $zone = $this->time->zone();
        $choices = [];
        foreach ($classes->items as $class) {
            $choices[$class->id] = $class->title.', '.$class->startsAt->setTimezone($zone)->format('j M Y');
        }

        return $choices;
    }
}
