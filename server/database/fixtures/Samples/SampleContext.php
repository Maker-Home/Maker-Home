<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Sessions\Session;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\ProgramDetails;

/**
 * What one load of the sample set knows as it goes: its size and its moments, and what each chapter
 * found or made that a later one names. One for each load, filled by the chapters in their order.
 */
final class SampleContext
{
    /** @var array<string, AreaDetails> The areas sessions are held in, by their keys. */
    public array $areas = [];

    /** @var array<string, CategoryDetails> The categories, by their keys. */
    public array $categories = [];

    /** @var array<string, ProgramDetails> The programs, retired ones too, by their keys. */
    public array $programs = [];

    /** @var array<string, Plan> The plans, by their keys. */
    public array $plans = [];

    /** @var array<string, Role> The starting roles the set names, by their keys. */
    public array $roles = [];

    /** @var array<int, Person> The people found or made, by their roster numbers. */
    public array $people = [];

    /** @var array<int, true> The roster numbers of the people this load makes. */
    public array $newPeople = [];

    /** @var array<int, Membership> The memberships of the people this load makes, by their roster numbers. */
    public array $memberships = [];

    /** @var array<int, Household> The households this load makes, by their numbers. */
    public array $households = [];

    /** @var array<string, list<PlannedSession>> The sessions this load plans to make, by row. */
    public array $planned = [];

    /** @var array<string, Session> The sessions this load made, by row and step: `row:step`. */
    public array $sessions = [];

    /** @var array<int, string> The event each person who took a class took, by roster number: `row:step`. */
    public array $sessionsTaken = [];

    /** @var array<int, list<string>> The sessions each person missed, by roster number: `row:step`. */
    public array $noShows = [];

    /** @var list<Person> The people with a record and no membership who register for sessions, in the set's order. */
    public array $registrants = [];

    /** @var array<string, Document> The agreements, by their keys. */
    public array $agreements = [];

    /** The organization's time zone, once the first chapter has set it. */
    public \DateTimeZone $zone;

    /** The sample admin, who acts where an admin is named. */
    public ?Person $admin = null;

    /**
     * @param  SampleSize  $size  How much of the set is made.
     * @param  \DateTimeImmutable  $now  The real moment the load began, which its last acts are at.
     * @param  \DateTimeImmutable  $walkStart  Where the walk begins.
     */
    public function __construct(
        public readonly SampleSize $size,
        public readonly \DateTimeImmutable $now,
        public readonly \DateTimeImmutable $walkStart,
    ) {
        $this->zone = new \DateTimeZone('UTC');
    }

    /**
     * The real day the load began on, where the organization is, `Y-m-d`.
     */
    public function today(): string
    {
        return $this->now->setTimezone($this->zone)->format('Y-m-d');
    }

    /**
     * The day of a moment where the organization is, `Y-m-d`.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public function dayOf(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone($this->zone)->format('Y-m-d');
    }

    /**
     * The first moment of a day where the organization is, five minutes in, when the set's acts of a
     * day begin.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function morningOf(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day.' 00:05', $this->zone);
    }

    /**
     * A moment of the walk, as a share of it: 0 at its start and 1 at the real now.
     *
     * @param  float  $share  The share.
     */
    public function at(float $share): \DateTimeImmutable
    {
        $span = $this->now->getTimestamp() - $this->walkStart->getTimestamp();

        return $this->walkStart->modify('+'.(int) round($span * max(0.0, min(1.0, $share))).' seconds');
    }

    /**
     * The sample admin.
     *
     * @throws \LogicException Before the first chapter found them.
     */
    public function admin(): Person
    {
        return $this->admin ?? throw new \LogicException('The sample admin is found by the first chapter.');
    }
}
