<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\MailingListPeopleSetList;
use App\ApiClient\PendingCall;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\Plan;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\Session;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\MembershipWords;
use App\Support\Api\ShownRefusal;
use Psr\Clock\ClockInterface;

/**
 * What the form that makes a mailing list offers (docs/design.md MSG-3), read from the API: the sets of
 * people a computed list may be, as listPeopleSets answers them, and for each type of record a set is
 * chosen with, the records of that type: the plans, the roles, the certifications not retired, and the
 * sessions from {@see self::DAYS_BEFORE} days before today on, by start, each by its title and day. A list
 * is read only where a set takes its type, and a refused read is kept as its refusal, so the form draws
 * that field disabled.
 */
final readonly class MailingListChoices
{
    /** The most of a list one call asks for: the largest page the API gives. */
    public const int MOST = 200;

    /** How many days before today the sessions offered start from. */
    public const int DAYS_BEFORE = 30;

    /** The longest span of days the calendar is read for at once. */
    private const int SPAN_DAYS = 92;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refused read, as the form shows it.
     * @param  ClockInterface  $clock  Today, for the sessions offered.
     * @param  OrganizationTime  $time  The organization's time zone, whose days those are.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private OrganizationTime $time,
    ) {}

    /**
     * The sets of people, added to the request's pool, as {@see sets()} reads them.
     *
     * @return PendingCall<MailingListPeopleSetList>
     */
    public function askSets(): PendingCall
    {
        return $this->pool->listPeopleSets(null, self::MOST);
    }

    /**
     * The sets of people, by key, or the refusal of their read.
     *
     * @param  ?PendingCall<MailingListPeopleSetList>  $asked  The sets, asked ({@see askSets()}); null to read them here.
     * @return array<string, MailingListPeopleSet>|ShownRefusal
     */
    public function sets(?PendingCall $asked = null): array|ShownRefusal
    {
        $sets = ($asked ?? $this->askSets())->answer();
        if ($sets instanceof Refusal) {
            return $this->refusals->forPerson($sets, 'listPeopleSets');
        }
        $byKey = [];
        foreach ($sets->items as $set) {
            $byKey[$set->set instanceof PeopleSetKey ? $set->set->value : $set->set] = $set;
        }

        return $byKey;
    }

    /**
     * The records each type of record the sets take offers, by id with the words the form shows, or the
     * refusal of that type's read.
     *
     * @param  array<string, MailingListPeopleSet>  $sets  The sets offered.
     * @return array<string, array<string, string>|ShownRefusal> By the type of record's value.
     */
    public function records(array $sets): array
    {
        $records = [];
        foreach ($sets as $set) {
            if ($set->recordType instanceof PeopleSetRecordType && ! isset($records[$set->recordType->value])) {
                $records[$set->recordType->value] = $this->recordsOf($set->recordType);
            }
        }

        return $records;
    }

    /**
     * The records of one type.
     *
     * @param  PeopleSetRecordType  $type  The type.
     * @return array<string, string>|ShownRefusal By id, with the words the form shows.
     */
    private function recordsOf(PeopleSetRecordType $type): array|ShownRefusal
    {
        switch ($type) {
            case PeopleSetRecordType::Plan:
                $plans = $this->pool->listPlans(null, self::MOST)->answer();

                return $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans')
                    : array_column(array_map(static fn (Plan $plan): array => [$plan->id, $plan->name], $plans->items), 1, 0);
            case PeopleSetRecordType::Role:
                $roles = $this->pool->listRoles(null, self::MOST)->answer();

                return $roles instanceof Refusal ? $this->refusals->forPerson($roles, 'listRoles')
                    : array_column(array_map(static fn (Role $role): array => [$role->id, $role->name], $roles->items), 1, 0);
            case PeopleSetRecordType::Certification:
                $certifications = $this->pool->listCertifications(limit: self::MOST)->answer();

                return $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications')
                    : array_column(array_map(static fn (Certification $certification): array => [$certification->id, $certification->name], array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null)), 1, 0);
            case PeopleSetRecordType::Event:
                $from = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->time->zone())->modify('-'.self::DAYS_BEFORE.' days');
                $sessions = $this->pool->listSessions($from->format('Y-m-d'), $from->modify('+'.self::SPAN_DAYS.' days')->format('Y-m-d'), limit: self::MOST)->answer();

                return $sessions instanceof Refusal ? $this->refusals->forPerson($sessions, 'listSessions')
                    : array_column(array_map(static fn (Session $session): array => [$session->id, $session->title.', '.MembershipWords::day($session->startsOn)], $sessions->items), 1, 0);
            case PeopleSetRecordType::Program:
                $programs = $this->pool->listPrograms(limit: self::MOST)->answer();

                return $programs instanceof Refusal ? $this->refusals->forPerson($programs, 'listPrograms')
                    : array_column(array_map(static fn (Program $program): array => [$program->id, $program->name], array_filter($programs->items, static fn (Program $program): bool => $program->retiredAt === null)), 1, 0);
        }
    }
}
