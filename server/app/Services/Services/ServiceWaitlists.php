<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\Standing;
use App\Enums\Services\ServiceTakenBy;
use App\Enums\Services\ServiceWaitlistEntryEnd;
use App\Jobs\Services\SendServiceWaitlistNotice;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceWaitlistEntry;
use App\Services\Memberships\MembershipDays;
use App\Support\Refusal;
use App\Support\Services\ServiceWaitlistSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * The waitlists of extra services (docs/design.md SVC-10): the one place an entry is made, offered a unit,
 * and ended. An entry makes no holding and no invoice. The units the waitlist asks are free to nobody else
 * ({@see ServiceWaitlistReader}); a unit that frees is offered to the first entry with no offer whose person
 * is in good standing, for that entry alone, for the time a setting gives. An offer that runs out is
 * cleared, counted as missed and told, and the unit is offered on; the entry keeps its place. Taking the
 * service ends the entry, whether or not its charge then succeeds.
 *
 * Every act here runs under the service's lock, the first lock every path that takes or frees a unit
 * takes, so an offer and a take never pass each other.
 */
final readonly class ServiceWaitlists
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  ServiceWaitlistReader  $reader  Where each entry stands, and the units free.
     * @param  MembershipStandings  $standings  Whether a person joining is in good standing.
     * @param  HookAnnouncer  $hooks  Announces a unit offered.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  SettingsReader  $settings  The length of an offer.
     * @param  MembershipDays  $days  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ServiceWaitlistReader $reader,
        private MembershipStandings $standings,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Join a service's waitlist, under its lock. An entry not ended for the person there is answered as it
     * stands. Otherwise: `unknownReference` naming `serviceId` for a service not offered, or one only admins
     * give; `serviceNotNumbered` for a service with no numbered units; `notInGoodStanding` for a person not
     * in good standing; `serviceNotFull` while a unit is free to them.
     *
     * @param  Service  $service  The service.
     * @param  Person  $person  Who joins.
     * @return ServiceWaitlistEntry|Refusal The entry, made or standing.
     */
    public function join(Service $service, Person $person): ServiceWaitlistEntry|Refusal
    {
        try {
            return $this->database->transaction(function () use ($service, $person): ServiceWaitlistEntry|Refusal {
                $locked = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
                $standing = $this->reader->standingOf($locked, $person);
                if ($standing !== null) {
                    return $standing;
                }
                if (! $locked->offered || $locked->taken_by === ServiceTakenBy::AdminsAssign) {
                    return new Refusal(RefusalCode::UnknownReference, 'That service is not offered.', 'The service is not offered now, or only admins give it.', ['serviceId' => 'Not a service offered now.']);
                }
                if (! $locked->numbered) {
                    return new Refusal(RefusalCode::ServiceNotNumbered, 'This service has no units to wait for. It can be taken at once.', 'The service hands out no numbered units, so it has no waitlist.');
                }
                if ($this->standings->personNow($person)->standing !== Standing::Good) {
                    return new Refusal(RefusalCode::NotInGoodStanding, 'The waitlist is for members in good standing.', 'The person\'s standing is not good (SVC-1, SVC-10).');
                }
                if ($this->reader->freeFor($locked, null) > 0) {
                    return new Refusal(RefusalCode::ServiceNotFull, 'A unit of this service is free now, so it can be taken at once.', 'A unit is neither retired, held nor asked by the waitlist.');
                }
                $entry = new ServiceWaitlistEntry([
                    'service_id' => $locked->id,
                    'person_id' => $person->id,
                    'offer_expires_at' => null,
                    'offers_missed' => 0,
                    'ended_at' => null,
                    'ended_as' => null,
                    'ended_by_person_id' => null,
                    'service_holding_id' => null,
                ]);
                $entry->save();
                $this->log->info('An entry on a service\'s waitlist was made', ['serviceWaitlistEntryId' => $entry->public_id, 'serviceId' => $locked->public_id]);

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            // Two joins of one person at once: the second answers the entry the first made.
            return ServiceWaitlistEntry::query()->where('service_id', $service->id)->where('person_id', $person->id)->whereNull('ended_at')->firstOrFail();
        }
    }

    /**
     * Leave a waitlist, under the service's lock: the entry ends as left. With a live offer this declines
     * the unit, and it is offered on in the same transaction. One ended is answered as it stands.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     * @param  ?Person  $by  Who leaves it, or the admin who removes it; null for none on record.
     */
    public function leave(ServiceWaitlistEntry $entry, ?Person $by): ServiceWaitlistEntry
    {
        return $this->database->transaction(function () use ($entry, $by): ServiceWaitlistEntry {
            $service = Service::query()->whereKey($entry->service_id)->lockForUpdate()->firstOrFail();
            $locked = ServiceWaitlistEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_at !== null) {
                return $locked;
            }
            $declines = $this->reader->offerLive($locked);
            $this->end($locked, ServiceWaitlistEntryEnd::Left, $by, null);
            if ($declines) {
                $this->offer($service);
            }

            return $locked;
        });
    }

    /**
     * What a take of a service by a person meets on its waitlist, inside the take's transaction and under
     * the service's lock, which the take holds: the person's entry not ended there, its row locked, and how
     * many units are free to them.
     *
     * @param  Service  $service  The service, its row locked.
     * @param  Person  $holder  Who would hold it.
     * @return array{0: ?ServiceWaitlistEntry, 1: int} The entry, or null for none; and the units free to them.
     */
    public function forTake(Service $service, Person $holder): array
    {
        $entry = $this->reader->standingOf($service, $holder, true);

        return [$entry, $this->reader->freeFor($service, $entry)];
    }

    /**
     * How many units of a service are free to a person now, as a take by them would find, read without a
     * lock: for a price shown before the take.
     *
     * @param  Service  $service  The service.
     * @param  Person  $person  Who would hold it.
     */
    public function freeTo(Service $service, Person $person): int
    {
        return $this->reader->freeFor($service, $this->reader->standingOf($service, $person));
    }

    /**
     * The refusal of a take that found no unit free to its holder: `offerRanOut` where the last offer the
     * holder's entry was given ran out, so they know they keep their place; `noUnitFree` otherwise.
     *
     * @param  ?ServiceWaitlistEntry  $entry  The holder's entry not ended at the service; null for none.
     */
    public function noUnitFor(?ServiceWaitlistEntry $entry): Refusal
    {
        if ($entry !== null && $this->reader->offerRanOut($entry)) {
            return new Refusal(RefusalCode::OfferRanOut, 'The unit offered to you is no longer held for you. You keep your place on the waitlist.', 'The entry\'s last offer ran out, and no unit is free to the holder.');
        }

        return new Refusal(RefusalCode::NoUnitFree, 'Every unit of this service is taken. You can join the waitlist.', 'No unit of the service is neither retired, held nor asked by the waitlist.');
    }

    /**
     * End, as accepted, the entry of a person who took the service: inside the take's transaction, under the
     * service's lock. It ends whether or not the take's charge then succeeds.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry, its row locked.
     * @param  ?Person  $by  Who took the service; null for none on record.
     * @param  int  $holdingKey  The holding the take opened.
     */
    public function accepted(ServiceWaitlistEntry $entry, ?Person $by, int $holdingKey): void
    {
        if ($entry->ended_at === null) {
            $this->end($entry, ServiceWaitlistEntryEnd::Accepted, $by, $holdingKey);
        }
    }

    /**
     * End as left the later of two entries not ended at one service that a merge would leave on one person,
     * so the person kept holds one entry there, the earlier (MEM-14): inside the merge's transaction, before
     * the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = ServiceWaitlistEntry::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->keyBy('service_id');
        foreach (ServiceWaitlistEntry::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get() as $entry) {
            $other = $kept->get($entry->service_id);
            if ($other instanceof ServiceWaitlistEntry) {
                $this->end($other->id > $entry->id ? $other : $entry, ServiceWaitlistEntryEnd::Left, null, null);
            }
        }
    }

    /**
     * Offer the units free at a service to its waitlist, under its lock (SVC-10). First each offer whose time
     * has passed is cleared, counted as missed and told; its entry keeps its place, and is not offered again
     * in this pass. Then the units neither retired nor held, less the live offers, are offered one each to
     * the entries with no offer, in order of joining, passing over a person not in good standing, each until
     * the offer's length from now. Each offer announces its hook and pushes its notice. A service that is not
     * offered, or has no numbered units, offers nothing.
     *
     * @param  Service  $service  The service, its row locked.
     * @return int How many entries were offered a unit.
     */
    public function offer(Service $service): int
    {
        $now = $this->days->now();
        $waiting = ServiceWaitlistEntry::query()->where('service_id', $service->id)->whereNull('ended_at')->orderBy('id')->lockForUpdate()->get();
        $passed = [];
        foreach ($waiting as $entry) {
            if ($entry->offer_expires_at !== null && $entry->offer_expires_at <= $now) {
                $this->clearOffer($entry);
                $passed[$entry->id] = true;
            }
        }
        if (! $service->offered || ! $service->numbered) {
            return 0;
        }
        $free = $this->reader->unheld($service) - $this->reader->offeredUnits($service);
        if ($free <= 0) {
            return 0;
        }
        $candidates = array_values(array_filter($waiting->all(), fn (ServiceWaitlistEntry $entry): bool => ! isset($passed[$entry->id]) && ! $this->reader->offerLive($entry)));
        $good = $this->reader->inGoodStanding(array_values(array_unique(array_map(static fn (ServiceWaitlistEntry $entry): int => $entry->person_id, $candidates))));
        $until = CarbonImmutable::instance($now)->addSeconds(max(ServiceWaitlistSettings::LEAST_OFFER_SECONDS, $this->settings->integer(ServiceWaitlistSettings::OFFER_SECONDS)));
        $offered = 0;
        foreach ($candidates as $entry) {
            if ($free <= 0) {
                break;
            }
            if (! isset($good[$entry->person_id])) {
                continue;
            }
            $entry->offer_expires_at = $until;
            $entry->save();
            $free--;
            $offered++;
            $this->hooks->announce(HookName::ServiceWaitlistOffered, [
                'serviceWaitlistEntryId' => $entry->public_id,
                'serviceId' => $service->public_id,
                'personId' => (string) Person::query()->whereKey($entry->person_id)->value('public_id'),
            ]);
            $this->jobs->dispatch(new SendServiceWaitlistNotice(ServiceWaitlistNotices::OFFERED, $entry->public_id, $until->format('U.u')));
            $this->log->info('A unit was offered from a service\'s waitlist', ['serviceWaitlistEntryId' => $entry->public_id, 'serviceId' => $service->public_id]);
        }

        return $offered;
    }

    /**
     * Offer, under a service's lock in a transaction of its own, the units free at it: the work of a unit
     * that frees outside any act of the waitlist, such as a unit added.
     *
     * @param  Service  $service  The service.
     * @return int How many entries were offered a unit.
     */
    public function offerAt(Service $service): int
    {
        return $this->database->transaction(fn (): int => $this->offer(Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail()));
    }

    /**
     * One run of the job: each service that has entries not ended, each in a transaction of its own under
     * its lock ({@see offer()}).
     *
     * @return int How many services were run.
     */
    public function runAll(): int
    {
        $keys = array_map('intval', ServiceWaitlistEntry::query()->whereNull('ended_at')->distinct()->orderBy('service_id')->pluck('service_id')->all());
        $run = 0;
        foreach (Service::query()->whereKey($keys)->orderBy('id')->get() as $service) {
            $this->offerAt($service);
            $run++;
        }

        return $run;
    }

    /**
     * Clear an offer that ran out, count it as missed and tell the person; the entry keeps its place.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry, its row locked.
     */
    private function clearOffer(ServiceWaitlistEntry $entry): void
    {
        $until = $entry->offer_expires_at?->format('U.u') ?? '';
        $entry->offer_expires_at = null;
        $entry->offers_missed++;
        $entry->save();
        $this->jobs->dispatch(new SendServiceWaitlistNotice(ServiceWaitlistNotices::PASSED, $entry->public_id, $until));
        $this->log->info('An offer from a service\'s waitlist ran out', ['serviceWaitlistEntryId' => $entry->public_id]);
    }

    /**
     * End an entry once, with how, by whom and the holding it opened; an offer it held goes with it.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry, its row locked.
     * @param  ServiceWaitlistEntryEnd  $as  How it ends.
     * @param  ?Person  $by  Who ended it; null for none on record.
     * @param  ?int  $holdingKey  The holding taking the service opened; null for none.
     */
    private function end(ServiceWaitlistEntry $entry, ServiceWaitlistEntryEnd $as, ?Person $by, ?int $holdingKey): void
    {
        $entry->ended_at = CarbonImmutable::instance($this->days->now());
        $entry->ended_as = $as;
        $entry->ended_by_person_id = $by?->id;
        $entry->service_holding_id = $holdingKey;
        $entry->offer_expires_at = null;
        $entry->save();
        $this->log->info('An entry on a service\'s waitlist ended', ['serviceWaitlistEntryId' => $entry->public_id, 'as' => $as->value]);
    }
}
